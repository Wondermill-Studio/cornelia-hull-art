<?php

namespace Tests\Feature\Security;

use App\Actions\Fortify\DisableTwoFactorAuthentication;
use App\Actions\Fortify\GenerateNewRecoveryCodes;
use App\Actions\Passkeys\DeletePasskey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Security review A5: a change to her second steps is decided from her row
 * read under the lock, and made to that row, never to the copy the request
 * loaded when it started. Each test loads her, changes the row as another
 * tab would in between, then runs the action with the copy it loaded.
 */
class StaleFactorChangesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The request loaded her while the app's set-up was unconfirmed (Fortify
     * clears such a set-up by calling this action); meanwhile, in another
     * tab, she confirmed the app, her only second step. Clearing it now
     * would leave her with none.
     */
    public function test_an_app_confirmed_meanwhile_is_not_cleared_as_an_unfinished_set_up(): void
    {
        $user = User::factory()->editor()->create(['two_factor_confirmed_at' => null]);
        $stale = User::query()->findOrFail($user->id);
        $this->assertFalse($stale->hasAuthenticatorApp());

        $user->forceFill(['two_factor_confirmed_at' => now()])->save();

        try {
            app(DisableTwoFactorAuthentication::class)($stale);
            $this->fail('The last second step was removed.');
        } catch (ValidationException $refused) {
            $this->assertSame([DisableTwoFactorAuthentication::ONLY_FACTOR], $refused->errors()['two_factor']);
        }

        $fresh = $user->fresh();
        $this->assertTrue($fresh?->hasAuthenticatorApp());
        $this->assertNotNull($fresh?->two_factor_recovery_codes);
    }

    public function test_an_unfinished_set_up_is_still_cleared(): void
    {
        $user = User::factory()->editor()->create(['two_factor_confirmed_at' => null]);

        app(DisableTwoFactorAuthentication::class)(User::query()->findOrFail($user->id));

        $this->assertNull($user->fresh()?->two_factor_secret);
    }

    /**
     * The request loaded her with the app and a passkey; meanwhile her
     * passkey was removed. Turning off the app now would remove her last
     * second step.
     */
    public function test_the_app_is_not_turned_off_when_the_passkey_went_meanwhile(): void
    {
        $user = User::factory()->editor()->create();
        $passkey = $user->passkeys()->forceCreate(['name' => 'Key', 'credential_id' => 'c1', 'credential' => ['x' => 'y']]);
        $stale = User::query()->findOrFail($user->id);

        $passkey->delete();

        $this->expectException(ValidationException::class);

        try {
            app(DisableTwoFactorAuthentication::class)($stale);
        } finally {
            $this->assertTrue($user->fresh()?->hasAuthenticatorApp());
        }
    }

    /**
     * The request loaded her with the app; meanwhile the app was turned
     * off. New recovery codes are refused, not written for an app she no
     * longer has.
     */
    public function test_recovery_codes_are_not_made_for_an_app_turned_off_meanwhile(): void
    {
        $user = User::factory()->editor()->create();
        $user->passkeys()->forceCreate(['name' => 'Key', 'credential_id' => 'c1', 'credential' => ['x' => 'y']]);
        $stale = User::query()->findOrFail($user->id);

        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();

        try {
            app(GenerateNewRecoveryCodes::class)($stale);
            $this->fail('Recovery codes were made for an app that is gone.');
        } catch (ValidationException) {
            // Refused.
        }

        $this->assertNull($user->fresh()?->two_factor_recovery_codes);
    }

    /**
     * The request loaded her with the app and one passkey; meanwhile the app
     * was turned off. Removing the passkey now would remove her last step.
     */
    public function test_a_passkey_is_not_removed_when_the_app_went_meanwhile(): void
    {
        $user = User::factory()->editor()->create();
        $passkey = $user->passkeys()->forceCreate(['name' => 'Key', 'credential_id' => 'c1', 'credential' => ['x' => 'y']]);
        $stale = User::query()->findOrFail($user->id);
        $this->assertTrue($stale->hasAuthenticatorApp());

        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();

        try {
            app(DeletePasskey::class)($stale, $passkey);
            $this->fail('The last second step was removed.');
        } catch (ValidationException $refused) {
            $this->assertSame([DeletePasskey::LAST_FACTOR], $refused->errors()['passkey']);
        }

        $this->assertSame(1, $user->passkeys()->count());
    }
}
