<?php

namespace Database\Factories;

use App\Models\Checkout;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A checkout that is starting on the fake gateway: written with its key,
 * before the gateway is asked. Other states are reached through the
 * checkout's own methods, after it is created.
 *
 * @extends Factory<Checkout>
 */
class CheckoutFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'gateway' => 'fake',
            'closes_at' => now()->addMinutes(31)->startOfSecond(),
        ];
    }

    public function open(): static
    {
        return $this->afterCreating(fn (Checkout $checkout) => $checkout->markOpen(
            'fake_cs_'.Str::lower(Str::random(32)),
            'http://corneliahull.localhost/fake-gateway/pay/factory',
        ));
    }
}
