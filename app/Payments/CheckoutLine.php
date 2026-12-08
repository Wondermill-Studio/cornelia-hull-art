<?php

namespace App\Payments;

use InvalidArgumentException;

/**
 * One line of what is to be paid for, as the order wrote it: its own title
 * and price, never read again from a listing.
 */
final readonly class CheckoutLine
{
    public function __construct(
        public string $title,
        public int $unitPriceCents,
        public int $quantity,
        public ?string $description = null,
    ) {
        if ($unitPriceCents < 0 || $quantity < 1) {
            throw new InvalidArgumentException('A line to be paid for has a price of zero or more and a quantity of at least one.');
        }
    }

    public function totalCents(): int
    {
        return $this->unitPriceCents * $this->quantity;
    }

    /**
     * @return array{title: string, unit_price_cents: int, quantity: int, description: string|null}
     */
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'unit_price_cents' => $this->unitPriceCents,
            'quantity' => $this->quantity,
            'description' => $this->description,
        ];
    }
}
