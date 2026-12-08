<?php

namespace Tests\Feature\Security;

use App\Actions\Fortify\ConfirmTwoFactorAuthentication;
use App\Actions\Passkeys\StorePasskey;
use App\Enums\RevocationReason;
use App\Models\ActivityLogEntry;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Security\FactorEnrolment;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\StorePasskey as PackageStorePasskey;
use Tests\Support\CarriesStoredSession;
use Tests\Support\FakesPasskeyRegistration;
use Tests\Support\OpensSetUpLinks;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * Security review H-1 (R-1): a session opened with the password alone, while
 * the account had no second factor, must not become a full studio session
 * when the first factor is added (App\Security\FactorEnrolment).
 */
class FirstFactorTest extends TestCase
{
    use CarriesStoredSession, FakesPasskeyRegistration, OpensSetUpLinks, RefreshDatabase, TwoFactorCodes;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
    }

    /**
     * R-1, as the reviewer wrote it, except for how the attacker keeps the
     * password-only session: it relied on that sign-in issuing a "remember
     * me" cookie, which the studio no longer issues at all (M-4,
     * RememberMeTest). Here the attacker holds the session (its row in the
     * sessions table, as the database driver keeps it) and, for good
     * measure, a remember-me cookie made from the token as it was.
     */
    public function test_a_password_only_session_is_not_promoted_when_the_first_factor_is_added(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $recaller = Auth::guard('web')->getRecallerName();
        $oldCookie = $user->id.'|'.$user->getRememberToken().'|'.$user->getAuthPassword();

        // The attacker, who knows the password, signs in: held on the set-up
        // screen, with a session of their own. Since M-5 the password alone
        // no longer does this; the attacker here has the set-up link too,
        // the worst case, so the enrolment rule is still what is tested.
        $this->openSetUpLinkFor($user);
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('studio.home'));
        $this->get(route('studio.home'))->assertRedirect(route('studio.secure-account'));
        $attackerSession = 'attackers-session';
        $this->insertSession($user, $attackerSession);

        // Later, on her own computer, she sets up the authenticator app.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($user->fresh() ?? $user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson(route('two-factor.enable'))->assertOk();
        $this->withStoredSession()->postJson(route('two-factor.confirm'), ['code' => $this->codeFor($user)])->assertOk();

        // The attacker's session is gone, and an old remember-me cookie too.
        $this->assertDatabaseMissing('sessions', ['id' => $attackerSession]);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $response = $this->withCookie($recaller, $oldCookie)->get(route('studio.home'));
        $this->assertNotSame(200, $response->getStatusCode(), 'The password-only session now opens the studio.');
        $this->assertGuest();
    }

    public function test_the_session_that_adds_the_first_factor_stays_signed_in_and_the_others_end(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        TrustedDevice::factory()->for($user)->create();
        $this->insertSession($user, 'somewhere-else');

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('studio.secure-account'))->assertOk();

        $this->postJson(route('two-factor.enable'))->assertOk();
        $this->withStoredSession()->postJson(route('two-factor.confirm'), ['code' => $this->codeFor($user)])->assertOk();

        $this->assertAuthenticatedAs($user);
        // The browser now sends the renewed session's cookie.
        $this->withStoredSession()->get(route('studio.home'))->assertOk();
        // The codes are still shown once, in the renewed session.
        $this->getJson(route('two-factor.recovery-codes'))->assertOk();
        $this->assertDatabaseMissing('sessions', ['id' => 'somewhere-else']);
        $this->assertSame(0, $user->trustedDevices()->count());
        $this->assertStringContainsString(
            RevocationReason::FirstFactorAdded->label(),
            (string) ActivityLogEntry::query()->latest('id')->where('summary', 'like', '%trusted device%')->value('summary'),
        );
    }

    public function test_a_second_factor_added_later_revokes_nothing(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $user->passkeys()->forceCreate(['name' => 'Key', 'credential_id' => 'c1', 'credential' => ['x' => 'y']]);
        TrustedDevice::factory()->for($user)->create();
        $this->insertSession($user, 'somewhere-else');
        $token = $user->remember_token;

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson(route('two-factor.enable'))->assertOk();
        $this->withStoredSession()->postJson(route('two-factor.confirm'), ['code' => $this->codeFor($user)])->assertOk();

        $this->assertDatabaseHas('sessions', ['id' => 'somewhere-else']);
        $this->assertSame(1, $user->trustedDevices()->count());
        $this->assertSame($token, $user->fresh()?->remember_token);
    }

    public function test_the_passkey_route_is_bound_to_the_studios_action(): void
    {
        $this->assertInstanceOf(StorePasskey::class, app(PackageStorePasskey::class));
    }

    /**
     * Security review A3: the real route (POST /user/passkeys) and the
     * studio's StorePasskey::__invoke(), with only the WebAuthn steps faked.
     * Fails if adding a passkey does not go through FactorEnrolment.
     */
    public function test_a_first_passkey_through_the_route_revokes_like_a_first_app(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        TrustedDevice::factory()->for($user)->create();
        $this->insertSession($user, 'somewhere-else');
        $token = $user->remember_token;
        $this->passkeyRegistrationSucceeds('first-key');

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $session = $this->app['session']->driver();
        $this->withStoredSession();
        $before = $session->getId();

        $this->postJson(route('passkey.store'), $this->passkeyRegistration('My laptop'))->assertSuccessful();

        $this->assertSame(['My laptop'], $user->passkeys()->pluck('name')->all());
        $this->assertDatabaseMissing('sessions', ['id' => 'somewhere-else']);
        $this->assertDatabaseMissing('sessions', ['id' => $before]);
        $this->assertNotSame($before, $session->getId(), 'The first passkey did not renew the session id.');
        $this->assertDatabaseHas('sessions', ['id' => $session->getId(), 'user_id' => $user->id]);
        $this->assertNotSame($token, $user->fresh()?->remember_token);
        $this->assertSame(0, $user->trustedDevices()->count());

        // The second passkey, through the same route: nothing more.
        $this->insertSession($user, 'later');
        $device = TrustedDevice::factory()->for($user)->create();
        $token = $user->fresh()?->remember_token;
        $this->passkeyRegistrationSucceeds('second-key');
        $this->withStoredSession();
        $after = $session->getId();

        $this->postJson(route('passkey.store'), $this->passkeyRegistration('Phone'))->assertSuccessful();

        $this->assertSame(2, $user->passkeys()->count());
        $this->assertDatabaseHas('sessions', ['id' => 'later']);
        $this->assertSame($after, $session->getId());
        $this->assertSame($token, $user->fresh()?->remember_token);
        $this->assertTrue($device->exists && TrustedDevice::query()->whereKey($device->id)->exists());
    }

    /**
     * Security review A4: the app's code is checked against the secret
     * stored now. Here the set-up was started again in another tab (a new
     * secret) after this request loaded her; the code from the first
     * secret, which her phone no longer matches, is refused.
     */
    public function test_the_apps_code_is_checked_against_the_secret_stored_now(): void
    {
        // Sessions do not matter here (see EnrolmentAfterResetTest for those).
        config(['session.driver' => 'array']);
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson(route('two-factor.enable'))->assertOk();
        $stale = User::query()->findOrFail($user->id);
        $staleCode = $this->codeFor($stale);

        // Another tab starts the set-up again: a new secret.
        $this->postJson(route('two-factor.enable'), ['force' => true])->assertOk();
        $this->assertNotSame($stale->two_factor_secret, $user->fresh()?->two_factor_secret);

        try {
            app(ConfirmTwoFactorAuthentication::class)($stale, $staleCode);
            $this->fail('A code for a secret that is no longer stored was accepted.');
        } catch (ValidationException) {
            // Refused.
        }
        $this->assertNull($user->fresh()?->two_factor_confirmed_at);

        // The code for the secret stored now is accepted.
        app(ConfirmTwoFactorAuthentication::class)($stale, $this->codeFor($user->fresh() ?? $user));
        $this->assertTrue($user->fresh()?->hasAuthenticatorApp());
    }

    public function test_a_failed_enrolment_changes_nothing(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->insertSession($user, 'somewhere-else');

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson(route('two-factor.enable'))->assertOk();
        $this->withStoredSession()->postJson(route('two-factor.confirm'), ['code' => '000000'])->assertUnprocessable();

        $this->assertDatabaseHas('sessions', ['id' => 'somewhere-else']);
        $this->assertFalse($user->fresh()?->hasSecondFactor());
    }

    public function test_the_first_factor_gives_this_session_a_new_id_and_a_later_one_does_not(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->actingAs($user);
        $session = $this->startRequestSession(['marker' => 'kept']);
        $before = $session->getId();

        app(FactorEnrolment::class)->add($user, fn () => $user->passkeys()->forceCreate(['name' => 'Key', 'credential_id' => 'c1', 'credential' => ['x' => 'y']]));

        $this->assertNotSame($before, $session->getId(), 'The first factor did not renew the session id.');
        $this->assertSame('kept', $session->get('marker'), 'The session itself carries on.');

        $after = $session->getId();
        app(FactorEnrolment::class)->add($user, fn () => $user->passkeys()->forceCreate(['name' => 'Key 2', 'credential_id' => 'c2', 'credential' => ['x' => 'y']]));
        $this->assertSame($after, $session->getId());
    }

    /**
     * A stored session of the signed-in person on the current request, as
     * StartSession would leave it.
     *
     * @param  array<string, mixed>  $data
     */
    private function startRequestSession(array $data): Session
    {
        $session = $this->app['session']->driver();
        $session->start();
        $session->put($data);
        $session->save();
        $this->app['request']->setLaravelSession($session);

        return $session;
    }

    private function insertSession(User $user, string $id): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => '', 'last_activity' => time(),
        ]);
    }
}
