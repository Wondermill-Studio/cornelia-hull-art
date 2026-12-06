<?php

namespace Database\Factories;

use App\Models\Artwork;
use App\Models\PrintOption;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrintOption>
 */
class PrintOptionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'artwork_id' => Artwork::factory(),
            'label' => fake()->unique()->numerify('Print ####'),
            'price_cents' => fake()->numberBetween(1500, 9500),
            'stock' => null,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function limitedTo(int $stock): static
    {
        return $this->state(['stock' => $stock]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
