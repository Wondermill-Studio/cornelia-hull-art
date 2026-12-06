<?php

namespace Tests\Feature\Security;

use App\Actions\Account\ResetTwoFactor;
use App\Actions\People\DisablePerson;
use App\Actions\People\EnablePerson;
use App\Actions\People\RevokeAccess;
use App\Actions\People\SendSetUpLink;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Http\Controllers\Auth\SetUpLinkController;
use App\Models\ActivityLogEntry;
use App\Models\SetUpLink;
use App\Models\User;
use App\Notifications\SetUpYourSignIn;
use App\Notifications\TwoFactorWasReset;
use App\Security\LinkToken;
use App\Security\SetUpLinks;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\CarriesStoredSession;
use Tests\Support\ReadsStoredSessions;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * Security review finding M-5, closed in work package 11: an account with no
 * second factor signs in with its password only in a browser that has just
 * opened a valid, single-use set-up link for that same account
 * (App\Security\SetUpLinks).
 */
class SetUpLinksTest extends TestCase
{
    use CarriesStoredSession, ReadsStoredSessions, RefreshDatabase, TwoFactorCodes;

    // Without the link, the password alone is refused.

    public function test_the_password_alone_does_not_sign_in_an_account_without_a_second_factor(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();

        $this->signIn($user)->assertSessionHasErrors(['email' => SetUpLinks::REFUSED]);

        $this->assertGuest();
        $this->assertNull(session('login.id'));
        // The password was right: it is not counted as a wrong one.
        $this->assertSame(0, RateLimiter::attempts('sign-in-password:account:'.$user->id));
    }

