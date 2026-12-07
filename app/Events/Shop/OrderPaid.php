<?php

namespace App\Events\Shop;

/**
 * An order was paid: the gateway said so, the amounts were the order's,
 * and what it held is now taken (App\Shop\Checkout\ApplyPayment). Fired
 * once, after the change is committed, by whichever of the webhook and the
 * reconciliation run made it.
 *
 * Like every event of the shop it names the order by its row and carries
 * nothing else: a listener reads what it needs, and nothing about a buyer
 * travels through a queue or a log.
 *
 * Fired when its announcement is delivered (App\Shop\Announcements): at
 * least once, and after a failure possibly again with the same
 * `announcementId`. A listener does its work once per announcement.
 */
final readonly class OrderPaid
{
    public function __construct(public int $orderId, public ?int $announcementId = null) {}
}
