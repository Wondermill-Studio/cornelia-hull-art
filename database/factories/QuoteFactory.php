<?php

namespace Database\Factories;

use App\Models\PieceRequest;
use App\Models\Quote;
use App\Security\LinkToken;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A quote that was sent and can be paid for two weeks. Its invitation has a
 * token nobody knows; a test that needs to open it writes the quote with
 * Quote::withToken(). Other states are reached through the quote's own
 * methods, after it is created.
 *
 * @extends Factory<Quote>
 */
class QuoteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'request_id' => PieceRequest::factory(),
            'title' => 'A heron on a river stone',
            'description' => fake()->sentence(),
            'options' => null,
            'price_cents' => 18000,
            'conditions' => null,
            'valid_until' => now()->addDays(14)->startOfSecond(),
            'token_hash' => LinkToken::hash(LinkToken::generate()),
        ];
    }

    public function pastItsDate(): static
    {
        return $this->state(fn () => ['valid_until' => now()->subDay()->startOfSecond()]);
    }

    public function withdrawn(): static
    {
        return $this->afterCreating(fn (Quote $quote) => $quote->withdraw());
    }
}
