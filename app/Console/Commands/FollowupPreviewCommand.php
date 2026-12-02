<?php

namespace App\Console\Commands;

use App\Services\SmartFollowupService;
use Illuminate\Console\Command;

/**
 * Shows what the next smart follow-ups WOULD be, without sending, stamping or recording anything.
 *
 * Uses the same candidate rules, ranking and message writer as the real run (SmartFollowupService), so what is printed is
 * what would go out. Use it to judge the wording and the choice of people before (or after) changing a setting.
 *
 *   php artisan followup:preview                 # the next 10
 *   php artisan followup:preview --limit=25
 *   php artisan followup:preview --lead=10008301 # one lead, wherever it ranks
 *
 * Calls the AI once per lead shown (a few cents in total), and prints customer names and messages: for the person running it.
 */
class FollowupPreviewCommand extends Command
{
    protected $signature = 'followup:preview
                            {--limit=10 : How many leads to show (the best-ranked first)}
                            {--lead= : Only this lead id}';

    protected $description = 'Dry run: show who the next smart follow-ups would go to and what each message would say. Sends nothing.';

    public function handle(SmartFollowupService $followups): int
    {
        $limit = max(1, min(50, (int) $this->option('limit')));
        $only = $this->option('lead') ? (int) $this->option('lead') : null;

        $rows = $followups->preview($limit, $only);

        if (!$rows) {
            $this->warn('Nobody would be followed up right now (nothing eligible, or all held back).');

            return self::SUCCESS;
        }

        foreach ($rows as $i => $row) {
            $lead = $row['lead'];
            $rank = $row['rank'];
            $name = $lead->contact->guest_names ?? '(no name)';

            $this->line('');
            $this->info(sprintf(
                '#%d  lead %d  %s  | score %d  status %s  | last reply %s days ago  | earlier unanswered nudges: %d',
                $i + 1, $lead->id, $name, $rank['score'], $rank['status'],
                $rank['last_reply_days'] ?? '?', $rank['unanswered'] ?? 0
            ));
            $this->line('   why: ' . json_encode($rank['reasons'], JSON_UNESCAPED_UNICODE));

            if ($row['text']) {
                $this->line('   would send [' . $row['status'] . ']:');
                $this->line('   > ' . str_replace("\n", "\n   > ", $row['text']));
            } else {
                $this->warn('   would NOT send: ' . $row['status'] . ($row['detail'] ? ' (' . $row['detail'] . ')' : ''));
            }
        }

        $this->line('');
        $this->comment('Nothing was sent or recorded.');

        return self::SUCCESS;
    }
}
