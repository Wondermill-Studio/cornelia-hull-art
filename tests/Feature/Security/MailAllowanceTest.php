<?php

namespace Tests\Feature\Security;

use App\Actions\Account\EmailChange;
use App\Actions\People\InvitePerson;
use App\Enums\ActivityAction;
use App\Enums\UserRole;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Models\ActivityLogEntry;
use App\Models\User;
use App\Notifications\InvitationToStudio;
use App\Notifications\SignInPaused;
use App\Security\MailAllowance;
use App\Security\SignInLimits;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Security review A6: how many emails people outside the studio can cause
 * (App\Security\MailAllowance). Per account and per day, and for the whole
 * site; what a visitor sees never changes.
 */
class MailAllowanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_reset_links_stop_at_five_a_day_for_an_account_and_the_answer_stays_the_same(): void
    {
        $user = User::factory()->editor()->create(['name' => 'Cornelia']);
        $expected = $this->ask($user->email);

        for ($i = 2; $i <= 8; $i++) {
            $this->travel(21)->minutes();
            $this->assertSame($expected, $this->ask($user->email), "Request {$i} answered differently.");
        }

        Notification::assertSentToTimes($user, ResetPassword::class, MailAllowance::PASSWORD_RESET_LINKS_PER_DAY);

        // Logged once, by nobody, with no address.
        $entries = ActivityLogEntry::query()->where('action', ActivityAction::EmailsHeldBack)->get();
        $this->assertCount(1, $entries);
        $this->assertNull($entries->first()?->user_id);
        $this->assertStringContainsString('Cornelia: no more password reset emails', (string) $entries->first()?->summary);
        $this->assertStringNotContainsString('@', (string) $entries->first()?->summary);

        // A day after the first, links go out again.
        $this->travel(1)->days();
        $this->ask($user->email);
        Notification::assertSentToTimes($user, ResetPassword::class, MailAllowance::PASSWORD_RESET_LINKS_PER_DAY + 1);
    }

    public function test_a_link_held_back_does_not_replace_the_last_one_she_was_sent(): void
    {
        $user = User::factory()->editor()->create();

        for ($i = 1; $i <= MailAllowance::PASSWORD_RESET_LINKS_PER_DAY; $i++) {
            $this->travel(21)->minutes();
            $this->ask($user->email);
        }
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use (&$token): bool {
            $token = $n->token;

            return true;
        });

        $this->travel(21)->minutes();
        $this->ask($user->email);

        $this->assertTrue(app('auth.password.broker')->tokenExists($user, (string) $token), 'Her last link stopped working.');
    }

    public function test_she_hears_of_a_pause_on_her_password_at_most_once_a_day(): void
    {
        $user = User::factory()->editor()->create();

        $this->wrongPasswords($user);
        $this->travel(SignInLimits::PASSWORD_WINDOW_SECONDS + 1)->seconds();
        $this->wrongPasswords($user);

        // Paused twice, both logged, one email.
        $this->assertSame(2, ActivityLogEntry::query()->where('action', ActivityAction::SignInPaused)->count());
        Notification::assertSentToTimes($user, SignInPaused::class, 1);
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::EmailsHeldBack)->count());
    }

    public function test_she_hears_of_a_pause_on_codes_at_most_once_a_day(): void
    {
        $user = User::factory()->editor()->create();

        foreach ([1, 2] as $pause) {
            RateLimiter::increment('sign-in-code:account:'.$user->id, SignInLimits::CODE_WINDOW_SECONDS, SignInLimits::CODE_FAILURES - 1);
            $this->assertTrue(SignInLimits::reserveCode($user));
            SignInLimits::codeFailed($user);
            // An owner's reset ends the pause; the next one is the same day.
            SignInLimits::clearCodes($user);
        }

        $this->assertSame(2, ActivityLogEntry::query()->where('action', ActivityAction::SignInPaused)->count());
        Notification::assertSentToTimes($user, SignInPaused::class, 1);
    }

    public function test_the_sites_daily_ceiling_holds_back_outsiders_emails_but_never_the_studios(): void
    {
        config(['site.mail.outsider_daily_limit' => 3]);
        $owner = User::factory()->owner()->create();
        [$first, $second] = User::factory()->editor()->count(2)->create()->all();

        // The studio sends two invitations: counted.
        app(InvitePerson::class)($owner, 'Ada', 'ada@example.com', UserRole::Editor);
        app(InvitePerson::class)($owner, 'Bea', 'bea@example.com', UserRole::Editor);
        $this->assertSame(2, MailAllowance::sentToday());

        // One reset link fits under the ceiling; the next does not.
        $expected = $this->ask($first->email);
        $this->assertSame($expected, $this->ask($second->email));
        Notification::assertSentTo($first, ResetPassword::class);
        Notification::assertNotSentTo($second, ResetPassword::class);

        // Logged once for the site, by nobody, with no address.
        $this->ask($second->email, '198.51.100.9');
        $entries = ActivityLogEntry::query()->where('action', ActivityAction::EmailsHeldBack)->get();
        $this->assertCount(1, $entries);
        $this->assertNull($entries->first()?->user_id);
        $this->assertNull($entries->first()?->subject_type);
        $this->assertStringNotContainsString('@', (string) $entries->first()?->summary);

        // The studio's own mail still goes out, and is still counted.
        app(InvitePerson::class)($owner, 'Cat', 'cat@example.com', UserRole::Editor);
        Notification::assertSentOnDemandTimes(InvitationToStudio::class, 3);

        // Notices of a pause are held back the same way.
        $this->wrongPasswords($second);
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::SignInPaused)->count());
        Notification::assertNotSentTo($second, SignInPaused::class);
    }

    public function test_an_email_held_back_by_the_sites_ceiling_takes_nothing_from_her_own_allowance(): void
    {
        config(['site.mail.outsider_daily_limit' => 1]);
        [$first, $second] = User::factory()->editor()->count(2)->create()->all();

        $this->ask($first->email);
        $this->ask($second->email);

        Notification::assertSentTo($first, ResetPassword::class);
        Notification::assertNotSentTo($second, ResetPassword::class);
        $this->assertSame(1, RateLimiter::attempts('mail:password-reset:account:'.$first->id));
        $this->assertSame(0, RateLimiter::attempts('mail:password-reset:account:'.$second->id), 'A link the site held back was counted against her.');
    }

    public function test_a_link_the_broker_refuses_within_the_minute_takes_nothing_from_her_allowance(): void
    {
        $user = User::factory()->editor()->create();

        $this->ask($user->email);
        $this->travel(30)->seconds();
        $this->ask($user->email);

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
        $this->assertSame(1, RateLimiter::attempts('mail:password-reset:account:'.$user->id), 'A link the broker would not send was counted against her.');
        $this->assertSame(1, MailAllowance::sentToday());
    }

    public function test_a_turned_off_account_hears_of_no_pause_and_nothing_is_counted(): void
    {
        $user = User::factory()->editor()->disabled()->create();

        $this->wrongPasswords($user);

        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::SignInPaused)->count(), 'Signing in was not paused.');
        Notification::assertNotSentTo($user, SignInPaused::class);
        $this->assertFalse(MailAllowance::forOutsider('sign-in-paused:code', $user, MailAllowance::SIGN_IN_NOTICES_PER_DAY, 'emails about a pause on code sign-in'));
        $this->assertSame(0, RateLimiter::attempts('mail:sign-in-paused:password:account:'.$user->id));
        $this->assertSame(0, RateLimiter::attempts('mail:sign-in-paused:code:account:'.$user->id));
        $this->assertSame(0, MailAllowance::sentToday());
        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::EmailsHeldBack)->count());
    }

    public function test_the_ceiling_is_forty_unless_configured(): void
    {
        $this->assertSame(40, MailAllowance::outsiderLimit());
    }

    public function test_asking_to_change_the_email_address_is_limited_to_five_a_day_in_words(): void
    {
        $user = User::factory()->editor()->create();

        for ($i = 1; $i <= MailAllowance::EMAIL_CHANGES_PER_DAY; $i++) {
            app(EmailChange::class)->request($user, "new-{$i}@example.com");
        }

        try {
            app(EmailChange::class)->request($user, 'one-more@example.com');
            $this->fail('A sixth request in a day sent its emails.');
        } catch (ValidationException $refused) {
            $this->assertStringStartsWith('You have asked to change your email address several times today', (string) collect($refused->errors())->flatten()->first());
        }

        $this->assertSame('new-5@example.com', $user->fresh()?->pending_email);
        // Two emails each, counted for the site.
        $this->assertSame(2 * MailAllowance::EMAIL_CHANGES_PER_DAY, MailAllowance::sentToday());
    }

    /**
     * @return array{int, string|null, mixed, mixed}
     */
    private function ask(string $email, string $ip = '127.0.0.1'): array
    {
        $this->flushSession();
        $response = $this->from(route('password.request'))
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post(route('password.email'), ['email' => $email]);

        return $this->answer($response);
    }

    /**
     * @return array{int, string|null, mixed, mixed}
     */
    private function answer(TestResponse $response): array
    {
        $this->assertSame(PasswordResetLinkController::ANSWER, $response->getSession()?->get('status'));

        return [
            $response->getStatusCode(),
            $response->headers->get('Location'),
            $response->getSession()?->get('status'),
            $response->getSession()?->get('errors'),
        ];
    }

    private function wrongPasswords(User $user): void
    {
        for ($i = 0; $i < SignInLimits::PASSWORD_FAILURES; $i++) {
            $this->flushSession();
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$i])
                ->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-'.$i]);
        }
    }
}
