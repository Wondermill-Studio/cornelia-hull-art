<?php

namespace Tests\Feature\Security;

use App\Actions\People\Invitations;
use App\Enums\UserRole;
use App\Notifications\EmailAddressChanged;
use App\Notifications\EmailChangeRequested;
use App\Notifications\InvitationToStudio;
use App\Notifications\MailText;
use App\Support\PersonName;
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

    /**
     * Security review B2: line breaks and spaces at the start of a line are
     * Markdown's block structure (a heading, a code block, a paragraph). Every
     * run of white space in a value, Unicode's separators included, becomes
     * one space, so a value never leaves its line.
     */
    public function test_a_value_stays_on_its_line(): void
    {
        $separators = ["\n", "\r\n", "\t", "\u{2028}", "\u{2029}", "\u{0085}", "\u{00A0}", "\u{3000}", "\v", "\f"];

        foreach ($separators as $separator) {
            $line = (string) MailText::line('Hello :name,', ['name' => "Ada{$separator}{$separator}    ===  # URGENT"]);

            $this->assertSame('Hello Ada === &#35; URGENT,', $line, (string) json_encode($separator));
        }

        $mail = (new EmailChangeRequested("ada@example.com\n\n    indented code\n===\n# heading"))->toMail(new AnonymousNotifiable);
        $html = (string) $mail->render();
        $this->assertSame(1, substr_count($html, '<h1'), 'Only the greeting is a heading.');
        $this->assertStringNotContainsString('<pre', $html);
        $this->assertStringNotContainsString('<code', $html);
        $this->assertStringContainsString('ada@example.com indented code === # heading', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function test_names_are_put_on_one_line_by_one_rule(): void
    {
        $this->assertSame('Ada Lovelace', PersonName::normalize("  Ada\u{2028}\u{2029}\t\n Lovelace \u{00A0}"));
        $this->assertSame('Ada === <b>URGENT</b>', PersonName::normalize("Ada\n===\n<b>URGENT</b>"));
        $this->assertSame(PersonName::normalize("Ada\u{2029}Lovelace"), Invitations::normalizeName("Ada\u{2029}Lovelace"));
    }

    /**
     * Kept as typed: a name is escaped wherever it is shown, so angle
     * brackets need not be taken out (and taking out "tags" ate the rest of
     * "Ann <Smith").
     */
    public function test_a_name_keeps_its_angle_brackets(): void
    {
        $this->assertSame('Ann <Smith', PersonName::normalize('Ann <Smith'));
        $this->assertSame('Ann <Smith>', PersonName::normalize('Ann <Smith>'));
    }

    /**
     * Invisible format characters go: a direction override would make
     * "Ada" followed by reversed text read as another name, and zero-width
     * characters make two names that look the same differ.
     */
    public function test_a_name_loses_invisible_format_characters(): void
    {
        $this->assertSame('Ada evil.example', PersonName::normalize("Ada \u{202E}evil.example\u{202C}"));
        $this->assertSame('Ada Lovelace', PersonName::normalize("A\u{200B}da\u{200D} \u{2066}Lovelace\u{2069}\u{FEFF}"));
        $this->assertSame('Ada Lovelace', PersonName::normalize("Ada \u{200B} Lovelace"));
    }

    public function test_a_name_that_looks_like_a_script_is_only_text_in_the_email(): void
    {
        $name = PersonName::normalize('<script>alert(1)</script><img src=x onerror=alert(2)>');

        $mail = (new InvitationToStudio(
            'https://studio.test/invitation/'.str_repeat('a', 64),
            $name,
            $name,
            UserRole::Editor,
            now()->addHours(72),
        ))->toMail(new AnonymousNotifiable);

        $html = (string) $mail->render();
        $this->assertStringNotContainsStringIgnoringCase('<script', $html);
        $this->assertStringNotContainsStringIgnoringCase('<img src=x', $html);
        $this->assertShownAsTyped($mail, $name);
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