    public function test_a_wrong_password_gets_the_usual_answer_not_the_set_up_message(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();

        $response = $this->post(route('login.store'), ['email' => $user->email, 'password' => 'not-the-password']);

        $response->assertSessionHasErrors('email');
        $this->assertNotSame(SetUpLinks::REFUSED, session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_with_the_link_opened_first_she_is_signed_in_and_held_on_set_up(): void
    {
        $user = User::factory()->administrator()->withoutTwoFactor()->create();
        $link = SetUpLinks::issue($user);

        $this->get($link)
            ->assertStatus(303)
            ->assertRedirect(route('login'))
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSessionHas('status', SetUpLinkController::OPENED);

        $this->signIn($user)->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($user);
        $this->get(route('studio.home'))->assertRedirect(route('studio.secure-account'));
        $this->get(route('studio.secure-account'))->assertOk();
    }

    public function test_the_link_works_once(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $link = SetUpLinks::issue($user);

        $this->get($link);
        $this->signIn($user)->assertRedirect(route('studio.home'));
        $this->assertSame(0, SetUpLink::query()->count());

        // Signed out, the same browser cannot sign in with it again...
        $this->post(route('logout'));
        $this->signIn($user)->assertSessionHasErrors(['email' => SetUpLinks::REFUSED]);
        $this->assertGuest();

        // ...nor open it again.
        $this->get($link)->assertRedirect(route('set-up.show'));
        $this->get(route('set-up.show'))->assertInertia(fn (Assert $page) => $page->component('auth/link-unusable'));
    }

    public function test_opening_the_link_uses_nothing_up(): void
    {
        // A mail program that follows links to check them must not spend it.
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $link = SetUpLinks::issue($user);

        $this->get($link);
        $this->flushSession();
        $this->get($link)->assertRedirect(route('login'));

        $this->signIn($user)->assertRedirect(route('studio.home'));
    }

    public function test_the_permission_belongs_to_the_browser_session_that_opened_the_link(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->get(SetUpLinks::issue($user));

        // Another browser: a new, empty session.
        $this->flushSession();
        $this->signIn($user)->assertSessionHasErrors(['email' => SetUpLinks::REFUSED]);
        $this->assertGuest();
        $this->assertSame(1, SetUpLink::query()->count(), 'The refused attempt used the link up.');
    }

    public function test_another_accounts_link_does_not_help(): void
    {
        $alice = User::factory()->editor()->withoutTwoFactor()->create();
        $bob = User::factory()->editor()->withoutTwoFactor()->create();

        $this->get(SetUpLinks::issue($alice));

        $this->signIn($bob)->assertSessionHasErrors(['email' => SetUpLinks::REFUSED]);
        $this->assertGuest();

        // Alice's link is untouched, and still hers.
        $this->signIn($alice)->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($alice);
    }

    public function test_a_link_does_not_help_an_account_that_has_a_second_factor(): void
    {
        $user = User::factory()->editor()->create();
        $this->get(SetUpLinks::issue($user));

        // Still asked for the code: the link skips nothing.
        $this->signIn($user)->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
    }

    public function test_an_expired_link_does_nothing(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $link = SetUpLinks::issue($user);

        $this->travel(SetUpLinks::HOURS)->hours();
        $this->travel(1)->minutes();

        $this->get($link)->assertRedirect(route('set-up.show'));
        $this->signIn($user)->assertSessionHasErrors(['email' => SetUpLinks::REFUSED]);
        $this->assertGuest();
    }

    public function test_a_link_that_expires_after_it_was_opened_does_not_sign_in(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $link = SetUpLinks::issue($user);

        $this->travel(SetUpLinks::HOURS * 60 - 5)->minutes();
        $this->get($link)->assertRedirect(route('login'));
        $this->travel(10)->minutes();

        $this->signIn($user)->assertSessionHasErrors(['email' => SetUpLinks::REFUSED]);
        $this->assertGuest();
    }

    public function test_the_browser_must_sign_in_within_an_hour_of_opening_the_link(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $link = SetUpLinks::issue($user);

        $this->get($link);
        $this->travel(SetUpLinks::SESSION_MINUTES + 1)->minutes();
        $this->signIn($user)->assertSessionHasErrors(['email' => SetUpLinks::REFUSED]);
        $this->assertGuest();

        // Opening it again (it is still live) starts the hour again.
        $this->get($link)->assertRedirect(route('login'));
        $this->signIn($user)->assertRedirect(route('studio.home'));
    }

    public function test_a_newer_link_replaces_the_older_one(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $old = SetUpLinks::issue($user);
        $this->get($old);

        $new = SetUpLinks::issue($user);

        $this->signIn($user)->assertSessionHasErrors(['email' => SetUpLinks::REFUSED]);
        $this->get($old)->assertRedirect(route('set-up.show'));
        $this->get($new)->assertRedirect(route('login'));
        $this->signIn($user)->assertRedirect(route('studio.home'));
    }

    public function test_a_disabled_accounts_link_does_nothing(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $link = SetUpLinks::issue($user);
        $user->forceFill(['disabled_at' => now()])->save();

        $this->get($link)->assertRedirect(route('set-up.show'));
        $response = $this->signIn($user)->assertSessionHasErrors('email');
        $this->assertNotSame(SetUpLinks::REFUSED, session('errors')->first('email'));
        $this->assertGuest();
        unset($response);
    }

    public function test_disabling_deletes_the_link_so_it_does_not_work_again_after_enabling(): void
    {
        $owner = User::factory()->owner()->create();
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $link = SetUpLinks::issue($user);

        app(DisablePerson::class)($owner, $user);
        $this->assertSame(0, SetUpLink::query()->where('user_id', $user->id)->count());

        app(EnablePerson::class)($owner, $user);
        $this->get($link)->assertRedirect(route('set-up.show'));
        $this->refusal($user);

        // A new one, sent by an owner, works.
        $this->flushSession();
        $this->get(SetUpLinks::issue($user))->assertRedirect(route('login'));
        $this->signIn($user)->assertRedirect(route('studio.home'));
    }

    public function test_a_password_reset_in_the_middle_of_setting_up_keeps_the_link(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        SetUpLinks::issue($user);

        app(RevokeAccess::class)($user, RevocationReason::PasswordReset);

        $this->assertSame(1, SetUpLink::query()->where('user_id', $user->id)->count());
    }

    public function test_a_session_planted_before_the_link_is_opened_cannot_use_it(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->administrator()->withoutTwoFactor()->create();
        $link = SetUpLinks::issue($user);

        $planted = $this->get(route('login'))->getCookie(config('session.cookie'))?->getValue();
        $this->assertIsString($planted);
        $this->assertTrue(DB::table('sessions')->where('id', $planted)->exists());

        $this->app['session']->driver()->flush();
        $opened = $this->withCookie(config('session.cookie'), $planted)->get($link)->assertRedirect(route('login'));
        $hers = $opened->getCookie(config('session.cookie'))?->getValue();
        $this->assertNotSame($planted, $hers);
        $this->assertFalse(DB::table('sessions')->where('id', $planted)->exists());

        // Whoever planted it, knowing her password, gets the usual refusal.
        $this->app['session']->driver()->flush();
        $this->travel(61)->seconds();
        $this->withCookie(config('session.cookie'), $planted)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => SetUpLinks::REFUSED]);
        $this->assertGuest();
        $this->assertSame(1, SetUpLink::query()->count(), 'The planted session used the link up.');
    }

