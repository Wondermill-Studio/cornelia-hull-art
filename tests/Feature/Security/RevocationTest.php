<?php

namespace Tests\Feature\Security;

use App\Actions\Account\ResetTwoFactor;
use App\Actions\People\DisablePerson;
use App\Actions\People\RevokeAccess;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\ActivityLogEntry;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Security\TrustedDevices;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Support\CarriesStoredSession;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * One rule, in one place (App\Actions\People\RevokeAccess): each change that
 * removes or replaces a way to sign in ends the person's other sessions,
 * replaces their "remember me" token and forgets every device they trusted.
 * Each trigger is checked here, end to end through its route, against a
 * bystander whose sessions and devices must survive.
 */
class RevocationTest extends TestCase
{
    use CarriesStoredSession, RefreshDatabase, TwoFactorCodes;

    private const THEIR_SESSIONS = ['laptop', 'phone'];

    protected function setUp(): void
    {
        parent::setUp();

        // RevokeAccess deletes database sessions; the tests use the array
        // driver unless told otherwise.
        config(['session.driver' => 'database']);
    }

    public function test_changing_the_password_keeps_this_session_and_revokes_everything_else(): void
    {
        $this->assertRevokedBy(RevocationReason::PasswordChanged, function (User $user): void {
            $this->actingAs($user)
                ->put(route('user-password.update'), [
                    'current_password' => 'password',
                    'password' => 'a-new-password-1',
                    'password_confirmation' => 'a-new-password-1',
                ])
                ->assertSessionHasNoErrors();

            $this->assertAuthenticatedAs($user);
            $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::PasswordChanged)->count());
        });
    }

    public function test_turning_off_the_app_revokes_everything_else(): void
    {
        $this->assertRevokedBy(RevocationReason::TwoFactorTurnedOff, function (User $user): void {
            $user->passkeys()->forceCreate(['name' => 'Key', 'credential_id' => 'c1', 'credential' => ['x' => 'y']]);

            $this->actingAs($user)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->deleteJson(route('two-factor.disable'))
                ->assertOk();

            $this->assertAuthenticatedAs($user);
        });
    }

    public function test_new_recovery_codes_revoke_everything_else(): void
    {
        $this->assertRevokedBy(RevocationReason::RecoveryCodesRegenerated, function (User $user): void {
            $this->actingAs($user)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->postJson(route('two-factor.regenerate-recovery-codes'))
                ->assertOk();

            $this->assertAuthenticatedAs($user);
        });
    }

    public function test_removing_a_passkey_revokes_everything_else(): void
    {
        $this->assertRevokedBy(RevocationReason::PasskeyRemoved, function (User $user): void {
            $passkey = $user->passkeys()->forceCreate(['name' => 'Key', 'credential_id' => 'c1', 'credential' => ['x' => 'y']]);

            $this->actingAs($user)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->deleteJson(route('passkey.destroy', $passkey))
                ->assertOk();

            $this->assertAuthenticatedAs($user);
        });
    }

    public function test_disabling_revokes_everything(): void
    {
        $owner = User::factory()->owner()->create();

        $this->assertRevokedBy(RevocationReason::AccountDisabled, function (User $user) use ($owner): void {
            app(DisablePerson::class)($owner, $user);
        }, keepsCurrent: false);
    }

    public function test_a_password_reset_by_email_revokes_everything(): void
    {
        $this->assertRevokedBy(RevocationReason::PasswordReset, function (User $user): void {
            $token = Password::broker()->createToken($user);

            $this->post(route('password.update'), [
                'token' => $token,
                'email' => $user->email,
                'password' => 'a-brand-new-password',
                'password_confirmation' => 'a-brand-new-password',
            ])->assertSessionHasNoErrors();

            $this->assertGuest();
            $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::PasswordChanged)->count());
        }, keepsCurrent: false);
    }

    public function test_an_owners_reset_of_two_factor_revokes_everything(): void
    {
        Notification::fake();
        $owner = User::factory()->owner()->create();

        $this->assertRevokedBy(RevocationReason::TwoFactorReset, function (User $user) use ($owner): void {
            app(ResetTwoFactor::class)($owner, $user);
        }, keepsCurrent: false);
    }

    public function test_after_a_password_reset_the_old_trusted_cookie_and_password_are_both_useless(): void
    {
        $user = User::factory()->editor()->create();
        $token = TrustedDevices::newToken();
        TrustedDevice::factory()->for($user)->withToken($token)->create();

        $this->post(route('password.update'), [
            'token' => Password::broker()->createToken($user),
            'email' => $user->email,
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertSessionHasNoErrors();

        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        // The new password still needs the code: the reset skipped nothing.
        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'a-brand-new-password'])
            ->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
    }

    public function test_adding_a_factor_or_changing_the_name_revokes_nothing(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $user->passkeys()->forceCreate(['name' => 'Key', 'credential_id' => 'c1', 'credential' => ['x' => 'y']]);
        TrustedDevice::factory()->for($user)->create();
        $this->insertSessions($user, self::THEIR_SESSIONS);

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson(route('two-factor.enable'))->assertOk();
        $this->withStoredSession()->postJson(route('two-factor.confirm'), ['code' => $this->codeFor($user)])->assertOk();
        $this->patch(route('profile.update'), ['name' => 'New name'])->assertSessionHasNoErrors();

        $this->assertSame(1, TrustedDevice::query()->count());
        $this->assertEqualsCanonicalizing(self::THEIR_SESSIONS, DB::table('sessions')->whereIn('id', self::THEIR_SESSIONS)->pluck('id')->all());
    }

    public function test_revoke_access_keeps_only_the_session_it_is_told_to(): void
    {
        $user = User::factory()->editor()->create();
        $this->insertSessions($user, ['keep', 'end']);

        app(RevokeAccess::class)($user, RevocationReason::PasswordChanged, 'keep');

        $this->assertSame(['keep'], DB::table('sessions')->pluck('id')->all());
    }

    /**
     * Called on its own (a new password, a password reset by email), not
     * inside a change that already holds the person's row, RevokeAccess
     * takes that lock itself before it deletes her sessions: the lock every
     * change to her sign-in takes, always before her sessions'. Without it, a
     * first factor being added at the same moment (FactorEnrolment) could
     * keep a session this ended. The order of the queries is what can be
     * checked in one process.
     */
    public function test_on_its_own_revoke_access_locks_her_row_before_it_ends_her_sessions(): void
    {
        $user = User::factory()->editor()->create();
        $this->insertSessions($user, ['laptop']);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        app(RevokeAccess::class)($user, RevocationReason::PasswordReset, actor: $user);

        $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from `users`') && str_contains($sql, 'for update'));
        $delete = collect($queries)->search(fn (string $sql): bool => str_starts_with($sql, 'delete from `sessions`'));

        $this->assertIsInt($delete, 'Her sessions were not deleted.');
        $this->assertIsInt($lock, 'Her row was not locked.');
        $this->assertLessThan($delete, $lock, 'Her sessions were deleted before her row was locked.');
    }

    /**
     * Gives $user and a bystander sessions, trusted devices and a remember
     * token, runs the trigger, and checks that all of $user's are gone (but
     * the current session, if the trigger keeps it), the bystander's are not,
     * and the activity log names the rule.
     *
     * @param  Closure(User): void  $trigger
     */
    private function assertRevokedBy(RevocationReason $reason, Closure $trigger, bool $keepsCurrent = true): void
    {
        $user = User::factory()->editor()->create();
        $bystander = User::factory()->editor()->create();

        foreach ([$user, $bystander] as $person) {
            TrustedDevice::factory()->for($person)->count(2)->create();
        }
        $this->insertSessions($user, self::THEIR_SESSIONS);
        $this->insertSessions($bystander, ['bystander']);
        $rememberToken = $user->remember_token;
        $bystanderToken = $bystander->remember_token;

        $trigger($user);

        $this->assertSame(0, TrustedDevice::query()->where('user_id', $user->id)->count(), "{$reason->value}: trusted devices survived.");
        $this->assertSame(2, TrustedDevice::query()->where('user_id', $bystander->id)->count(), "{$reason->value}: a bystander's devices were revoked.");
        $this->assertSame([], DB::table('sessions')->whereIn('id', self::THEIR_SESSIONS)->pluck('id')->all(), "{$reason->value}: other sessions survived.");
        $this->assertSame(['bystander'], DB::table('sessions')->where('id', 'bystander')->pluck('id')->all());
        $this->assertNotSame($rememberToken, $user->fresh()?->remember_token, "{$reason->value}: remember me survived.");
        $this->assertSame($bystanderToken, $bystander->fresh()?->remember_token);

        $entry = ActivityLogEntry::query()->where('action', ActivityAction::DeviceRevoked)->sole();
        $this->assertSame($user->id, $entry->subject_id);
        $this->assertStringContainsString('all 2 trusted devices, because '.$reason->label(), $entry->summary);

        if ($keepsCurrent) {
            $this->assertAuthenticatedAs($user);
        }
    }

    /**
     * @param  list<string>  $ids
     */
    private function insertSessions(User $user, array $ids): void
    {
        foreach ($ids as $id) {
            DB::table('sessions')->insert([
                'id' => $id, 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
                'user_agent' => 'test', 'payload' => '', 'last_activity' => time(),
            ]);
        }
    }
}
