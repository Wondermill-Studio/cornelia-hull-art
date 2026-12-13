<?php

namespace Tests\Feature\Security;

use App\Actions\People\InvitePerson;
use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\InvitationToStudio;
use App\Security\MailAllowance;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The list of the only addresses the site may write to
 * (App\Security\MailOnlyTo, MAIL_ONLY_TO), for a private staging site. Mail
 * here goes through the real mailer into the "array" transport, so what is
 * counted is what would have reached the mail server.
 */
class MailOnlyToTest extends TestCase
{
    use RefreshDatabase;

    private const LISTED = 'owner@example.com';

    private const ALSO_LISTED = 'artist@example.com';

    private const STRANGER = 'stranger@example.com';

    private const OTHER_STRANGER = 'visitor@example.com';

    /** @var list<array{level: string, line: string}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Event::listen(MessageLogged::class, function (MessageLogged $message): void {
            $this->logged[] = [
                'level' => $message->level,
                'line' => $message->message.' '.json_encode($message->context),
            ];
        });
    }

    // Off unless set.

    public function test_it_is_off_in_the_test_environment_and_by_default(): void
    {
        $this->assertSame('', (string) config('site.mail.only_to'));
    }

    public function test_without_a_list_every_recipient_is_written_to_as_before(): void
    {
        foreach ([null, '', '   ', " \t\n"] as $setting) {
            config(['site.mail.only_to' => $setting]);
            $this->forgetSent();

            $this->send(to: [self::STRANGER, self::LISTED], cc: [self::OTHER_STRANGER], bcc: ['Third@Example.com']);

            $email = $this->soleSent();
            $this->assertSame([self::STRANGER, self::LISTED], $this->addresses($email->getTo()));
            $this->assertSame([self::OTHER_STRANGER], $this->addresses($email->getCc()));
            $this->assertSame(['Third@Example.com'], $this->addresses($email->getBcc()));
        }

        $this->assertSame([], $this->warnings());
    }

    public function test_without_a_list_the_apps_own_emails_go_out_as_before(): void
    {
        $owner = User::factory()->owner()->create();
        app(InvitePerson::class)($owner, 'Ada', self::STRANGER, UserRole::Editor);

        $this->assertSame([self::STRANGER], $this->addresses($this->soleSent()->getTo()));
        $this->assertSame([], $this->warnings());
    }

    // On.

    public function test_a_listed_recipient_receives_and_nothing_is_logged(): void
    {
        $this->listIs(self::LISTED.','.self::ALSO_LISTED);

        $this->send(to: [self::LISTED]);

        $this->assertSame([self::LISTED], $this->addresses($this->soleSent()->getTo()));
        $this->assertSame([], $this->warnings());
    }

    public function test_an_email_to_a_stranger_is_not_sent_and_the_log_says_so_without_the_address(): void
    {
        $this->listIs(self::LISTED);

        $this->send(to: [self::STRANGER]);

        $this->assertCount(0, $this->sent());

        $warnings = $this->warnings();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('An email was not sent', $warnings[0]);
        $this->assertStringContainsString('MAIL_ONLY_TO', $warnings[0]);
        $this->assertStringContainsString('MailOnlyToTestMailable', $warnings[0]);
        $this->assertNoAddressIn($warnings[0]);
    }

    public function test_mixed_recipients_are_cut_down_to_the_listed_ones(): void
    {
        $this->listIs(self::LISTED.','.self::ALSO_LISTED);

        $this->send(to: [self::STRANGER, self::LISTED, self::OTHER_STRANGER, self::ALSO_LISTED]);

        $this->assertSame([self::LISTED, self::ALSO_LISTED], $this->addresses($this->soleSent()->getTo()));

        $warnings = $this->warnings();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('sent to fewer people', $warnings[0]);
        $this->assertStringContainsString('"recipients_removed":2', $warnings[0]);
        $this->assertNoAddressIn($warnings[0]);
    }

    public function test_copies_and_blind_copies_are_checked_too(): void
    {
        $this->listIs(self::LISTED.','.self::ALSO_LISTED);

        $this->send(
            to: [self::LISTED],
            cc: [self::STRANGER, self::ALSO_LISTED],
            bcc: [self::OTHER_STRANGER],
        );

        $email = $this->soleSent();
        $this->assertSame([self::LISTED], $this->addresses($email->getTo()));
        $this->assertSame([self::ALSO_LISTED], $this->addresses($email->getCc()));
        $this->assertSame([], $email->getBcc());
        $this->assertFalse($email->getHeaders()->has('Bcc'));
        $this->assertStringNotContainsString(self::STRANGER, $email->toString());
        $this->assertStringNotContainsString(self::OTHER_STRANGER, $email->toString());
        $this->assertCount(1, $this->warnings());
    }

    public function test_an_email_whose_only_listed_recipient_is_a_copy_still_goes_to_her_alone(): void
    {
        $this->listIs(self::LISTED);

        $this->send(to: [self::STRANGER], cc: [self::LISTED], bcc: [self::OTHER_STRANGER]);

        $email = $this->soleSent();
        $this->assertSame([], $email->getTo());
        $this->assertSame([self::LISTED], $this->addresses($email->getCc()));
        $this->assertSame([], $email->getBcc());
    }

    public function test_an_email_with_strangers_in_every_field_is_not_sent(): void
    {
        $this->listIs(self::LISTED);

        $this->send(to: [self::STRANGER], cc: [self::OTHER_STRANGER], bcc: ['third@example.com']);

        $this->assertCount(0, $this->sent());
        $this->assertCount(1, $this->warnings());
    }

    public function test_capitals_and_spaces_do_not_matter_on_either_side(): void
    {
        $this->listIs("  Owner@Example.COM ,\n\tartist@example.com  ,");

        $this->send(to: ['OWNER@example.com', 'Artist@Example.Com', self::STRANGER]);

        $this->assertSame(['OWNER@example.com', 'Artist@Example.Com'], $this->addresses($this->soleSent()->getTo()));
    }

    public function test_an_address_that_only_begins_or_ends_like_a_listed_one_is_a_stranger(): void
    {
        $this->listIs(self::LISTED);

        $this->send(to: ['not-'.self::LISTED, self::LISTED.'.invalid', 'owner@sub.example.com']);

        $this->assertCount(0, $this->sent());
    }

    public function test_every_mailer_is_covered(): void
    {
        $this->listIs(self::LISTED);
        config(['mail.mailers.second' => ['transport' => 'array']]);

        Mail::mailer('second')->to(self::STRANGER)->send(new MailOnlyToTestMailable);
        Mail::mailer('second')->to(self::LISTED)->send(new MailOnlyToTestMailable);

        $sent = Mail::mailer('second')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertSame([self::LISTED], $this->addresses($sent[0]->getOriginalMessage()->getTo()));

        // The "log" mailer writes an email into the log; a withheld one
        // never gets there.
        $this->logged = [];
        Mail::mailer('log')->to(self::STRANGER)->send(new MailOnlyToTestMailable);

        $this->assertCount(1, $this->logged);
        $this->assertSame('warning', $this->logged[0]['level']);
        $this->assertNoAddressIn($this->logged[0]['line']);
    }

    public function test_a_plain_text_email_with_no_class_is_covered_and_its_subject_is_not_logged(): void
    {
        $this->listIs(self::LISTED);

        Mail::raw('Hello.', function ($message): void {
            $message->to(self::STRANGER)->subject('For Stella Stranger');
        });

        $this->assertCount(0, $this->sent());
        $this->assertCount(1, $this->warnings());
        $this->assertStringNotContainsString('Stella', $this->warnings()[0]);
        $this->assertNoAddressIn($this->warnings()[0]);
    }

    // Notifications, queued and not.

    public function test_a_notification_is_withheld_from_a_stranger_and_sent_to_a_listed_address(): void
    {
        $this->listIs(self::LISTED);

        Notification::route('mail', self::STRANGER)->notify(new MailOnlyToTestNotification);
        $this->assertCount(0, $this->sent());

        Notification::route('mail', self::LISTED)->notify(new MailOnlyToTestNotification);
        $this->assertSame([self::LISTED], $this->addresses($this->soleSent()->getTo()));

        $this->assertCount(1, $this->warnings());
        $this->assertStringContainsString('MailOnlyToTestNotification', $this->warnings()[0]);
    }

    public function test_a_queued_notification_is_checked_when_the_worker_sends_it(): void
    {
        $this->listIs(self::LISTED);
        config(['queue.default' => 'database']);

        Notification::route('mail', self::STRANGER)->notify(new MailOnlyToQueuedTestNotification);
        Notification::route('mail', self::LISTED)->notify(new MailOnlyToQueuedTestNotification);

        $this->assertSame(2, DB::table('jobs')->count());
        $this->assertCount(0, $this->sent());
        $this->assertSame([], $this->warnings());

        // The worker stops after a job once the process uses more than its
        // limit (128 MB by default), and late in a whole run of the tests
        // this process does: the limit is the test run's, not the worker's.
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--memory' => 4096]);

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame([self::LISTED], $this->addresses($this->soleSent()->getTo()));

        $warnings = $this->warnings();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('MailOnlyToQueuedTestNotification', $warnings[0]);
        $this->assertNoAddressIn($warnings[0]);
    }

    // The application's own emails, from the request to the mailer.

    public function test_an_invitation_reaches_a_listed_address_and_no_other(): void
    {
        $this->listIs(self::LISTED);
        $owner = User::factory()->owner()->create();

        foreach ([self::STRANGER => 'Stella', 'Owner@Example.com' => 'Olive'] as $email => $name) {
            $this->actingAs($owner)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->post(route('studio.people.invitations.store'), ['name' => $name, 'email' => $email, 'role' => 'editor'])
                ->assertSessionHasNoErrors();
        }

        $email = $this->soleSent();
        $this->assertSame([self::LISTED], $this->addresses($email->getTo()));
        $this->assertStringContainsString('You are invited to the studio', (string) $email->getSubject());
        $this->assertStringContainsString('Olive', (string) $email->getTextBody());

        $warnings = $this->warnings();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString(InvitationToStudio::class, json_decode(strstr($warnings[0], '{') ?: '{}', true)['email'] ?? '');
        $this->assertNoAddressIn($warnings[0]);
        $this->assertStringNotContainsString('Stella', $warnings[0]);
    }

    public function test_a_password_reset_reaches_a_listed_account_and_no_other_and_the_answer_is_the_same(): void
    {
        $this->listIs(self::LISTED);
        $listed = User::factory()->editor()->create(['email' => self::LISTED]);
        $stranger = User::factory()->editor()->create(['email' => self::STRANGER]);

        $answers = [];

        foreach ([$stranger, $listed] as $account) {
            $this->flushSession();
            $response = $this->from(route('password.request'))->post(route('password.email'), ['email' => $account->email]);
            $answers[] = [$response->getStatusCode(), $response->headers->get('Location'), $response->getSession()?->get('status')];
        }

        $this->assertSame($answers[0], $answers[1]);

        $email = $this->soleSent();
        $this->assertSame([self::LISTED], $this->addresses($email->getTo()));
        $this->assertStringContainsString('Choose a new password', (string) $email->getSubject());

        $warnings = $this->warnings();
        $this->assertCount(1, $warnings);
        $this->assertNoAddressIn($warnings[0]);
    }

    // With the daily ceilings.

    public function test_an_email_withheld_is_still_counted_in_the_days_emails(): void
    {
        $this->listIs(self::LISTED);
        $owner = User::factory()->owner()->create();

        app(InvitePerson::class)($owner, 'Stella', self::STRANGER, UserRole::Editor);

        $this->assertCount(0, $this->sent());
        $this->assertSame(1, MailAllowance::sentToday());
    }

    public function test_the_per_account_ceiling_still_holds_with_a_list(): void
    {
        $this->listIs(self::LISTED);
        $listed = User::factory()->editor()->create(['email' => self::LISTED]);

        for ($i = 1; $i <= MailAllowance::PASSWORD_RESET_LINKS_PER_DAY + 3; $i++) {
            $this->travel(21)->minutes();
            $this->flushSession();
            $this->from(route('password.request'))->post(route('password.email'), ['email' => $listed->email]);
        }

        $this->assertCount(MailAllowance::PASSWORD_RESET_LINKS_PER_DAY, $this->sent());
    }

    // A list that is not well formed fails safe.

    public function test_an_entry_that_is_not_an_address_matches_nobody_and_the_list_stays_on(): void
    {
        // "*@example.com" is no pattern: it is one odd address, and
        // nobody else at example.com is let through by it.
        $this->listIs('example.com, @example.com, stranger, *@example.com, '.self::LISTED);

        $this->send(to: [self::STRANGER]);
        $this->send(to: ['anyone@example.com']);
        $this->assertCount(0, $this->sent());

        $this->send(to: [self::LISTED]);
        $this->assertSame([self::LISTED], $this->addresses($this->soleSent()->getTo()));

        // Said once, however many emails follow, and without the entries.
        $malformed = array_values(array_filter($this->warnings(), fn (string $line): bool => str_contains($line, 'not well formed')));
        $this->assertCount(1, $malformed);
        $this->assertStringContainsString('"entries_not_addresses":3', $malformed[0]);
        $this->assertNoAddressIn($malformed[0]);
        $this->assertStringNotContainsString('example.com', $malformed[0]);
    }

    public function test_a_list_separated_by_anything_but_commas_sends_to_nobody(): void
    {
        $this->listIs(self::LISTED.';'.self::ALSO_LISTED);

        $this->send(to: [self::LISTED]);
        $this->send(to: [self::ALSO_LISTED]);

        $this->assertCount(0, $this->sent());
    }

    public function test_a_list_of_only_commas_is_on_and_sends_to_nobody(): void
    {
        foreach ([',', ' , ,, '] as $setting) {
            $this->listIs($setting);
            $this->logged = [];

            $this->send(to: [self::LISTED]);
            $this->send(to: [self::STRANGER]);

            $this->assertCount(0, $this->sent());
            $this->assertCount(1, array_filter($this->warnings(), fn (string $line): bool => str_contains($line, 'not well formed')));
            $this->assertCount(2, array_filter($this->warnings(), fn (string $line): bool => str_contains($line, 'An email was not sent')));
        }
    }

    public function test_a_setting_that_is_not_text_is_read_as_text_and_fails_safe(): void
    {
        $this->listIs(true);

        $this->send(to: [self::LISTED]);

        $this->assertCount(0, $this->sent());
    }

    // Helpers.

    private function listIs(mixed $setting): void
    {
        config(['site.mail.only_to' => $setting]);
    }

    /**
     * @param  list<string>  $to
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     */
    private function send(array $to, array $cc = [], array $bcc = []): void
    {
        Mail::to($to)->cc($cc)->bcc($bcc)->send(new MailOnlyToTestMailable);
    }

