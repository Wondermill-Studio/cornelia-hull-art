<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\Invitation;
use App\Models\User;
use App\Security\LinkToken;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Invitations for tests. The token a row stands for is random and thrown
 * away: to have a link that works, invite through App\Actions\People\InvitePerson,
 * or use withToken() here.
 *
 * @extends Factory<Invitation>
 */
class InvitationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => 'invited-'.Str::lower(Str::random(10)).'@example.com',
            'role' => UserRole::Editor,
            'token_hash' => LinkToken::hash(LinkToken::generate()),
            'invited_by' => User::factory()->owner(),
            'sent_at' => now(),
            'expires_at' => now()->addHours(Invitation::HOURS),
        ];
    }

    public function withToken(string $token): static
    {
        return $this->state(fn () => ['token_hash' => LinkToken::hash($token)]);
    }

    public function role(UserRole $role): static
    {
        return $this->state(fn () => ['role' => $role]);
    }

    public function expired(): static
    {
        return $this->state(fn () => [
            'sent_at' => now()->subHours(Invitation::HOURS + 1),
            'expires_at' => now()->subHour(),
        ]);
    }
}
