<?php

namespace Database\Factories;

use App\Enums\RefundState;
use App\Models\Order;
use App\Models\Refund;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A refund the gateway reported as made.
 *
 * @extends Factory<Refund>
 */
class RefundFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'amount_cents' => 2500,
            'gateway' => 'fake',
            'gateway_reference' => 'fake_re_'.Str::lower(Str::random(24)),
            'state' => RefundState::Succeeded,
            'refunded_at' => now(),
        ];
    }
}
