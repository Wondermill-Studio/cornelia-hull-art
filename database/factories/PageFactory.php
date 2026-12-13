<?php

namespace Database\Factories;

use App\Models\Page;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Makes draft pages. As with artworks, published() goes through
 * Page::publish() and applies to create().
 *
 * @extends Factory<Page>
 */
class PageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => ucfirst(fake()->unique()->word().' '.fake()->unique()->word()),
            'intro' => fake()->sentence(),
            'body' => '<p>'.fake()->paragraph().'</p>',
            'meta_description' => fake()->sentence(),
        ];
    }

    public function published(): static
    {
        return $this->afterCreating(fn (Page $page) => $page->publish());
    }

    public function trashed(): static
    {
        return $this->afterCreating(fn (Page $page) => $page->delete());
    }

    /**
     * A system page has a fixed address and cannot be trashed.
     */
    public function system(string $slug): static
    {
        return $this->state(['slug' => $slug, 'is_system' => true]);
    }
}
