<?php

namespace App\Shop\Checkout;

use App\Models\Order;

/**
 * The answer of StartCheckout: where the visitor goes next, and with what.
 */
final readonly class CheckoutStart
{
    /**
     * @param  Order|null  $order  The order, whenever one exists for the submission key.
     * @param  string|null  $payAt  The payment page's address, for StartStatus::PayAt.
     * @param  list<LineChange>  $changes  For StartStatus::Changed.
     */
    public function __construct(
        public StartStatus $status,
        public ?Order $order = null,
        public ?string $payAt = null,
        public array $changes = [],
    ) {}
}
