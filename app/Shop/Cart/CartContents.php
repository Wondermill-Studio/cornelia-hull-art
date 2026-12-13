<?php

namespace App\Shop\Cart;

use App\Shop\Checkout\LineRequest;
use App\Site\Views\CartLineView;

/**
 * A cart as it stands at this moment, read again from the database
 * (CartReader): what its page shows, and what "Check out" would ask for.
 */
final readonly class CartContents
{
    /**
     * @param  list<CartLineView>  $lines  In the cart's order.
     * @param  array<string, string>  $names  Line => what it may be called in a sentence; a line whose listing is not public has none.
     * @param  array<string, int>  $unitCents  Line => the price of one now, for every line that has one.
     * @param  array<string, LineRequest>  $requests  Line => what checkout would ask for, without the price she was shown; only for lines that can be asked for at all.
     * @param  bool  $blocked  Whether a line cannot be ordered as it stands.
     */
    public function __construct(
        public array $lines,
        public array $names,
        public array $unitCents,
        public array $requests,
        public int $subtotalCents,
        public int $shippingCents,
        public bool $blocked,
    ) {}

    public function totalCents(): int
    {
        return $this->subtotalCents + $this->shippingCents;
    }

    public function isEmpty(): bool
    {
        return $this->lines === [];
    }
}