    /**
     * One message for every reason the link does not help: no link opened in
     * this browser, another account's link, an expired one, one already
     * used, one replaced by a newer one, and one opened too long ago. It says
     * no more than a right password already says: this account has not
     * finished setting up.
     */
    public function test_the_refusal_is_the_same_whatever_the_reason(): void
    {
        $messages = [];
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $other = User::factory()->editor()->withoutTwoFactor()->create();

        $messages['no link'] = $this->refusal($user);

        $this->get(SetUpLinks::issue($other));
        $messages["another account's link"] = $this->refusal($user);

        $this->flushSession();
        $expired = SetUpLinks::issue($user);
        $this->get($expired);
        SetUpLink::query()->where('user_id', $user->id)->update(['expires_at' => now()->subMinute()]);
        $messages['expired'] = $this->refusal($user);

        $this->flushSession();
        $this->get(SetUpLinks::issue($user));
        $this->signIn($user);
        $this->post(route('logout'));
        $messages['used'] = $this->refusal($user);

        $this->flushSession();
        $this->get(SetUpLinks::issue($user));
        SetUpLinks::issue($user);
        $messages['replaced'] = $this->refusal($user);

        $this->flushSession();
        $this->get(SetUpLinks::issue($user));
        $this->travel(SetUpLinks::SESSION_MINUTES + 1)->minutes();
        $messages['opened too long ago'] = $this->refusal($user);

        $this->assertSame(array_fill_keys(array_keys($messages), SetUpLinks::REFUSED), $messages);
    }

    public function test_every_link_that_cannot_be_used_gets_the_same_answer(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $expired = SetUpLinks::issue($user);
        SetUpLink::query()->update(['expires_at' => now()->subMinute()]);
        $replaced = SetUpLinks::issue($user);
        SetUpLinks::issue($user);

        $answers = [];

        foreach ([
            'unknown' => route('set-up.open', ['token' => LinkToken::generate()]),
            'garbled' => route('set-up.open', ['token' => 'abc%20def']),
            'too long' => route('set-up.open', ['token' => LinkToken::generate().'x']),
            'expired' => $expired,
            'replaced' => $replaced,
        ] as $kind => $link) {
            $this->flushSession();
            $response = $this->get($link);
            $answers[$kind] = [$response->getStatusCode(), $response->headers->get('Location')];
            $this->assertNull(session('set_up_link'), $kind);
            $page = $this->get(route('set-up.show'))->assertOk()->viewData('page');
            $answers[$kind][] = [$page['component'], json_encode($page['props']['errors'] ?? null)];
        }

        $this->assertCount(1, array_unique(array_map('serialize', $answers)), json_encode($answers, JSON_PRETTY_PRINT) ?: '');
        $this->assertSame([303, route('set-up.show'), ['auth/link-unusable', '{}']], $answers['unknown']);
    }

    public function test_someone_signed_in_here_is_not_given_the_link(): void
    {
        $owner = User::factory()->owner()->create();
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $link = SetUpLinks::issue($user);

        $this->actingAs($owner)->get($link)->assertRedirect(route('set-up.show'));
        $this->assertNull(session('set_up_link'));
        $this->get(route('set-up.show'))->assertInertia(fn (Assert $page) => $page
            ->component('auth/link-signed-in')
            ->where('signedInAs', $owner->name));
        $this->assertSame(1, SetUpLink::query()->count());
    }

