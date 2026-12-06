<?php

namespace Database\Factories;

use App\Models\Subject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subject>
 */
class SubjectFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => ucfirst(fake()->unique()->word().' '.fake()->unique()->word()),
            'sort_order' => fake()->numberBetween(1, 99),
        ];
    }

    public function trashed(): static
    {
        return $this->afterCreating(fn (Subject $subject) => $subject->delete());
    }
}
