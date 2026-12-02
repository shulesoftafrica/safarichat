<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\Product;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Writes a follow-up from the conversation it is following up.
 *
 * The follow-up used to be a canned paragraph chosen by keywords (or the product's advertising hook), prefixed with
 * "Hi there!" / "Hi !" when the contact had no name. It had nothing to do with what the person had last said, and the same
 * paragraph went to the same person week after week. A reminder that ignores the chat reads as spam.
 *
 * This reads the recent conversation (all records of the same phone number, our own earlier follow-ups included) and has the
 * model continue it: pick up where it stopped, in the customer's language, without repeating anything we already said and
 * without inventing prices or promises. If the model is unavailable, or can only produce something we already sent, nothing is
 * written: a conversation worth a reminder is better left for the next run than answered with the canned paragraph.
 *
 * Contacts with no customer message at all (nothing to continue) are reported as NO_HISTORY so the caller can use its
 * first-contact wording instead.
 */
class FollowupMessageWriter
{
    public const OK = 'ok';
    public const NO_HISTORY = 'no_history';
    public const UNAVAILABLE = 'unavailable';
    public const DUPLICATE = 'duplicate';

    /** How alike (percent, similar_text) two messages may be before the new one counts as a repeat. */
    private const SIMILAR_PERCENT = 78;

    public function __construct(
        private readonly OpenAiService $ai,
        private readonly AiWhatsAppService $whatsApp,
    ) {
    }

    /**
     * @return array{status:string, text:?string, detail:?string, previous:array<int,string>}  previous = what we already sent this person
     */
    public function write(Lead $lead, ?Product $offer = null, int $unanswered = 0): array
    {
        $history = $this->whatsApp->getConversationHistory($lead, 14);
        $customerSaid = array_values(array_filter($history, fn ($h) => !empty($h['from_customer'])));
        $ours = array_values(array_map(
            fn ($h) => (string) $h['content'],
            array_filter($history, fn ($h) => empty($h['from_customer']))
        ));

        if (!$customerSaid) {
            return ['status' => self::NO_HISTORY, 'text' => null, 'detail' => 'the customer has never written to us', 'previous' => $ours];
        }
        $name = self::usableName($lead->contact->guest_names ?? null);

        $user = $this->brief($lead, $history, $name, $offer, $unanswered);
        $text = $this->ask($user);

        if ($text === null) {
            return ['status' => self::UNAVAILABLE, 'text' => null, 'detail' => 'the AI returned nothing', 'previous' => $ours];
        }

        if (self::repeats($text, $ours)) {
            // One more try, told exactly what was wrong; a second repeat means there is nothing new to say.
            $text = $this->ask($user . "\n\nYour previous attempt was too similar to a message we already sent. Write something clearly different: a different angle, a different question.");

            if ($text === null || self::repeats($text, $ours)) {
                return ['status' => self::DUPLICATE, 'text' => null, 'detail' => 'would repeat a message already sent', 'previous' => $ours];
            }
        }

        return ['status' => self::OK, 'text' => $text, 'detail' => null, 'previous' => $ours];
    }

    private function ask(string $user): ?string
    {
        $raw = $this->ai->writeFollowup(self::SYSTEM, $user);

        return $raw === null ? null : self::tidy($raw);
    }

    private const SYSTEM = <<<'TXT'
You write ONE WhatsApp follow-up message for a sales assistant, to a customer who has already chatted with us and gone quiet.

Rules:
- Continue THIS conversation. Pick up something specific the customer said or asked, or the exact point where the chat stopped. A reader must be able to tell the message belongs to this chat and to nobody else.
- If our last message was a question they never answered, do not ask it again in the same words. Help instead (answer, clarify, offer the next small step) or ask one different, easy question.
- 1 to 3 short sentences, under 320 characters, natural WhatsApp style, one clear low-pressure next step.
- Write in the language the customer used in their latest messages (English or Kiswahili).
- Use the customer's name only when one is given. Never write "Hi there", "Hi !", a placeholder, or a name you were not given.
- Never invent prices, discounts, features, deadlines, dates or promises. Use only what appears in the conversation or the product notes.
- If earlier nudges got no answer, be lighter: acknowledge they may be busy and make it easy to say "later" or "not now".
- Output the message text only. No quotes, no preface, no explanation.
TXT;

    /** @param array<int,array{from_customer:bool,content:string,timestamp:mixed}> $history */
    private function brief(Lead $lead, array $history, ?string $name, ?Product $offer, int $unanswered): string
    {
        $lines = [];
        foreach ($history as $turn) {
            $when = $turn['timestamp'] ? Carbon::parse($turn['timestamp'])->diffForHumans() : '';
            $lines[] = ($turn['from_customer'] ? 'Customer' : 'Us') . " ({$when}): " . mb_substr(trim((string) $turn['content']), 0, 400);
        }

        $lastCustomer = null;
        foreach (array_reverse($history) as $turn) {
            if (!empty($turn['from_customer'])) {
                $lastCustomer = $turn['timestamp'];
                break;
            }
        }

        $products = [];
        try {
            $products = $lead->getActiveProducts()->pluck('name')->filter()->take(3)->all();
        } catch (\Throwable $e) {
            // product notes are optional context
        }

        $notes = [];
        if ($products) {
            $notes[] = 'Products they asked about: ' . implode(', ', $products) . '.';
        }
        if ($offer && trim((string) $offer->name) !== '') {
            $notes[] = 'Angle we may mention if it fits the chat (do not force it): ' . $offer->name
                . (trim((string) ($offer->campaign_pain_point ?? '')) !== '' ? ' - ' . trim((string) $offer->campaign_pain_point) : '') . '.';
        }

        return implode("\n", [
            'Customer name: ' . ($name ?? '(not known: do not use any name)'),
            'The customer last wrote ' . ($lastCustomer ? Carbon::parse($lastCustomer)->diffForHumans() : 'a while ago') . '.',
            'Earlier nudges from us with no answer since: ' . $unanswered . '.',
            $notes ? implode(' ', $notes) : 'No product notes.',
            '',
            'Conversation so far, oldest first:',
            implode("\n", $lines),
        ]);
    }

    /**
     * A name safe to put after "Hi": a real first name, not a phone number, a placeholder or an empty field.
     */
    public static function usableName(?string $name): ?string
    {
        $name = trim((string) $name);

        if ($name === '' || preg_match('/\d/', $name) || mb_strlen($name) < 2 || mb_strlen($name) > 40) {
            return null;
        }

        if (preg_match('/^(unknown|unknown contact|whatsapp user|whatsapp|user|customer|guest|there|n\/a|none|null)$/i', $name)) {
            return null;
        }

        $first = preg_split('/\s+/', $name)[0];

        return mb_strlen($first) >= 2 ? mb_convert_case(mb_strtolower($first), MB_CASE_TITLE) : null;
    }

    /** "Hi !" and "Habari there!" (no name known) read as broken; "Hi!" and "Habari!" do not. */
    public static function cleanGreeting(string $message): string
    {
        return preg_replace('/\b(Hi|Hello|Hey|Habari|Mambo)\s+(there\s*)?!/iu', '$1!', $message) ?? $message;
    }

    /** What the model returned, as a message: no quotes or labels, no stray placeholders, a sensible length. */
    public static function tidy(string $text): ?string
    {
        // quotes first (a label inside quotes: "Message: Hi ..."), then the label, then any quotes left around the message itself
        $text = trim(trim($text), " \t\n\r\0\x0B\"'`");
        $text = preg_replace('/^\s*(message|reply|follow-?up)\s*:\s*/i', '', $text) ?? $text;
        $text = trim($text, " \t\n\r\0\x0B\"'`");
        $text = preg_replace('/\{[^}]*\}|\[[^\]]*\]/u', '', $text) ?? $text;      // {name}, [product], [Your Name]
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
        $text = self::cleanGreeting(trim($text));

        if (mb_strlen($text) < 12) {
            return null;
        }

        if (preg_match('/\bas an ai\b|\bi am an ai\b|language model/i', $text)) {
            return null;
        }

        if (mb_strlen($text) > 450) {
            $cut = mb_substr($text, 0, 450);
            $end = max((int) mb_strrpos($cut, '. '), (int) mb_strrpos($cut, '? '), (int) mb_strrpos($cut, '! '));
            $text = $end > 120 ? mb_substr($cut, 0, $end + 1) : rtrim($cut) . '...';
        }

        return $text;
    }

    /** Whether $text says (nearly) what one of the earlier messages already said. */
    public static function repeats(string $text, array $earlier): bool
    {
        $a = self::normalise($text);

        if ($a === '') {
            return false;
        }

        foreach ($earlier as $previous) {
            $b = self::normalise((string) $previous);

            if ($b === '') {
                continue;
            }

            if ($a === $b) {
                return true;
            }

            similar_text($a, $b, $percent);

            if ($percent >= self::SIMILAR_PERCENT) {
                return true;
            }
        }

        return false;
    }

    private static function normalise(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}\s]+/u', '', mb_strtolower($text))));
    }
}
