<?php

namespace Database\Factories;

use App\Models\Series;
use App\Models\SeriesOption;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SeriesOption>
 */
class SeriesOptionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'series_id' => Series::factory(),
            'group_label' => 'Size',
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
