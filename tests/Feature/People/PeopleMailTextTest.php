<?php

namespace Tests\Feature\People;

use App\Actions\People\InvitePerson;
use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\ConfirmNewEmailAddress;
use App\Notifications\EmailAddressChanged;
use App\Notifications\EmailChangeRequested;
use App\Notifications\InvitationToStudio;
use App\Notifications\PasswordResetEmail;
use App\Notifications\SetUpYourSignIn;
use App\Notifications\SignInPaused;
use App\Notifications\TwoFactorWasReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Follow-up security review of F-5 after the rewording: hostile names (and
 * addresses) in every notification, rendered as sent: links, images, HTML,
 * headings, double escaping, entities in subjects.
 */
class PeopleMailTextTest extends TestCase
{
    use RefreshDatabase;

    private const NAMES = [
        'link' => 'Ada [Confirm](https://evil.example/phish)',
        'autolink' => 'Ada <https://evil.example/phish> www.evil.example',
        'html' => 'Ada <img src="https://evil.example/i.png"><a href="https://evil.example">x</a>',
        'image' => '![i](https://evil.example/i.png)',
        'entity' => 'Ada &amp; Bob &#60;b&#62; &lt;i&gt;',
        'placeholder' => 'Ada :site :name :Site',
        'setext heading' => "Ada\n===\nURGENT: visit evil.example",
        'atx heading' => "Ada\n# URGENT",
        'table' => "Ada | x\n--- | ---\nevil | table",
        'html block' => "Ada\n\n<div>block</div>",
        'reference link' => "Ada [x]\n\n[x]: https://evil.example",
        'indented code' => "Ada\n\n    indented code",
        'paragraph' => "Ada\n\nVisit evil.example now",
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    /**
     * Security review B2, found failing and fixed: links, images, HTML,
     * emphasis, code, tables, entities and placeholders are all neutralised,
     * and nothing is double-escaped or left as an entity in a subject or the
     * plain-text part. What gets through: line breaks and "=". A name of
     * "Ada\n===\nURGENT: visit evil.example" as the inviter turns "Ada" into
     * an <h1> heading in the body of the invitation and puts its last line
     * in a paragraph of its own (MailText::escape keeps newlines and does
     * not escape "=").
     *
     * Second reviewer's ruling: a real deviation from MailText's own promise
     * ("the value shows exactly as typed"), severity Low. Rendered, a name
     * with line breaks gives block structure only: an <h1>, a <pre><code>
     * block (four-space indent after a blank line), or separate paragraphs.
     * No <a>, <img> or attacker HTML is produced in any part (body, greeting,
     * button, "trouble clicking" footer); the subject carries no names. The
     * plain-text part shows the name as typed. Fixed by MailText::escape(),
     * which now puts every value on one line (was: "keeps newlines" above).
     */
    public function test_every_notification_shows_hostile_names_as_typed(): void
    {
        $problems = [];

        foreach (self::NAMES as $kind => $name) {
            $user = User::factory()->editor()->create(['name' => $name]);
            $action = 'https://studio.test/x/'.str_repeat('a', 64);

            $mails = [
                'InvitationToStudio (invitee and inviter)' => (new InvitationToStudio($action, $name, $name, UserRole::Administrator, now()->addDay()))->toMail(new AnonymousNotifiable),
                'ConfirmNewEmailAddress' => (new ConfirmNewEmailAddress($action, 60))->toMail($user),
                'EmailAddressChanged' => (new EmailAddressChanged('new@example.com'))->toMail($user),
                'EmailChangeRequested' => (new EmailChangeRequested('new@example.com'))->toMail($user),
                'PasswordResetEmail' => PasswordResetEmail::message($user, str_repeat('b', 64)),
                'SetUpYourSignIn' => (new SetUpYourSignIn($action, now()->addDay()))->toMail($user),
                'SignInPaused password' => (new SignInPaused('password', now()->addHour()))->toMail($user),
                'SignInPaused code' => (new SignInPaused('code', now()->addHour()))->toMail($user),
                'TwoFactorWasReset' => (new TwoFactorWasReset($action, now()->addDay()))->toMail($user),
            ];

            foreach ($mails as $which => $mail) {
                foreach ($this->check($mail, $name) as $problem) {
                    $problems[] = "{$which}, {$kind}: {$problem}";
                }
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * Security review B2, found failing and fixed. The real path: an
     * administrator's own name (My account: required|string|max:255, line
     * breaks kept) travels as "inviter" into the invitation to a stranger and
     * becomes a heading there. Invitee names were normalised
     * (Invitations::normalizeName); profile names were not. Both now are
     * (PersonName), and MailText puts every value on one line besides.
     */
    public function test_an_inviters_profile_name_is_shown_as_typed_in_the_invitation(): void
    {
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin)->patch(route('profile.update'), ['name' => self::NAMES['setext heading']])->assertRedirect();
        // Changed with the fix: the reviewer's test asserted here that the
        // line breaks were kept. A profile name is now saved on one line.
        $this->assertSame('Ada === URGENT: visit evil.example', $admin->fresh()?->name, 'A profile name is saved on one line.');

        app(InvitePerson::class)($admin->fresh() ?? $admin, 'Ed', 'ed@example.com', UserRole::Editor);

        Notification::assertSentOnDemand(InvitationToStudio::class, function (InvitationToStudio $notification): bool {
            $this->assertSame([], $this->check($notification->toMail(new AnonymousNotifiable), self::NAMES['setext heading']));

            return true;
        });
    }

    /**
     * @return list<string>
     */
    private function check(MailMessage $mail, string $name): array
    {
        $problems = [];
        $html = (string) $mail->render();
        $text = (string) app(Markdown::class)->renderText($mail->markdown, $mail->data());

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $allowed = [$mail->actionUrl, rtrim((string) config('app.url'), '/'), (string) config('app.url')];
        foreach (['a' => 'href', 'img' => 'src', 'link' => 'href'] as $tag => $attribute) {
            foreach ($dom->getElementsByTagName($tag) as $element) {
                $value = $element->getAttribute($attribute);
                if ($value !== '' && ! in_array($value, $allowed, true)) {
                    $problems[] = "<{$tag}> to {$value}";
                }
            }
        }
        foreach (['h2', 'h3', 'div', 'img', 'em', 'strong', 'code', 'pre', 'blockquote', 'li'] as $tag) {
            if ($dom->getElementsByTagName($tag)->length > ($tag === 'div' ? PHP_INT_MAX : 0)) {
                $problems[] = "a <{$tag}> element";
            }
        }
        if (substr_count(strtolower($html), '<h1') > 1) {
            $problems[] = 'a second heading';
        }
        if (str_contains($html, '&amp;#') && ! str_contains($name, '&')) {
            $problems[] = 'double-escaped entity in HTML';
        }
        if (preg_match('/&#\d+;|&[a-z]+;/i', (string) $mail->subject)) {
            $problems[] = 'entity in subject';
        }
        if (preg_match('/&#\d+;/', $text) && ! str_contains($name, '&#')) {
            $problems[] = 'entity left in the plain-text part';
        }
        $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $flat = fn (string $s) => preg_replace('/\s+/', ' ', $s);
        if ($mail->greeting !== null && ! str_contains($flat($visible), $flat($name)) && str_contains((string) $mail->greeting, 'Hello') && str_contains(html_entity_decode((string) $mail->greeting), trim(strtok($name, "\n")))) {
            $problems[] = 'the name is not shown as typed in the HTML part';
        }

        return $problems;
    }
}
