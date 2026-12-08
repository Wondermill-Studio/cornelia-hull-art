<?php

namespace Tests\Feature\Security;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * Security review M-1 (R-2): a sign-in waiting for its code is refused, back
 * to the password and told nothing, once the password or the account's
 * access has changed, or after ten minutes (App\Security\PendingSignIn).
 */
class PendingSignInTest extends TestCase
{
    use RefreshDatabase, TwoFactorCodes;

    /**
     * R-2, as the reviewer wrote it.
     */
    public function test_a_sign_in_waiting_for_its_code_does_not_survive_a_password_reset(): void
    {
        $user = User::factory()->editor()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));

        app(ResetUserPassword::class)->reset($user->fresh() ?? $user, [
            'password' => 'a-brand-new-password-1',
            'password_confirmation' => 'a-brand-new-password-1',
        ]);

        $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)]);

        $this->assertGuest();
    }

    public function test_the_refusal_goes_back_to_the_password_and_says_nothing(): void
    {
        $user = User::factory()->editor()->create();
        $this->waitForCode($user);

        $user->forceFill(['password' => 'changed-in-my-account-1'])->save();

        $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])
            ->assertRedirect(route('login'))
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('login.id')
            ->assertSessionMissing('login.fingerprint');
        $this->assertGuest();
    }

    public function test_a_waiting_browser_finishes_when_nothing_has_changed(): void
    {
        // The control for the tests that restore a waiting session.
        $user = User::factory()->editor()->create();
        $this->waitForCode($user);
        $waiting = session()->all();

        $this->flushSession();
        $this->withSession($waiting)
            ->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])
            ->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_any_revocation_ends_the_wait_even_without_a_new_password(): void
    {
        foreach (['new recovery codes', 'a passkey removed'] as $rule) {
            $user = User::factory()->editor()->create();
            $passkey = $user->passkeys()->forceCreate(['name' => 'Key', 'credential_id' => 'c-'.$user->id, 'credential' => ['x' => 'y']]);
            $this->waitForCode($user);
            $waiting = session()->all();

            // She, signed in elsewhere, makes the change.
            $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
            if ($rule === 'new recovery codes') {
                $this->postJson(route('two-factor.regenerate-recovery-codes'))->assertOk();
            } else {
                $this->deleteJson(route('passkey.destroy', $passkey))->assertOk();
            }

            // Back in the waiting browser.
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            $this->withSession($waiting)
                ->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])
                ->assertRedirect(route('login'));
            $this->assertFalse($this->isAuthenticated(), "{$rule}: the waiting sign-in went through.");
        }
    }

    public function test_the_wait_lasts_ten_minutes(): void
    {
        $user = User::factory()->editor()->create();

        $this->waitForCode($user);
        $this->travel(9)->minutes();
        $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])
            ->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($user);

        $this->post(route('logout'));
        $this->travelBack();
        $this->waitForCode($user);
        $this->travel(11)->minutes();
        $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user, 1)])
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_forged_or_missing_fingerprint_is_refused(): void
    {
        $user = User::factory()->editor()->create();

        foreach ([
            'no fingerprint' => ['login.id' => $user->id, 'login.started_at' => now()->getTimestamp()],
            'forged fingerprint' => ['login.id' => $user->id, 'login.started_at' => now()->getTimestamp(), 'login.fingerprint' => hash('sha256', 'x')],
            'no start time' => ['login.id' => $user->id, 'login.fingerprint' => 'x'],
        ] as $label => $session) {
            $this->flushSession();
            $this->withSession($session)
                ->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])
                ->assertRedirect(route('login'));
            $this->assertFalse($this->isAuthenticated(), $label);
        }
    }

    /**
     * Laravel's sign-out replaces a non-empty remember token
     * (SessionGuard::logout), and the token is in the fingerprint. So
     * signing out on another device sends a browser waiting for its code
     * back to the password: an accepted false refusal, which opens nothing.
     */
    public function test_signing_out_elsewhere_sends_the_waiting_browser_back_to_the_password(): void
    {
        $user = User::factory()->editor()->create();
        $this->waitForCode($user);
        $waiting = session()->all();

        $this->actingAs($user)->post(route('logout'));

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->withSession($waiting)
            ->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    private function waitForCode(User $user): void
    {
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'))
            ->assertSessionHas('login.fingerprint')
            ->assertSessionHas('login.started_at');
    }
}
