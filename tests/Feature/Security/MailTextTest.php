<?php

namespace Tests\Feature\Security;

use App\Actions\People\Invitations;
use App\Enums\UserRole;
use App\Notifications\EmailAddressChanged;
use App\Notifications\EmailChangeRequested;
use App\Notifications\InvitationToStudio;
use App\Notifications\MailText;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Tests\TestCase;

/**
 * Values put into an email (a name typed by whoever invites, an inviter's
 * own name, an email address) show as typed and can never become Markdown:
 * no link, no emphasis, no HTML (App\Notifications\MailText).
 *
 * Every notification that puts such a value into its text is here. The
 * others (SetUpYourSignIn, TwoFactorWasReset, SignInPaused,
 * ConfirmNewEmailAddress) put in only a date or a number the server makes,
 * and go through the same helper all the same.
 */
class MailTextTest extends TestCase
{
    private const HOSTILE = 'Ada [Confirm your bank details](https://evil.example/phish) *now* _please_ <b>x</b> & `y` ![i](https://evil.example/i.png)';

    public function test_a_name_cannot_put_a_link_or_anything_else_into_the_invitation_email(): void
    {
        $mail = (new InvitationToStudio(
            'https://studio.test/invitation/'.str_repeat('a', 64),
            Invitations::normalizeName(self::HOSTILE),
            self::HOSTILE,
            UserRole::Editor,
            now()->addHours(72),
        ))->toMail(new AnonymousNotifiable);

        $this->assertShownAsTyped($mail, Invitations::normalizeName(self::HOSTILE));
        $this->assertShownAsTyped($mail, self::HOSTILE);
    }

    public function test_an_email_address_cannot_put_a_link_into_the_email_change_emails(): void
    {
        $address = '"[Confirm](https://evil.example/phish)"@example.com';

        foreach ([new EmailChangeRequested($address), new EmailAddressChanged($address)] as $notification) {
            $this->assertShownAsTyped($notification->toMail(new AnonymousNotifiable), $address);
        }
    }

    public function test_ordinary_values_read_as_before(): void
    {
        $this->assertSame('Hello Mary-Jane O’Brien.', html_entity_decode((string) MailText::line('Hello :name.', ['name' => 'Mary-Jane O’Brien'])));

        $mail = (new EmailAddressChanged('jane_doe+studio@example.com'))->toMail(new AnonymousNotifiable);
        $this->assertStringContainsString('sign in to the studio with jane_doe+studio@example.com.', $this->text($mail));
    }

    private function assertShownAsTyped(MailMessage $mail, string $value): void
    {
        $html = (string) $mail->render();

        $this->assertStringNotContainsString('href="https://evil.example', $html);
        $this->assertStringNotContainsString('src="https://evil.example', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringNotContainsString('<em>', $html);
        $this->assertStringNotContainsString('<code>', $html);

        // Seen exactly as typed, in the HTML part and in the plain-text part.
        $seen = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString($value, $seen);
        $this->assertStringContainsString($value, $this->text($mail));
    }

    private function text(MailMessage $mail): string
    {
        return (string) app(Markdown::class)->renderText($mail->markdown, $mail->data());
    }
}
