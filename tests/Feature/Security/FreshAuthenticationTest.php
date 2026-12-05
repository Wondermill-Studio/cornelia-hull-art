<?php

namespace Tests\Feature\Security;

use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Fresh authentication (D-088): the password (or a passkey) within the last
 * fifteen minutes before anything that changes how she signs in.
 */
class FreshAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every route that changes or reveals a way to sign in. Changing the
     * password itself asks for the current password on the form, which is
     * stronger, and is checked separately below.
     */
    private const SENSITIVE = [
        'studio.secure-account', 'account-email.show', 'account-email.store', 'account-email.destroy',
        'trusted-devices.index', 'trusted-devices.destroy', 'trusted-devices.destroy-all',
        'two-factor.edit', 'two-factor.enable', 'two-factor.confirm', 'two-factor.disable',
        'two-factor.qr-code', 'two-factor.secret-key', 'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes',
        'passkey.edit', 'passkey.registration-options', 'passkey.store', 'passkey.destroy',
        'user-password.edit',
    ];

    public function test_every_sensitive_route_requires_fresh_authentication(): void
    {
        foreach (self::SENSITIVE as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "{$name} is missing.");

            $middleware = $route->gatherMiddleware();
            $this->assertTrue(
                in_array('password.confirm', $middleware, true)
                    || in_array(RequirePassword::class, $middleware, true)
                    || collect($middleware)->contains(fn ($m) => is_string($m) && str_starts_with($m, RequirePassword::class)),
                "{$name} does not require fresh authentication.",
            );
        }
    }

    public function test_without_fresh_authentication_nothing_changes_and_she_is_asked_for_the_password(): void
    {
        $user = User::factory()->editor()->create();
        $device = TrustedDevice::factory()->for($user)->create();
        $secret = $user->two_factor_secret;
        $this->actingAs($user);

        $this->get(route('trusted-devices.index'))->assertRedirect(route('password.confirm'));
        $this->delete(route('trusted-devices.destroy', $device))->assertRedirect(route('password.confirm'));
        $this->delete(route('trusted-devices.destroy-all'))->assertRedirect(route('password.confirm'));
        $this->post(route('account-email.store'), ['email' => 'new@example.com'])->assertRedirect(route('password.confirm'));
        $this->deleteJson(route('two-factor.disable'))->assertStatus(423);
        $this->postJson(route('two-factor.regenerate-recovery-codes'))->assertStatus(423);
        $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
        $this->getJson(route('passkey.registration-options'))->assertStatus(423);

        $this->assertModelExists($device);
        $this->assertNull($user->fresh()?->pending_email);
        $this->assertSame($secret, $user->fresh()?->two_factor_secret);
    }

    public function test_confirmation_lasts_fifteen_minutes(): void
    {
        $user = User::factory()->editor()->create();

        $this->actingAs($user)
            ->post(route('password.confirm.store'), ['password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->travel(14)->minutes();
        $this->get(route('trusted-devices.index'))->assertOk();

        $this->travel(2)->minutes();
        $this->get(route('trusted-devices.index'))->assertRedirect(route('password.confirm'));
    }

    public function test_changing_the_password_needs_the_current_one(): void
    {
        $user = User::factory()->editor()->create();

        $this->actingAs($user)
            ->put(route('user-password.update'), [
                'current_password' => 'wrong',
                'password' => 'a-new-password-1',
                'password_confirmation' => 'a-new-password-1',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(password_verify('password', (string) $user->fresh()?->password));
    }

    public function test_guessing_the_password_at_the_confirmation_is_throttled(): void
    {
        // The message counts the seconds left; a second ticking over during
        // the test would make it say 59.
        $this->freezeTime();
        $user = User::factory()->editor()->create();
        $this->actingAs($user);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('password.confirm.store'), ['password' => 'wrong'])->assertSessionHasErrors('password');
        }

        // The sixth try is refused even with the right password.
        $this->post(route('password.confirm.store'), ['password' => 'password'])
            ->assertSessionHasErrors(['password' => 'Too many tries. Please wait 60 seconds, then try again.']);
        $this->get(route('trusted-devices.index'))->assertRedirect(route('password.confirm'));

        $this->travel(61)->seconds();
        $this->post(route('password.confirm.store'), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->get(route('trusted-devices.index'))->assertOk();
    }
}
