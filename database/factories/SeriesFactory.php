<?php

namespace Database\Factories;

use App\Enums\SeriesOrderMode;
use App\Models\Series;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Makes drafts that are approved first. As for pieces (ArtworkFactory), the
 * other standings are reached through the model's own methods, after the
 * series is created.
 *
 * @extends Factory<Series>
 */
class SeriesFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => ucfirst(fake()->unique()->word().' '.fake()->unique()->word()),
            'summary' => fake()->sentence(),
            'description' => '<p>'.fake()->paragraph().'</p>',
            'base_price_cents' => 8500,
            'lead_time' => 'About three weeks',
        ];
    }

    public function published(?CarbonInterface $at = null): static
    {
        return $this->afterCreating(fn (Series $series) => $series->publish($at));
    }

    public function archived(): static
    {
        return $this->afterCreating(fn (Series $series) => $series->publish()->archive());
    }

    public function trashed(): static
    {
        return $this->afterCreating(fn (Series $series) => $series->delete());
    }

    public function orderedDirectly(): static
    {
        return $this->state(['order_mode' => SeriesOrderMode::Direct]);
    }
}
