<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\StudioRoles;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;

/**
 * People for tests. Like every studio account (D-065), a person has a second
 * factor by default: a confirmed authenticator app with a real secret of its
 * own, so a test can compute its codes (Tests\Support\TwoFactorCodes). Use
 * withoutTwoFactor() for someone who has not set one up yet.
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            ...$this->authenticatorApp(),
        ];
    }

    /**
     * A confirmed authenticator app: a fresh secret and eight recovery codes,
     * stored encrypted as Fortify stores them.
     *
     * @return array<string, mixed>
     */
    private function authenticatorApp(): array
    {
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();

        return [
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(
                (string) json_encode(Collection::times(8, fn () => RecoveryCode::generate())->all()),
            ),
            'two_factor_confirmed_at' => now(),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the model has two-factor authentication configured (the
     * default; kept so tests can say so).
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => $this->authenticatorApp());
    }

    /**
     * Someone with no second factor yet: newly invited, or after an owner
     * reset their two-factor sign-in.
     */
    public function withoutTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ]);
    }

    /**
     * Indicate that the account has been disabled.
     */
    public function disabled(): static
    {
        return $this->state(fn (array $attributes) => [
            'disabled_at' => now(),
        ]);
    }

    /**
     * Give the person a studio role (creating the roles if they are missing).
     */
    public function withRole(UserRole $role): static
    {
        return $this->afterCreating(function (User $user) use ($role) {
            StudioRoles::ensure();
            $user->syncRoles([$role->value]);
        });
    }

    public function owner(): static
    {
        return $this->withRole(UserRole::Owner);
    }

    public function administrator(): static
    {
        return $this->withRole(UserRole::Administrator);
    }

    public function editor(): static
    {
        return $this->withRole(UserRole::Editor);
    }
}
