<?php

namespace Tests\Feature\Security;

use App\Actions\Fortify\DisableTwoFactorAuthentication;
use App\Actions\Passkeys\DeletePasskey;
use App\Enums\ActivityAction;
use App\Models\ActivityLogEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Passkey;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FakesPasskeyVerification;
use Tests\Support\OpensSetUpLinks;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * Two-factor is required for every studio account (D-065). The gate on every
 * studio route is walked by StudioRouteAccessTest ("without a second
 * factor"); this covers the set-up screen, what counts as a second factor,
 * the rule that the last one cannot be removed, recovery codes, and passkey
 * sign-in.
 */
class TwoFactorRequiredTest extends TestCase
{
    use FakesPasskeyVerification, OpensSetUpLinks, RefreshDatabase, TwoFactorCodes;

    // The gate.

    public function test_a_person_without_a_second_factor_is_held_on_the_set_up_screen(): void
    {
        $user = User::factory()->administrator()->withoutTwoFactor()->create();
        $this->openSetUpLinkFor($user);

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($user);

        $this->get(route('studio.home'))->assertRedirect(route('studio.secure-account'));
        $this->get(route('studio.site-settings'))->assertRedirect(route('studio.secure-account'));
        $this->get(route('trusted-devices.index'))->assertRedirect(route('studio.secure-account'));
        $this->getJson(route('studio.session'))->assertForbidden();

        // Just signed in: the set-up screen asks for no second password.
        $this->get(route('studio.secure-account'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/secure-account')
                ->where('canUseAuthenticatorApp', true)
                ->where('canUsePasskey', true));
    }

    public function test_outside_the_studio_she_can_reach_only_what_setting_up_needs(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $this->postJson(route('two-factor.enable'))->assertOk();
        $this->getJson(route('two-factor.qr-code'))->assertOk()->assertJsonStructure(['svg', 'url']);
        $this->getJson(route('two-factor.secret-key'))->assertOk()->assertJsonStructure(['secretKey']);
        $this->getJson(route('passkey.registration-options'))->assertOk()->assertJsonStructure(['options']);
        $this->get(route('password.confirm'))->assertOk();
        $this->post(route('logout'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_setting_up_the_app_opens_the_studio_and_shows_the_recovery_codes_once(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $this->postJson(route('two-factor.enable'))->assertOk();
        $this->getJson(route('two-factor.recovery-codes'))->assertForbidden();

        $this->postJson(route('two-factor.confirm'), ['code' => '000000'])->assertUnprocessable();
        $this->assertFalse($user->fresh()?->hasSecondFactor());

        $this->postJson(route('two-factor.confirm'), ['code' => $this->codeFor($user)])->assertOk();
        $this->assertTrue($user->fresh()?->hasSecondFactor());

        // Shown once, right after...
        $codes = $this->getJson(route('two-factor.recovery-codes'))->assertOk()->json();
        $this->assertCount(8, $codes);
        $this->assertSame($this->recoveryCodesOf($user), $codes);
        // ...and not again.
        $this->getJson(route('two-factor.recovery-codes'))->assertForbidden();

        $this->get(route('studio.home'))->assertOk();
        $this->get(route('studio.secure-account'))->assertRedirect(route('studio.home'));
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::TwoFactorEnabled)->count());
    }

    public function test_a_passkey_alone_satisfies_the_requirement(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->addPasskey($user);

        $this->actingAs($user)->get(route('studio.home'))->assertOk();
    }

    public function test_an_app_whose_set_up_was_never_confirmed_does_not_count(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $user->forceFill(['two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP')])->save();

        $this->actingAs($user)->get(route('studio.home'))->assertRedirect(route('studio.secure-account'));

        // Nor does it ask for a code at sign-in: she has nothing to answer
        // with. It counts as no factor: the set-up link is needed.
        $this->post(route('logout'));
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->openSetUpLinkFor($user);
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('studio.home'));
    }

    public function test_a_confirmed_app_is_never_silently_replaced(): void
    {
        $user = User::factory()->editor()->create();
        $secret = $user->two_factor_secret;

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->postJson(route('two-factor.enable'), ['force' => true])
            ->assertOk();

        $this->assertSame($secret, $user->fresh()?->two_factor_secret);
    }

    // The last second factor cannot be removed.

    public function test_the_app_cannot_be_turned_off_when_it_is_the_only_factor(): void
    {
        $user = User::factory()->editor()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('two-factor.edit'))
            ->delete(route('two-factor.disable'))
            ->assertRedirect(route('two-factor.edit'))
            ->assertSessionHasErrors(['two_factor' => DisableTwoFactorAuthentication::ONLY_FACTOR]);

        $this->assertTrue($user->fresh()?->hasAuthenticatorApp());
    }

    public function test_the_app_can_be_turned_off_once_there_is_a_passkey(): void
    {
        $user = User::factory()->editor()->create();
        $this->addPasskey($user);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson(route('two-factor.disable'))
            ->assertOk();

        $fresh = $user->fresh();
        $this->assertFalse($fresh?->hasAuthenticatorApp());
        $this->assertNull($fresh?->two_factor_recovery_codes);
        $this->assertTrue($fresh?->hasSecondFactor());
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::TwoFactorDisabled)->count());
    }

    public function test_the_last_passkey_cannot_be_removed_without_an_app(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $passkey = $this->addPasskey($user);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('passkey.edit'))
            ->delete(route('passkey.destroy', $passkey))
            ->assertRedirect(route('passkey.edit'))
            ->assertSessionHasErrors(['passkey' => DeletePasskey::LAST_FACTOR]);

        $this->assertModelExists($passkey);
    }

    public function test_a_passkey_can_be_removed_when_another_factor_remains(): void
    {
        $withApp = User::factory()->editor()->create();
        $first = $this->addPasskey($withApp);

        $this->actingAs($withApp)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson(route('passkey.destroy', $first))
            ->assertOk();
        $this->assertModelMissing($first);

        $twoKeys = User::factory()->editor()->withoutTwoFactor()->create();
        $a = $this->addPasskey($twoKeys);
        $b = $this->addPasskey($twoKeys);

        $this->actingAs($twoKeys)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson(route('passkey.destroy', $a))
            ->assertOk();
        $this->assertModelMissing($a);
        $this->assertModelExists($b);
        $this->assertSame(2, ActivityLogEntry::query()->where('action', ActivityAction::PasskeyRemoved)->count());
    }

    public function test_someone_elses_passkey_cannot_be_removed(): void
    {
        $user = User::factory()->owner()->create();
        $theirs = $this->addPasskey(User::factory()->editor()->create());

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson(route('passkey.destroy', $theirs))
            ->assertForbidden();

        $this->assertModelExists($theirs);
    }

    // Recovery codes.

    public function test_new_recovery_codes_replace_the_old_ones_and_are_shown_once(): void
    {
        $user = User::factory()->editor()->create();
        $old = $this->recoveryCodesOf($user);

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->getJson(route('two-factor.recovery-codes'))->assertForbidden();

        $this->postJson(route('two-factor.regenerate-recovery-codes'))->assertOk();

        $new = $this->getJson(route('two-factor.recovery-codes'))->assertOk()->json();
        $this->assertCount(8, $new);
        $this->assertSame([], array_intersect($old, $new));
        $this->getJson(route('two-factor.recovery-codes'))->assertForbidden();
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::RecoveryCodesRegenerated)->count());

        // An old one no longer signs in.
        $this->post(route('logout'));
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $this->post(route('two-factor.login.store'), ['recovery_code' => $old[0]])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
    }

    public function test_recovery_codes_cannot_be_made_without_an_app(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->addPasskey($user);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->postJson(route('two-factor.regenerate-recovery-codes'))
            ->assertUnprocessable();

        $this->assertNull($user->fresh()?->two_factor_recovery_codes);
    }

    public function test_nothing_secret_is_written_to_the_activity_log(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson(route('two-factor.enable'))->assertOk();
        $secret = (string) Fortify::currentEncrypter()->decrypt((string) $user->fresh()?->two_factor_secret);
        $this->postJson(route('two-factor.confirm'), ['code' => $this->codeFor($user)])->assertOk();
        $this->postJson(route('two-factor.regenerate-recovery-codes'))->assertOk();
        $codes = $this->recoveryCodesOf($user);

        $log = ActivityLogEntry::query()->get()->toJson();
        $this->assertNotSame('[]', $log);
        foreach ([$secret, ...$codes] as $secretValue) {
            $this->assertStringNotContainsString($secretValue, $log);
        }
    }

    // Passkey sign-in.

    public function test_a_passkey_signs_in_with_no_password_no_code_and_counts_as_fresh(): void
    {
        $user = User::factory()->administrator()->create();
        $this->passkeyVerifiesAs($user);

        $this->postJson(route('passkey.login'), $this->passkeyAssertion())
            ->assertOk()
            ->assertJson(['redirect' => route('studio.home')]);

        $this->assertAuthenticatedAs($user);
        $this->get(route('studio.home'))->assertOk();
        // A sensitive screen opens without asking for the password again.
        $this->get(route('trusted-devices.index'))->assertOk();
    }

    public function test_passkey_sign_in_forgets_a_waiting_password_sign_in(): void
    {
        $alice = User::factory()->editor()->create();
        $bob = User::factory()->editor()->create();

        $this->post(route('login.store'), ['email' => $alice->email, 'password' => 'password'])
            ->assertSessionHas('login.id', $alice->id);

        $this->passkeyVerifiesAs($bob);
        $this->postJson(route('passkey.login'), $this->passkeyAssertion())->assertOk();

        $this->assertAuthenticatedAs($bob);
        $this->assertNull(session('login.id'));
    }

    public function test_passkey_sign_in_is_refused_for_a_disabled_person(): void
    {
        $user = User::factory()->owner()->disabled()->create();
        $this->passkeyVerifiesAs($user);

        $this->postJson(route('passkey.login'), $this->passkeyAssertion())->assertUnprocessable();

        $this->assertGuest();
    }

    public function test_an_account_with_only_a_passkey_does_not_sign_in_with_the_password_alone(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->addPasskey($user);

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email')
            ->assertSessionMissing('login.id');

        $this->assertGuest();
    }

    public function test_password_sign_in_counts_as_fresh_but_a_remember_me_cookie_does_not(): void
    {
        $user = User::factory()->editor()->create();

        $this->signInWithCode($user);
        $this->get(route('trusted-devices.index'))->assertOk();

        // Signed in only by the "remember me" cookie: asked again.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $guard = $this->app['auth']->guard('web');
        $fresh = $user->fresh() ?? $user;
        $this->withCookie($guard->getRecallerName(), $fresh->id.'|'.$fresh->getRememberToken().'|'.$fresh->getAuthPassword())
            ->get(route('trusted-devices.index'))
            ->assertRedirect(route('password.confirm'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_code_sign_in_needs_the_code_of_this_persons_app(): void
    {
        $alice = User::factory()->editor()->create();
        $bob = User::factory()->editor()->create();

        $this->post(route('login.store'), ['email' => $alice->email, 'password' => 'password']);
        $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($bob)])->assertSessionHasErrors('code');
        $this->assertGuest();

        // And a code works once only.
        $code = $this->codeFor($alice);
        $this->post(route('two-factor.login.store'), ['code' => $code])->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($alice);
        $this->post(route('logout'));
        $this->post(route('login.store'), ['email' => $alice->email, 'password' => 'password']);
        $this->post(route('two-factor.login.store'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_the_codes_follow_rfc_6238(): void
    {
        // The browser tests compute codes with their own small function
        // (tests/Browser/totp.ts); both must agree with the RFC's test vector.
        $engine = new Google2FA;
        $secret = $engine->generateSecretKey(32);
        $this->assertSame(6, strlen($engine->oathTotp($secret, 1)));
        $this->assertSame('287082', $engine->oathTotp('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(59, 30)));
    }

    private function addPasskey(User $user): Passkey
    {
        /** @var Passkey */
        return $user->passkeys()->forceCreate([
            'name' => 'Test key '.str()->random(4),
            'credential_id' => str()->random(32),
            'credential' => ['publicKeyCredentialId' => 'x'],
        ]);
    }
}
