<?php

namespace Database\Factories;

use App\Models\Artwork;
use App\Models\Order;
use App\Models\PrintOption;
use App\Models\Reservation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A hold on an original, unless told otherwise. Taken and released are
 * reached through the reservation's own methods, after it is created.
 *
 * @extends Factory<Reservation>
 */
class ReservationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'artwork_id' => Artwork::factory(),
            'quantity' => 1,
            'close_after' => now()->addMinutes(36)->startOfSecond(),
        ];
    }

    public function ofPrint(?PrintOption $option = null, int $quantity = 1): static
    {
        return $this->state(fn () => [
            'artwork_id' => null,
            'print_option_id' => $option !== null ? $option->id : PrintOption::factory(),
            'quantity' => $quantity,
        ]);
    }

    public function taken(): static
    {
        return $this->afterCreating(fn (Reservation $reservation) => $reservation->take());
    }

    public function released(): static
    {
        return $this->afterCreating(fn (Reservation $reservation) => $reservation->release());
    }
}
