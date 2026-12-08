<?php

namespace Database\Factories;

use App\Enums\OrderOrigin;
use App\Models\Order;
use App\Models\Quote;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An order from a cart, waiting for payment, with nothing known yet about
 * the buyer (the gateway supplies that). Its lines are OrderItemFactory's;
 * the amounts here are plausible, not worked out from them. Other payment
 * states are reached through the order's own methods, after it is created.
 * Buyers are always made up.
 *
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'origin' => OrderOrigin::Cart,
            'subtotal_cents' => 12000,
            'shipping_cents' => 900,
            'tax_cents' => 0,
            'total_cents' => 12900,
        ];
    }

    public function fromQuote(?Quote $quote = null): static
    {
        return $this->state(fn () => [
            'origin' => OrderOrigin::Quote,
            'quote_id' => $quote !== null ? $quote->id : Quote::factory(),
        ]);
    }

    /** With the made-up buyer the gateway would have supplied. */
    public function withBuyer(): static
    {
        return $this->state(fn () => [
            'name' => 'Ada Example',
            'email' => 'ada.example@example.com',
            'shipping_name' => 'Ada Example',
            'shipping_line1' => '1 Example Street',
            'shipping_city' => 'Exampleville',
            'shipping_state' => 'IL',
            'shipping_postal_code' => '00000',
            'shipping_country' => 'US',
        ]);
    }

    public function paid(): static
    {
        return $this->withBuyer()->afterCreating(fn (Order $order) => $order->markPaid());
    }

    public function notCompleted(): static
    {
        return $this->afterCreating(fn (Order $order) => $order->markNotCompleted());
    }
}