    // Two sign-ins with one link at once: only one can claim it.

    public function test_only_one_of_two_sign_ins_can_use_a_link(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->get(SetUpLinks::issue($user));
        $opened = session('set_up_link');

        // The first browser signs in; the second holds the same opened link
        // (as if the two had opened it at the same moment).
        $this->signIn($user)->assertRedirect(route('studio.home'));

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->withSession(['set_up_link' => $opened]);
        $this->signIn($user)->assertSessionHasErrors(['email' => SetUpLinks::REFUSED]);
        $this->assertGuest();
    }

    // The owner's reset, end to end.

    public function test_a_reset_emails_the_link_and_setting_up_ends_every_other_session(): void
    {
        config(['session.driver' => 'database']);
        Notification::fake();
        $owner = User::factory()->owner()->create();
        $user = User::factory()->editor()->create();

        app(ResetTwoFactor::class)($owner, $user);

        $link = null;
        Notification::assertSentTo($user, TwoFactorWasReset::class, function (TwoFactorWasReset $notification) use (&$link, $user): bool {
            $link = $notification->link;
            $mail = $notification->toMail($user);
            $this->assertSame($link, $mail->actionUrl);
            $this->assertStringContainsString('works once', implode(' ', $mail->outroLines));

            return true;
        });
        $this->assertIsString($link);

        // Somewhere else, a session left from before (say, a lost laptop
        // that had been signed in again with the password and the link).
        DB::table('sessions')->insert([
            'id' => 'another-session', 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'x', 'payload' => base64_encode(serialize([])), 'last_activity' => time(),
        ]);

        $this->get($link)->assertRedirect(route('login'));
        $this->signIn($user)->assertRedirect(route('studio.home'));
        $this->get(route('studio.secure-account'))->assertOk();

        $this->postJson(route('two-factor.enable'))->assertOk();
        $this->withStoredSession()->postJson(route('two-factor.confirm'), ['code' => $this->codeFor($user)])->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => 'another-session']);
        // The browser now sends the renewed session's cookie.
        $this->withStoredSession()->get(route('studio.home'))->assertOk();
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::TwoFactorReset)->count());
    }

    // "Send a new set-up link" (People).

    public function test_an_owner_sends_a_new_link_and_the_old_one_stops_working(): void
    {
        Notification::fake();
        $owner = User::factory()->owner()->create();
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $old = SetUpLinks::issue($user);

        app(SendSetUpLink::class)($owner, $user);

        $this->get($old)->assertRedirect(route('set-up.show'));

        $new = null;
        Notification::assertSentTo($user, SetUpYourSignIn::class, function (SetUpYourSignIn $notification) use (&$new): bool {
            $new = $notification->link;

            return true;
        });
        $this->get((string) $new)->assertRedirect(route('login'));
        $this->signIn($user)->assertRedirect(route('studio.home'));

        $entry = ActivityLogEntry::query()->where('action', ActivityAction::SetUpLinkSent)->sole();
        $this->assertSame($owner->id, $entry->user_id);
        $this->assertSame($user->id, $entry->subject_id);
    }

    public function test_only_an_owner_sends_a_link_and_only_to_someone_who_needs_one(): void
    {
        Notification::fake();
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $editor = User::factory()->editor()->withoutTwoFactor()->create();
        $withFactor = User::factory()->editor()->create();
        $disabled = User::factory()->editor()->withoutTwoFactor()->disabled()->create();
        $ownerWithout = User::factory()->owner()->withoutTwoFactor()->create();
        $adminWithout = User::factory()->administrator()->withoutTwoFactor()->create();

        foreach ([[$admin, $editor], [$admin, $ownerWithout], [$admin, $adminWithout], [$editor, $editor], [$owner, $withFactor], [$owner, $disabled], [$owner, $owner]] as [$actor, $target]) {
            try {
                app(SendSetUpLink::class)($actor, $target);
                $this->fail("{$actor->name} sent {$target->name} a set-up link.");
            } catch (AuthorizationException) {
                // expected
            }
        }

        $this->assertSame(0, SetUpLink::query()->count());
        Notification::assertNothingSent();
        $this->assertSame(0, ActivityLogEntry::query()->count());

        app(SendSetUpLink::class)($owner, $ownerWithout);
        $this->assertSame(1, SetUpLink::query()->count());
    }

    // Secrets.

    public function test_the_token_is_never_stored_logged_or_shown(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });
        $this->storeSessionsInDatabase();
        Notification::fake();
        $owner = User::factory()->owner()->create();
        $user = User::factory()->editor()->create();

        app(ResetTwoFactor::class)($owner, $user);
        $link = '';
        Notification::assertSentTo($user, TwoFactorWasReset::class, function (TwoFactorWasReset $notification) use (&$link): bool {
            $link = $notification->link;

            return true;
        });
        $token = basename($link);
        $this->assertSame(LinkToken::LENGTH, strlen($token));

        $this->get($link);
        $session = session()->all();
        $login = $this->get(route('login'));
        $this->signIn($user);
        $secure = $this->get(route('studio.secure-account'));

        foreach ([
            'set-up links' => DB::table('set_up_links')->get()->toJson(),
            'activity log' => ActivityLogEntry::query()->get()->toJson(),
            'sessions' => $this->storedSessions(),
            'session' => (string) json_encode($session),
            'sign-in page' => (string) $login->getContent(),
            'set-up page' => (string) $secure->getContent(),
            'logs' => implode("\n", $logged),
        ] as $where => $text) {
            $this->assertStringNotContainsString($token, $text, "The token is in the {$where}.");
        }
    }

    // Housekeeping.

    public function test_expired_links_are_pruned_daily(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $other = User::factory()->editor()->withoutTwoFactor()->create();
        SetUpLinks::issue($user);
        SetUpLinks::issue($other);
        SetUpLink::query()->where('user_id', $other->id)->update(['expires_at' => now()->subMinute()]);

        $this->artisan('model:prune', ['--model' => [SetUpLink::class]])->assertSuccessful();

        $this->assertSame([$user->id], SetUpLink::query()->pluck('user_id')->all());

        $events = collect(app(Schedule::class)->events())
            ->filter(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'model:prune')
                && str_contains((string) $event->command, 'SetUpLink')
                && str_contains((string) $event->command, 'Invitation'));
        $this->assertSame('0 0 * * *', $events->sole()->expression);
    }

    // The console's set-up link.

    public function test_the_console_prints_a_new_link_only_for_an_account_that_needs_one(): void
    {
        $owner = User::factory()->owner()->withoutTwoFactor()->create(['email' => 'ada@example.com']);
        User::factory()->owner()->create(['email' => 'has-factor@example.com']);

        $this->artisan('studio:set-up-link')
            ->expectsQuestion('Email address of the account', 'ADA@example.com ')
            ->expectsOutputToContain('/set-up/')
            ->assertSuccessful();
        $this->assertSame([$owner->id], SetUpLink::query()->pluck('user_id')->all());
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::SetUpLinkSent)->whereNull('user_id')->count());

        foreach (['has-factor@example.com', 'nobody@example.com'] as $email) {
            $this->artisan('studio:set-up-link')
                ->expectsQuestion('Email address of the account', $email)
                ->doesntExpectOutputToContain('/set-up/')
                ->assertFailed();
        }

        $this->artisan('studio:set-up-link', ['--no-interaction' => true])
            ->expectsOutputToContain('only runs interactively')
            ->assertFailed();
        $this->assertSame(1, SetUpLink::query()->count());
    }

    /**
     * The sign-in form, a minute after the last try, so the sign-in route's
     * own limit (five a minute per address) never answers instead.
     */
    private function signIn(User $user): TestResponse
    {
        $this->travel(61)->seconds();

        return $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    }

    private function refusal(User $user): ?string
    {
        $this->signIn($user)->assertSessionHasErrors('email');
        $this->assertGuest();

        return session('errors')?->first('email');
    }
}
