<?php

namespace App\Events\Shop;

use App\Enums\AttentionReason;

/**
 * An order needs a person to look at it: something the gateway said does
 * not add up, or the gateway could not be asked for too long. Fired when
 * the reason is first recorded on the order, not again while it is open.
 *
 * Fired when its announcement is delivered (App\Shop\Announcements): at
 * least once, and after a failure possibly again with the same
 * `announcementId`. A listener does its work once per announcement.
 */
final readonly class OrderNeedsAttention
{
    public function __construct(public int $orderId, public AttentionReason $reason, public ?int $announcementId = null) {}
}
