<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Auth\TwoFactorQrCodeController;
use App\Http\Controllers\Auth\TwoFactorSecretKeyController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Http\Controllers\TwoFactorQrCodeController as FortifyTwoFactorQrCodeController;
use Laravel\Fortify\Http\Controllers\TwoFactorSecretKeyController as FortifyTwoFactorSecretKeyController;
use Tests\TestCase;

/**
 * Security review L-1 (R-4): the authenticator app's secret, as a key or a QR
 * code, is shown while the app is being set up and never once it is
 * confirmed.
 */
class AuthenticatorSecretTest extends TestCase
{
    use RefreshDatabase;

    /**
     * R-4, as the reviewer wrote it.
     */
    public function test_a_confirmed_authenticator_secret_cannot_be_read_back(): void
    {
        $user = User::factory()->editor()->create();
        $this->assertTrue($user->hasAuthenticatorApp());

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $this->getJson(route('two-factor.secret-key'))->assertJsonMissingPath('secretKey');
        $this->getJson(route('two-factor.qr-code'))->assertJsonMissingPath('url');
    }

    public function test_after_confirmation_both_are_refused_in_plain_words(): void
    {
        $user = User::factory()->editor()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        foreach (['two-factor.secret-key', 'two-factor.qr-code'] as $route) {
            $this->getJson(route($route))
                ->assertForbidden()
                ->assertExactJson(['message' => TwoFactorSecretKeyController::SET_UP_ONLY]);
        }
    }

    public function test_during_set_up_both_are_shown(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson(route('two-factor.enable'))->assertOk();

        $this->getJson(route('two-factor.secret-key'))->assertOk()->assertJsonStructure(['secretKey']);
        $this->getJson(route('two-factor.qr-code'))->assertOk()->assertJsonStructure(['svg', 'url']);
    }

    public function test_the_replacements_are_bound(): void
    {
        $this->assertInstanceOf(TwoFactorSecretKeyController::class, app(FortifyTwoFactorSecretKeyController::class));
        $this->assertInstanceOf(TwoFactorQrCodeController::class, app(FortifyTwoFactorQrCodeController::class));
    }
}
