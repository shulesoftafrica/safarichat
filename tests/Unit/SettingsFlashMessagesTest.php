<?php

namespace Tests\Unit;

use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * "Add New User" on /home/settings looked like it did nothing when it was refused (the phone number was already another
 * account's login): the controller flashed an error, but the page never displayed `success`, `error` or validation errors.
 */
class SettingsFlashMessagesTest extends TestCase
{
    private function render(array $flash = [], array $errors = []): string
    {
        $bag = new ViewErrorBag();
        if ($errors) {
            $bag->put('default', new MessageBag($errors));
        }
        // in-memory session: no database needed to flash a message
        config(['session.driver' => 'array']);
        $this->app['session']->setDefaultDriver('array');
        $this->app['session']->start();
        foreach ($flash as $k => $v) {
            $this->app['session']->flash($k, $v);
        }

        return view('partials.flash-messages', ['errors' => $bag])->render();
    }

    public function test_a_refusal_from_the_controller_is_shown(): void
    {
        $html = $this->render(['error' => 'This phone number is already registered on SafariChat']);

        $this->assertStringContainsString('alert-danger', $html);
        $this->assertStringContainsString('This phone number is already registered on SafariChat', $html);
    }

    public function test_a_success_is_shown(): void
    {
        $html = $this->render(['success' => 'Team member added!']);

        $this->assertStringContainsString('alert-success', $html);
        $this->assertStringContainsString('Team member added!', $html);
    }

    public function test_validation_errors_are_listed(): void
    {
        $html = $this->render([], ['email' => ['The email has already been taken.'], 'phone' => ['The phone field is required.']]);

        $this->assertStringContainsString('The email has already been taken.', $html);
        $this->assertStringContainsString('The phone field is required.', $html);
    }

    public function test_nothing_is_drawn_when_there_is_nothing_to_say(): void
    {
        $this->assertSame('', trim($this->render()));
    }

    public function test_messages_are_escaped(): void
    {
        $html = $this->render(['error' => '<script>alert(1)</script>']);

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }

    public function test_the_settings_page_includes_the_messages_and_reopens_the_dialog_after_a_refusal(): void
    {
        $view = file_get_contents(dirname(__DIR__, 2) . '/resources/views/auth/settings.blade.php');

        $this->assertStringContainsString("@include('partials.flash-messages')", $view);
        $this->assertStringContainsString("old('table') === 'add_user'", $view);
        $this->assertStringContainsString("\$('#addUserModal').modal('show')", $view);
    }
}
