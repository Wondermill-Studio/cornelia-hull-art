<?php

namespace Tests\Feature\Security;

use App\Actions\Account\EmailChange;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\ActivityLogEntry;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\ConfirmNewEmailAddress;
use App\Notifications\EmailAddressChanged;
use App\Notifications\EmailChangeRequested;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * Changing the email address without ever locking anyone out
 * (App\Actions\Account\EmailChange): the current address stays in force until
 * the new one is confirmed from a link sent to it.
 */
class EmailChangeTest extends TestCase
{
    use RefreshDatabase, TwoFactorCodes;

    public function test_asking_keeps_the_current_address_and_mails_both(): void
    {
        Notification::fake();
        $user = User::factory()->administrator()->create(['email' => 'cornelia@example.com']);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('account-email.store'), ['email' => 'Cornelia@Example.org'])
            ->assertRedirect(route('account-email.show'))
            ->assertSessionHasNoErrors();

        $fresh = $user->fresh();
        $this->assertSame('cornelia@example.com', $fresh?->email);
        $this->assertNotNull($fresh?->email_verified_at);
        $this->assertSame('cornelia@example.org', $fresh?->pending_email);

        Notification::assertSentTo(new AnonymousNotifiable, ConfirmNewEmailAddress::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'cornelia@example.org');
        Notification::assertSentTo($user, EmailChangeRequested::class);
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::EmailChangeRequested)->count());

        $this->get(route('account-email.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/account/email')
                ->where('email', 'cornelia@example.com')
                ->where('pendingEmail', 'cornelia@example.org'));
    }

    public function test_a_mistyped_address_locks_nobody_out(): void
    {
        Notification::fake();
        $user = User::factory()->administrator()->create(['email' => 'cornelia@example.com']);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('account-email.store'), ['email' => 'cornelai@exmaple.com'])
            ->assertSessionHasNoErrors();

        // The studio still opens, and she signs in as before.
        $this->get(route('studio.home'))->assertOk();
        $this->post(route('logout'));
        $this->signInWithCode($user)->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($user);
        $this->get(route('studio.home'))->assertOk();

        // A password reset still goes to the address she has.
        $this->post(route('logout'));
        $this->post(route('password.email'), ['email' => 'cornelia@example.com'])->assertSessionHas('status');

        // And she can cancel it.
        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('account-email.destroy'))
            ->assertRedirect(route('account-email.show'));
        $this->assertNull($user->fresh()?->pending_email);
    }

    public function test_the_link_changes_the_address_already_verified(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create(['email' => 'old@example.com']);
        $this->requestChange($user, 'new@example.com');

        $this->actingAs($user)->get($this->linkFromEmail())->assertRedirect(route('profile.edit'));

        $fresh = $user->fresh();
        $this->assertSame('new@example.com', $fresh?->email);
        $this->assertNotNull($fresh?->email_verified_at);
        $this->assertNull($fresh?->pending_email);
        $entry = ActivityLogEntry::query()->where('action', ActivityAction::EmailChanged)->sole();
        $this->assertStringContainsString('from old@example.com to new@example.com', $entry->summary);

        // Used once: it does nothing the second time.
        $this->get($this->linkFromEmail())->assertRedirect(route('profile.edit'));
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::EmailChanged)->count());
    }

    /**
     * Security review L-4: the old address is told once the change is done,
     * and every other session and trusted device goes; this one stays.
     */
    public function test_the_change_tells_the_old_address_and_signs_out_everywhere_else(): void
    {
        Notification::fake();
        config(['session.driver' => 'database']);
        $user = User::factory()->editor()->create(['email' => 'old@example.com']);
        TrustedDevice::factory()->for($user)->create();
        DB::table('sessions')->insert([
            'id' => 'somewhere-else', 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => '', 'last_activity' => time(),
        ]);
        $token = $user->remember_token;
        $this->requestChange($user, 'new@example.com');
        Notification::assertNotSentTo(new AnonymousNotifiable, EmailAddressChanged::class);

        $this->get($this->linkFromEmail())->assertRedirect(route('profile.edit'));

        Notification::assertSentOnDemand(
            EmailAddressChanged::class,
            function (EmailAddressChanged $notification, array $channels, AnonymousNotifiable $notifiable): bool {
                $mail = $notification->toMail($notifiable);

                return $notifiable->routes === ['mail' => 'old@example.com']
                    && $notification->newEmail === 'new@example.com'
                    && $mail->actionUrl === null;
            },
        );
        Notification::assertSentOnDemandTimes(EmailAddressChanged::class, 1);

        $this->assertDatabaseMissing('sessions', ['id' => 'somewhere-else']);
        $this->assertSame(0, $user->trustedDevices()->count());
        $this->assertNotSame($token, $user->fresh()?->remember_token);
        $this->assertAuthenticatedAs($user);
        $this->get(route('studio.home'))->assertOk();
        $this->assertStringContainsString(
            RevocationReason::EmailChanged->label(),
            (string) ActivityLogEntry::query()->where('summary', 'like', '%'.RevocationReason::EmailChanged->label().'%')->value('summary'),
        );
    }

    public function test_the_link_works_only_for_the_person_who_asked_signed_in(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create(['email' => 'old@example.com']);
        $this->requestChange($user, 'new@example.com');
        $link = $this->linkFromEmail();

        Auth::logout();
        $this->get($link)->assertRedirect(route('login'));

        $this->actingAs(User::factory()->owner()->create())->get($link)->assertForbidden();

        $this->assertSame('old@example.com', $user->fresh()?->email);
    }

    public function test_a_tampered_expired_cancelled_or_replaced_link_changes_nothing(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create(['email' => 'old@example.com']);
        $this->requestChange($user, 'first@example.com');
        $first = $this->linkFromEmail();

        // Tampered: another address's hash with the same signature.
        $tampered = str_replace(EmailChange::hash('first@example.com'), EmailChange::hash('evil@example.com'), $first);
        $this->actingAs($user)->get($tampered)->assertForbidden();

        // Replaced: one pending change at a time; the first link is dead.
        $this->requestChange($user, 'second@example.com');
        $this->actingAs($user)->get($first)->assertRedirect(route('profile.edit'));
        $this->assertSame('old@example.com', $user->fresh()?->email);
        $this->assertSame('second@example.com', $user->fresh()?->pending_email);

        // Expired.
        $second = $this->linkFromEmail();
        $this->travel(61)->minutes();
        $this->actingAs($user)->get($second)->assertForbidden();
        $this->travelBack();

        // Cancelled.
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->delete(route('account-email.destroy'));
        $this->actingAs($user)->get($second)->assertRedirect(route('profile.edit'));

        $this->assertSame('old@example.com', $user->fresh()?->email);
        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::EmailChanged)->count());
    }

    public function test_an_address_taken_meanwhile_is_not_taken_over(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create(['email' => 'old@example.com']);
        $this->requestChange($user, 'wanted@example.com');
        User::factory()->create(['email' => 'wanted@example.com']);

        $this->actingAs($user)->get($this->linkFromEmail())->assertRedirect(route('profile.edit'));

        $this->assertSame('old@example.com', $user->fresh()?->email);
    }

    public function test_an_address_taken_in_the_same_instant_gets_the_same_plain_answer(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create(['email' => 'old@example.com']);
        $this->requestChange($user, 'wanted@example.com');
        $link = $this->linkFromEmail();

        // Another account takes the address after the check and before the
        // save (an invitation accepted at that instant): the unique index
        // refuses the save.
        $taken = false;
        User::updating(function (User $changing) use (&$taken): void {
            if (! $taken && $changing->email === 'wanted@example.com') {
                $taken = true;
                DB::table('users')->insert(['name' => 'Someone Else', 'email' => 'wanted@example.com', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        // Not a server error: back to her account page with the answer an
        // address taken a moment sooner gets (EmailController::confirm).
        $this->actingAs($user)->get($link)->assertRedirect(route('profile.edit'));
        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::EmailChanged)->count());

        // (The row the listener inserted was inside the same transaction, so
        // it went with the rollback; a real one would be another request's.)
        $this->assertTrue($taken);
        $this->assertSame('old@example.com', $user->fresh()?->email);
    }

    public function test_asking_needs_fresh_authentication_and_a_real_new_address(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create(['email' => 'old@example.com']);

        $this->actingAs($user)->get(route('account-email.show'))->assertRedirect(route('password.confirm'));
        $this->actingAs($user)->post(route('account-email.store'), ['email' => 'new@example.com'])->assertRedirect(route('password.confirm'));
        $this->assertNull($user->fresh()?->pending_email);

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post(route('account-email.store'), ['email' => 'OLD@example.com'])->assertSessionHasErrors('email');
        $this->post(route('account-email.store'), ['email' => 'not an address'])->assertSessionHasErrors('email');
        $this->assertNull($user->fresh()?->pending_email);
        Notification::assertNothingSent();
    }

    private function requestChange(User $user, string $email): void
    {
        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('account-email.store'), ['email' => $email])
            ->assertSessionHasNoErrors();
    }

    private function linkFromEmail(): string
    {
        $url = null;

        Notification::assertSentTo(new AnonymousNotifiable, ConfirmNewEmailAddress::class, function (ConfirmNewEmailAddress $notification, array $channels, AnonymousNotifiable $notifiable) use (&$url): bool {
            $url = $notification->toMail($notifiable)->actionUrl;

            return true;
        });

        $this->assertIsString($url);
        $this->assertTrue(URL::isValidUrl($url));

        return $url;
    }
}
