<?php

namespace App\Events\Shop;

/**
 * An order will not be paid: its payment page is known to be closed
 * unpaid, or the gateway refused to make one. What it held was given up
 * in the same change. Fired once, after that change is committed.
 */
final readonly class OrderNotCompleted
{
    public function __construct(public int $orderId) {}
}
