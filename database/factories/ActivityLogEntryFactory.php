<?php

namespace Database\Factories;

use App\Enums\ActivityAction;
use App\Models\ActivityLogEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActivityLogEntry>
 */
class ActivityLogEntryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'action' => ActivityAction::Created,
            'subject_type' => 'Artwork',
            'subject_id' => fake()->numberBetween(1, 500),
            'summary' => fake()->sentence(4),
        ];
    }

    public function bySystem(): static
    {
        return $this->state(['user_id' => null]);
    }
}