    /**
     * Every email handed to the mail server.
     *
     * @return list<Email>
     */
    private function sent(): array
    {
        $emails = [];

        foreach (Mail::mailer()->getSymfonyTransport()->messages() as $message) {
            $email = $message->getOriginalMessage();
            $this->assertInstanceOf(Email::class, $email);

            // What the mail server is told to deliver to is what the
            // headers say, and nobody else.
            $this->assertEqualsCanonicalizing(
                $this->addresses([...$email->getTo(), ...$email->getCc(), ...$email->getBcc()]),
                $this->addresses($message->getEnvelope()->getRecipients()),
            );

            $emails[] = $email;
        }

        return $emails;
    }

    private function soleSent(): Email
    {
        $sent = $this->sent();
        $this->assertCount(1, $sent);

        return $sent[0];
    }

    private function forgetSent(): void
    {
        Mail::mailer()->getSymfonyTransport()->flush();
    }

    /**
     * @param  array<array-key, Address>  $addresses
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        return array_values(array_map(fn (Address $address): string => $address->getAddress(), $addresses));
    }

    /**
     * @return list<string>
     */
    private function warnings(): array
    {
        return array_values(array_map(
            fn (array $entry): string => $entry['line'],
            array_filter($this->logged, fn (array $entry): bool => $entry['level'] === 'warning'),
        ));
    }

    private function assertNoAddressIn(string $line): void
    {
        $this->assertStringNotContainsString('@', $line);

        foreach ([self::LISTED, self::ALSO_LISTED, self::STRANGER, self::OTHER_STRANGER] as $address) {
            $this->assertStringNotContainsStringIgnoringCase(strstr($address, '@', true) ?: $address, $line);
        }
    }
}

class MailOnlyToTestMailable extends Mailable
{
    public function build(): static
    {
        return $this->subject('A test email')->html('<p>Hello.</p>');
    }
}

class MailOnlyToTestNotification extends BaseNotification
{
    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('A test notice')->line('Hello.');
    }
}

class MailOnlyToQueuedTestNotification extends MailOnlyToTestNotification implements ShouldQueue
{
    use Queueable;
}
