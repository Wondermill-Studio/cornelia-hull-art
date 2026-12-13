<?php

namespace Database\Factories;

use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = ucfirst(fake()->unique()->word().' '.fake()->unique()->word());

        return [
            'name' => $name,
            'singular' => $name,
            'description' => null,
            'sort_order' => fake()->numberBetween(1, 99),
        ];
    }

    /**
     * Removed in Site settings: kept, and passed over by everything that
     * reads collections.
     */
    public function trashed(): static
    {
        return $this->state(['deleted_at' => now()]);
    }
}
