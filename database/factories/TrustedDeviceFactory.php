<?php

namespace Database\Factories;

use App\Models\TrustedDevice;
use App\Models\User;
use App\Security\TrustedDevices;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Trusted devices for tests. The token a row stands for is random and
 * thrown away: to have a token that works, use TrustedDevices::trust(), or
 * withToken() here.
 *
 * @extends Factory<TrustedDevice>
 */
class TrustedDeviceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'token_hash' => TrustedDevices::hash(TrustedDevices::newToken()),
            'label' => 'Chrome on Windows',
            'ip_address' => '127.0.0.1',
            'last_used_at' => null,
            'expires_at' => now()->addDays(TrustedDevices::DAYS),
        ];
    }

    /**
     * The row for a token the test holds.
     */
    public function withToken(string $token): static
    {
        return $this->state(fn () => ['token_hash' => TrustedDevices::hash($token)]);
    }

    public function expired(): static
    {
        return $this->state(fn () => [
            'created_at' => now()->subDays(TrustedDevices::DAYS + 1),
            'expires_at' => now()->subDay(),
        ]);
    }
}
