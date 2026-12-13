<?php

namespace Database\Factories;

use App\Enums\OrderItemKind;
use App\Models\Artwork;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Photograph;
use App\Models\PrintOption;
use App\Models\Series;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A line for an original, unless told otherwise.
 *
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'kind' => OrderItemKind::Original,
            'artwork_id' => Artwork::factory(),
            'title' => 'Heron at first light',
            'description' => 'Acrylic on river stone',
            'quantity' => 1,
            'unit_price_cents' => 12000,
        ];
    }

    /** A print of a size, reproducing a photograph. */
    public function ofPrint(?PrintOption $option = null, ?Photograph $photograph = null, int $quantity = 1): static
    {
        return $this->state(function () use ($option, $photograph, $quantity): array {
            $option ??= PrintOption::factory()->create();
            $photograph ??= Photograph::factory()->create(['artwork_id' => $option->artwork_id]);

            return [
                'kind' => OrderItemKind::Print,
                'artwork_id' => $option->artwork_id,
                'print_option_id' => $option->id,
                'photograph_id' => $photograph->id,
                'photograph_checksum' => $photograph->checksum_sha256,
                'title' => 'Print: Heron at first light',
                'description' => $option->label,
                'options' => ['size' => $option->label],
                'quantity' => $quantity,
                'unit_price_cents' => $option->price_cents,
            ];
        });
    }

    public function madeToOrder(?Series $series = null): static
    {
        return $this->state(fn () => [
            'kind' => OrderItemKind::MadeToOrder,
            'artwork_id' => null,
            'series_id' => $series !== null ? $series->id : Series::factory(),
            'title' => 'Farmyard Animals: Sheep',
            'description' => null,
            'options' => [['group' => 'Size', 'label' => 'Large', 'adjustment_cents' => 1500]],
            'unit_price_cents' => 10000,
            'customer_note' => 'With a blue ribbon, please.',
        ]);
    }
}
