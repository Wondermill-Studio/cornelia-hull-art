<?php

namespace Database\Factories;

use App\Enums\RequestKind;
use App\Models\PieceRequest;
use App\Models\Series;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An individual commission from a made-up visitor, unless told otherwise.
 *
 * @extends Factory<PieceRequest>
 */
class PieceRequestFactory extends Factory
{
    protected $model = PieceRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => RequestKind::Commission,
            'answers' => ['piece' => 'A painted stone', 'subject' => 'A heron', 'size' => 'Palm-sized', 'needed_by' => null, 'budget' => '$100 to $200'],
            'message' => fake()->paragraph(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
        ];
    }

    public function forSeries(?Series $series = null): static
    {
        return $this->state(fn () => [
            'kind' => RequestKind::Series,
            'series_id' => $series !== null ? $series->id : Series::factory(),
            'answers' => null,
            'chosen' => ['series' => 'Farmyard Animals', 'style' => 'Sheep', 'options' => [], 'price_cents' => 8500],
        ]);
    }
}
