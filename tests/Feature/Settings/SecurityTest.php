<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_password_two_factor_and_passkey_pages_are_displayed()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);
        Features::passkeys([
            'confirmPassword' => true,
        ]);

        $user = User::factory()->editor()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('user-password.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/account/password')
                ->has('passwordRules'),
            );

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('two-factor.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/account/two-factor')
                ->where('canManageTwoFactor', true)
                // Everyone in the studio has a second factor (D-065).
                ->where('twoFactorEnabled', true)
                ->where('hasPasskey', false)
                ->where('requiresConfirmation', true),
            );

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('passkey.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/account/passkeys')
                ->where('canManagePasskeys', true)
                ->where('passkeys', []),
            );
    }

    public function test_each_sign_in_page_requires_password_confirmation()
    {
        $user = User::factory()->editor()->create();

        foreach (['user-password.edit', 'two-factor.edit', 'passkey.edit'] as $route) {
            $this->actingAs($user)
                ->get(route($route))
                ->assertRedirect(route('password.confirm'));
        }
    }

    public function test_the_sign_in_pages_render_when_two_factor_and_passkeys_are_switched_off()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        config(['fortify.features' => []]);

        $user = User::factory()->editor()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('two-factor.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/account/two-factor')
                ->where('canManageTwoFactor', false)
                ->missing('twoFactorEnabled')
                ->missing('requiresConfirmation'),
            );

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('passkey.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/account/passkeys')
                ->where('canManagePasskeys', false)
                ->where('passkeys', []),
            );
    }

    public function test_password_can_be_updated()
    {
        $user = User::factory()->editor()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('user-password.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('user-password.edit'));

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_correct_password_must_be_provided_to_update_password()
    {
        $user = User::factory()->editor()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('user-password.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'wrong-password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasErrors('current_password')
            ->assertRedirect(route('user-password.edit'));
    }
}
