<?php

namespace App\Events\Shop;

/**
 * The gateway reported a refund that went through. Fired once for each
 * such refund, after it is recorded. Nothing the order holds was given
 * back: a refund never makes a sold original available again.
 */
final readonly class OrderRefunded
{
    /**
     * @param  bool  $inFull  Everything that was paid has now been refunded.
     */
    public function __construct(public int $orderId, public bool $inFull) {}
}
