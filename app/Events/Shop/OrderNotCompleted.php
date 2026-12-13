<?php

namespace App\Events\Shop;

/**
 * An order will not be paid: its payment page is known to be closed
 * unpaid, or the gateway refused to make one. What it held was given up
 * in the same change. Fired once, after that change is committed.
 *
 * Fired when its announcement is delivered (App\Shop\Announcements): at
 * least once, and after a failure possibly again with the same
 * `announcementId`. A listener does its work once per announcement.
 */
final readonly class OrderNotCompleted
{
    public function __construct(public int $orderId, public ?int $announcementId = null) {}
}
