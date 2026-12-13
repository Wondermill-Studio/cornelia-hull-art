<?php

namespace Database\Factories;

use App\Enums\Availability;
use App\Enums\SalesMethod;
use App\Models\Artwork;
use App\Models\Category;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Makes drafts. The other states change a piece's standing through the same
 * methods the studio uses (publish(), archive(), delete()), so a "published"
 * piece has its address and first-published time, and a mass-assignment of
 * `status` or `slug` is never needed. Those states run after the piece is
 * created, so they apply to create(), not make().
 *
 * @extends Factory<Artwork>
 */
class ArtworkFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'category_id' => Category::factory(),
            'title' => ucfirst(fake()->unique()->word().' '.fake()->unique()->word().' '.fake()->unique()->word()),
            'summary' => fake()->sentence(),
            'description' => '<p>'.fake()->paragraph().'</p>',
            'year' => (string) fake()->numberBetween(2015, 2026),
            'medium' => 'Acrylic',
            'support' => 'Stone',
            'dimensions' => '8 x 6 cm',
            // Said outright, so that a test's piece means what it always
            // has whatever a new piece in the studio starts as: available()
            // and sold() are pieces offered at a set price.
            'sales_method' => SalesMethod::FixedPrice,
        ];
    }

    public function uncategorised(): static
    {
        return $this->state(['category_id' => null]);
    }

    /**
     * On the site: published through Artwork::publish().
     */
    public function published(?CarbonInterface $at = null): static
    {
        return $this->afterCreating(fn (Artwork $artwork) => $artwork->publish($at));
    }

    /**
     * Published once, then hidden.
     */
    public function archived(?CarbonInterface $firstPublishedAt = null): static
    {
        return $this->afterCreating(fn (Artwork $artwork) => $artwork->publish($firstPublishedAt)->archive());
    }

    /**
     * Published once, then taken off the site: a draft with an address.
     */
    public function unpublished(?CarbonInterface $firstPublishedAt = null): static
    {
        return $this->afterCreating(fn (Artwork $artwork) => $artwork->publish($firstPublishedAt)->unpublish());
    }

    public function trashed(): static
    {
        return $this->afterCreating(fn (Artwork $artwork) => $artwork->delete());
    }

    public function available(int $priceCents = 12000): static
    {
        return $this->state(['availability' => Availability::Available, 'price_cents' => $priceCents]);
    }

    public function sold(int $priceCents = 12000): static
    {
        return $this->state(['availability' => Availability::Sold, 'price_cents' => $priceCents]);
    }

    public function onHold(int $priceCents = 12000): static
    {
        return $this->state(['availability' => Availability::OnHold, 'price_cents' => $priceCents]);
    }

    public function featured(): static
    {
        return $this->state(['is_featured' => true]);
    }

    public function curatedAt(int $position): static
    {
        return $this->state(['sort_order' => $position]);
    }
}
