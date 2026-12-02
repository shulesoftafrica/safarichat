<?php

namespace Tests\Unit;

use App\Services\FollowupMessageWriter;
use PHPUnit\Framework\TestCase;

/**
 * The pure parts of the follow-up writer: what counts as a usable name, repairing a broken greeting, cleaning model output, and
 * recognising a message we already sent. (The model call and the database reads are exercised with `followup:preview`.)
 */
class FollowupMessageWriterTest extends TestCase
{
    /** @dataProvider names */
    public function test_a_name_is_used_only_when_it_is_a_real_first_name(?string $given, ?string $expected): void
    {
        $this->assertSame($expected, FollowupMessageWriter::usableName($given));
    }

    public static function names(): array
    {
        return [
            'real name' => ['juma hassan', 'Juma'],
            'shouting' => ['AMINA', 'Amina'],
            'empty' => ['', null],
            'null' => [null, null],
            'phone number' => ['+255 712 345 678', null],
            'name with digits' => ['Shop 24', null],
            'placeholder' => ['Unknown Contact', null],
            'whatsapp placeholder' => ['WhatsApp User', null],
            'single letter' => ['J', null],
        ];
    }

    /** @dataProvider greetings */
    public function test_a_greeting_without_a_name_is_repaired(string $in, string $out): void
    {
        $this->assertSame($out, FollowupMessageWriter::cleanGreeting($in));
    }

    public static function greetings(): array
    {
        return [
            ['Hi ! Hope your week is going well.', 'Hi! Hope your week is going well.'],
            ['Hi there! Most schools run admissions', 'Hi! Most schools run admissions'],
            ['Habari there! Moduli yetu', 'Habari! Moduli yetu'],
            ['Habari ! Natumai wiki yako', 'Habari! Natumai wiki yako'],
            ['Hi Juma! You asked about fees.', 'Hi Juma! You asked about fees.'],
            ['Habari Amina! Ulitaja bei.', 'Habari Amina! Ulitaja bei.'],
        ];
    }

    public function test_model_output_is_cleaned_into_a_message(): void
    {
        $this->assertSame('Hi Juma! You asked about school fees on Monday. Shall I send the fee module details?',
            FollowupMessageWriter::tidy("\"Message: Hi Juma! You asked about school fees on Monday. Shall I send the fee module details?\""));

        // placeholders and brackets never reach a customer
        $this->assertSame('Hello! Still interested in the demo?', FollowupMessageWriter::tidy('Hello {name}! Still interested in the demo? [Your Name]'));
    }

    public function test_unusable_model_output_is_rejected(): void
    {
        $this->assertNull(FollowupMessageWriter::tidy('ok'), 'too short to be a message');
        $this->assertNull(FollowupMessageWriter::tidy('As an AI language model I cannot send messages to customers.'));
        $this->assertNull(FollowupMessageWriter::tidy('   '));
    }

    public function test_a_long_reply_is_cut_at_a_sentence(): void
    {
        $long = str_repeat('We can help with your fees and exams today. ', 20);
        $out = FollowupMessageWriter::tidy($long);

        $this->assertLessThanOrEqual(455, mb_strlen($out));
        $this->assertStringEndsWith('.', $out);
    }

    public function test_a_message_we_already_sent_is_recognised_even_when_lightly_reworded(): void
    {
        $sent = [
            'Hi there! Most schools run admissions, fees, exams and payroll on separate books that never agree. Can I show you a 5-minute overview?',
            'Habari! Ulitaja bei ya moduli ya ada.',
        ];

        $this->assertTrue(FollowupMessageWriter::repeats($sent[0], $sent), 'identical');
        $this->assertTrue(FollowupMessageWriter::repeats('Hi! Most schools run admissions, fees, exams and payroll on separate books that never agree. Can I show you a quick 5 minute overview?', $sent), 'lightly reworded');
        $this->assertFalse(FollowupMessageWriter::repeats('You mentioned the fee reminders last week. Would a short demo on Thursday work for your bursar?', $sent), 'a genuinely different message');
        $this->assertFalse(FollowupMessageWriter::repeats('Anything at all', []), 'nothing sent before');
    }
}
