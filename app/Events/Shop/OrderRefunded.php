<?php

namespace App\Events\Shop;

/**
 * The gateway reported a refund that went through. Fired once for each
 * such refund, after it is recorded. Nothing the order holds was given
 * back: a refund never makes a sold original available again.
 *
 * Fired when its announcement is delivered (App\Shop\Announcements): at
 * least once, and after a failure possibly again with the same
 * `announcementId`. A listener does its work once per announcement.
 */
final readonly class OrderRefunded
{
    /**
     * @param  bool  $inFull  Everything that was paid has now been refunded.
     */
    public function __construct(public int $orderId, public bool $inFull, public ?int $announcementId = null) {}
}
