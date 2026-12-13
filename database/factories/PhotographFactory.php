<?php

namespace Database\Factories;

use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\Series;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Rows only: no file is written. Tests that need the files upload a
 * synthetic photograph instead (tests/Support/Photos).
 *
 * @extends Factory<Photograph>
 */
class PhotographFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'artwork_id' => Artwork::factory(),
            'state' => PhotoState::Live,
            'position' => 0,
            'label' => fake()->randomElement(['Front', 'Reverse', 'Detail', null]),
            'alt_text' => fake()->sentence(),
            'source_path' => 'factory/'.Str::lower((string) Str::ulid()).'.jpg',
            'original_name' => 'IMG_'.fake()->numberBetween(1000, 9999).'.jpg',
            'mime_type' => 'image/jpeg',
            'byte_size' => fake()->numberBetween(100_000, 5_000_000),
            'checksum_sha256' => hash('sha256', Str::random(40)),
            'width' => 3000,
            'height' => 2000,
            'sizes_state' => SizesState::Pending,
        ];
    }

    public function forPage(?Page $page = null): static
    {
        return $this->state(fn () => [
            'artwork_id' => null,
            'page_id' => $page !== null ? $page->id : Page::factory(),
        ]);
    }

    public function forSeries(?Series $series = null): static
    {
        return $this->state(fn () => [
            'artwork_id' => null,
            'series_id' => $series !== null ? $series->id : Series::factory(),
        ]);
    }

    public function staged(): static
    {
        return $this->state(['state' => PhotoState::Staged]);
    }

    /** Sizes recorded as made (no files). */
    public function ready(): static
    {
        return $this->state([
            'sizes_state' => SizesState::Ready,
            'sizes' => [
                'thumbnail' => ['width' => 480, 'height' => 320, 'bytes' => 1000],
                'gallery' => ['width' => 1200, 'height' => 800, 'bytes' => 5000],
                'full' => ['width' => 2400, 'height' => 1600, 'bytes' => 20000],
            ],
            'sizes_generated_at' => now(),
        ]);
    }

    public function failed(string $reason = 'unreadable'): static
    {
        return $this->state(['sizes_state' => SizesState::Failed, 'sizes_error' => $reason]);
    }

    public function removed(): static
    {
        return $this->afterCreating(fn (Photograph $photo) => $photo->delete());
    }
}
