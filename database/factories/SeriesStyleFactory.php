<?php

namespace Database\Factories;

use App\Models\Series;
use App\Models\SeriesStyle;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SeriesStyle>
 */
class SeriesStyleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'series_id' => Series::factory(),
            'label' => ucfirst(fake()->unique()->word()),
            'price_adjustment_cents' => 0,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
