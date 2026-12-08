<?php

namespace App\Listeners\Shop;

use App\Events\Shop\OrderNeedsAttention;
use App\Events\Shop\OrderPaid;
use App\Events\Shop\OrderRefunded as OrderRefundedEvent;
use App\Models\Order;
use App\Notifications\Shop\NewPaidOrder;
use App\Notifications\Shop\OrderConfirmed;
use App\Notifications\Shop\OrderNeedsYourAttention;
use App\Notifications\Shop\OrderRefunded;
use App\Shop\Orders\OrderEmails;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\Dispatcher;

/**
 * The emails that follow a change to an order's payment (plan section
 * 12), driven by the shop's announcements (App\Shop\Announcements):
 *
 * - paid: a confirmation to the buyer, and "a new order" to the studio;
 * - refunded: a short note to the buyer;
 * - needs attention: the explanation to the studio.
 *
 * "Not completed" sends nothing: nobody has paid and the site has nobody
 * to write to.
 *
 * Queued, so delivering an announcement never waits on anything here,
 * and what waits in the queue is an order's row number and the
 * announcement's. An announcement is delivered at least once and may
 * come twice, or to two workers at once: each email is tied to the
 * announcement's number, and OrderEmails sends it once.
 */
final class SendOrderEmails implements ShouldQueue
{
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(private readonly OrderEmails $emails) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(OrderPaid::class, [self::class, 'paid']);
        $events->listen(OrderRefundedEvent::class, [self::class, 'refunded']);
        $events->listen(OrderNeedsAttention::class, [self::class, 'needsAttention']);
    }

    public function paid(OrderPaid $event): void
    {
        $order = Order::query()->with('items')->find($event->orderId);

        if ($order === null || ! $order->payment_state->wasPaid()) {
            return;
        }

        $marker = self::marker($event->announcementId, 'paid', $order);

        // The studio first: a paid order is always announced to it.
        $this->emails->toStudio($order, 'new_order', $marker.':studio', new NewPaidOrder($order), always: true);
        $this->emails->toBuyer($order, 'confirmed', $marker.':buyer', new OrderConfirmed($order));
    }

    public function refunded(OrderRefundedEvent $event): void
    {
        $order = Order::query()->find($event->orderId);

        if ($order === null || ! $order->payment_state->wasPaid() || $order->refundedCents() < 1) {
            return;
        }

        $this->emails->toBuyer($order, 'refunded', self::marker($event->announcementId, 'refunded', $order).':buyer', new OrderRefunded($order));
    }

    public function needsAttention(OrderNeedsAttention $event): void
    {
        $order = Order::query()->find($event->orderId);

        if ($order === null) {
            return;
        }

        // Money was taken, or is being taken back: never held back.
        $this->emails->toStudio(
            $order,
            'attention',
            self::marker($event->announcementId, 'attention', $order).':studio',
            new OrderNeedsYourAttention($order),
            always: $event->reason->gravity() >= 3,
        );
    }

    /**
     * What an email follows: the announcement, by its number. An event
     * fired without one (by hand) is tied to the order, so it is still
     * sent once.
     */
    private static function marker(?int $announcementId, string $what, Order $order): string
    {
        return $announcementId !== null ? 'announcement:'.$announcementId : 'order:'.$order->id.':'.$what;
    }
}
