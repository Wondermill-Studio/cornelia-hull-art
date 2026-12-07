<?php

namespace App\Events\Shop;

use App\Enums\AttentionReason;

/**
 * An order needs a person to look at it: something the gateway said does
 * not add up, or the gateway could not be asked for too long. Fired when
 * the reason is first recorded on the order, not again while it is open.
 */
final readonly class OrderNeedsAttention
{
    public function __construct(public int $orderId, public AttentionReason $reason) {}
}
