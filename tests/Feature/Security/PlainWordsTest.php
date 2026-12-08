<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Notifications\PasswordResetEmail;
use App\Support\WaitInWords;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Tests\TestCase;

/**
 * The plain-language review of the sign-in screens and emails: words that
 * come from Laravel, Fortify or the passkey package are replaced by the
 * studio's (lang/), the "Forgot your password?" email is in the studio's
 * words with Laravel's own link, and waits are said without a clock time.
 */
class PlainWordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_framework_messages_she_can_see_are_in_plain_words(): void
    {
        $this->assertSame('The email address or password is not right. Please check them and try again.', __('auth.failed'));
        $this->assertStringStartsWith('That code did not work.', __('The provided two factor authentication code was invalid.'));
        $this->assertStringStartsWith('That recovery code did not work.', __('The provided two factor recovery code was invalid.'));
        $this->assertSame('That is not your password. Please try again.', __('The provided password was incorrect.'));
        $this->assertSame('That took too long. Please try again.', __('Passkey verification session expired. Please try again.'));
    }

    public function test_password_rule_messages_are_in_plain_words(): void
    {
        $validator = validator(
            ['password' => 'abc', 'password_confirmation' => 'abd'],
            ['password' => ['required', 'string', 'min:8', 'confirmed']],
        );

        $this->assertSame([
            'Your password needs to be at least 8 characters long.',
            'The two passwords are not the same. Please type the same password in both boxes.',
        ], $validator->errors()->get('password'));

        $this->assertSame('Your password needs at least one number.', __('validation.password.numbers'));
    }

    public function test_the_password_reset_email_says_who_it_is_from_and_keeps_laravels_link(): void
    {
        $user = User::factory()->editor()->create(['name' => 'Cornelia', 'email' => 'cornelia@example.com']);
        $notification = new ResetPassword('a-token');

        $mail = $notification->toMail($user);
        $text = (string) app(Markdown::class)->renderText('notifications::email', $mail->data());

        $this->assertSame('Choose a new password for the studio', $mail->subject);
        $this->assertSame('Hello Cornelia,', html_entity_decode((string) $mail->greeting));
        $this->assertStringContainsString('This email is from the studio of the', $text);
        $this->assertStringContainsString('The link works for 60 minutes.', $text);
        $this->assertStringNotContainsString('Regards', $text);
        $this->assertSame(
            url(route('password.reset', ['token' => 'a-token', 'email' => 'cornelia@example.com'], false)),
            $mail->actionUrl,
        );
        $this->assertSame('Choose a new password', $mail->actionText);

        // The same message whoever builds it.
        $this->assertEquals($mail, PasswordResetEmail::message($user, 'a-token'));
    }

    public function test_a_wait_is_said_in_minutes_or_hours_rounded_up(): void
    {
        $this->freezeTime();

        $this->assertSame('1 minute', WaitInWords::until(now()->addSeconds(5)));
        $this->assertSame('40 minutes', WaitInWords::until(now()->addSeconds(39 * 60 + 1)));
        $this->assertSame('1 hour', WaitInWords::until(now()->addSeconds(3599)));
        $this->assertSame('24 hours', WaitInWords::until(now()->addSeconds(86_400)));
        $this->assertSame('1 minute', WaitInWords::until(now()->subMinute()));
    }
}
