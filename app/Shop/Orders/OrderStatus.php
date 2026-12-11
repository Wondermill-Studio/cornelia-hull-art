<?php

namespace App\Shop\Orders;

use App\Enums\AttentionReason;
use App\Enums\PaymentState;
use App\Enums\SendingState;
use App\Models\Order;
use App\Models\OrderItem;
use App\Shop\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one plain status an order shows in the studio (plan section 8).
 *
 * Payment, sending, cancelling and "needs attention" are kept apart in
 * the data. Cornelia is shown one of these, the first that is true, with
 * a sentence saying what to do next:
 *
 * 1. Needs your attention: something did not add up and nobody has said
 *    what was done about it. Whatever else is true of the order.
 * 2. Cancelled: an unpaid order that someone cancelled.
 * 3. Refunded: everything that was paid was given back.
 * 4. Not completed: its payment page closed unpaid.
 * 5. Waiting for payment.
 * 6. To send: paid, and an item that was not declined waits to be sent.
 * 7. To refund: paid, nothing left to send, and an item that will not be
 *    sent has not been refunded yet (its price is more than what was
 *    given back so far).
 * 8. Partly refunded: paid, sent, and part of the money was given back.
 * 9. Sent.
 *
 * of() answers for one order from its loaded rows. The list needs the
 * same answer for many orders, sorted and filtered, so the same rules are
 * written once more as SQL (RANK, only()); OrderStatusTest holds the
 * two to each other.
 */
enum OrderStatus: string
{
    case Attention = 'attention';
    case ToSend = 'to_send';
    case ToRefund = 'to_refund';
    case Waiting = 'waiting';
    case Sent = 'sent';
    case PartlyRefunded = 'partly_refunded';
    case Refunded = 'refunded';
    case Cancelled = 'cancelled';
    case NotCompleted = 'not_completed';

    /** The values of the list's filter. */
    public const FILTERS = ['open', 'to-do', 'waiting', 'sent', 'refunded', 'not-paid'];

    public function label(): string
    {
        return match ($this) {
            self::Attention => 'Needs your attention',
            self::ToSend => 'To send',
            self::ToRefund => 'To refund',
            self::Waiting => 'Waiting for payment',
            self::Sent => 'Sent',
            self::PartlyRefunded => 'Partly refunded',
            self::Refunded => 'Refunded',
            self::Cancelled => 'Cancelled',
            self::NotCompleted => 'Never paid',
        };
    }

    /** Something for her to do. */
    public function needsDoing(): bool
    {
        return in_array($this, [self::Attention, self::ToSend, self::ToRefund], true);
    }

    /**
     * Where it comes in the list: what needs doing, then what waits for
     * its buyer, then everything that is finished.
     */
    public function rankInList(): int
    {
        return match ($this) {
            self::Attention => 0,
            self::ToSend, self::ToRefund => 1,
            self::Waiting => 2,
            default => 3,
        };
    }

    /**
     * @param  Order  $order  With `items` loaded, or loadable.
     */
    public static function of(Order $order): self
    {
        if ($order->needsAttention()) {
            return self::Attention;
        }

        if ($order->isCancelled()) {
            return self::Cancelled;
        }

        return match ($order->payment_state) {
            PaymentState::Refunded => self::Refunded,
            PaymentState::NotCompleted => self::NotCompleted,
            PaymentState::Waiting => self::Waiting,
            PaymentState::Paid, PaymentState::PartlyRefunded => match (true) {
                $order->sendingState() === SendingState::ToSend => self::ToSend,
                self::owedCents($order) > 0 => self::ToRefund,
                $order->payment_state === PaymentState::PartlyRefunded => self::PartlyRefunded,
                default => self::Sent,
            },
        };
    }

    /**
     * What the items that will not be sent cost, less what has been given
     * back so far: what is still to be refunded at the provider. Shipping
     * and tax are left to her judgment and are not counted.
     */
    public static function owedCents(Order $order): int
    {
        $declined = (int) $order->items->filter(fn (OrderItem $item): bool => $item->isDeclined())
            ->sum(fn (OrderItem $item): int => $item->lineTotalCents());

        return $declined === 0 ? 0 : max(0, $declined - $order->refundedCents());
    }

    /**
     * What would be still to refund if this item, too, were said not to
     * be sent: what "This will not be sent" tells her before she says so.
     */
    public static function owedCentsIfDeclined(Order $order, OrderItem $item): int
    {
        $declined = (int) $order->items->filter(fn (OrderItem $other): bool => $other->isDeclined() || $other->is($item))
            ->sum(fn (OrderItem $other): int => $other->lineTotalCents());

        return max(0, $declined - $order->refundedCents());
    }

    /**
     * The reasons for which an unpaid order cannot be cancelled by hand:
     * the payment provider's own record of the order's payment page does
     * not match the order, so every attempt to close the page ends the
     * same way (CloseCheckout answers Closing::NeedsAttention) until that
     * record is put right at the provider. "The payment names another
     * order" is left out: it is also raised for a payment made somewhere
     * else, when this order's own page can still be closed.
     */
    public const NOT_CANCELLED_WHILE = [AttentionReason::AmountMismatch, AttentionReason::CurrencyMismatch];

    /** Whether "Cancel this order" would be refused for that: said on the page instead of offered. */
    public static function cancelWaitsForAttention(Order $order): bool
    {
        return $order->payment_state === PaymentState::Waiting
            && $order->needsAttention()
            && in_array($order->attention_reason, self::NOT_CANCELLED_WHILE, true);
    }

    public const MAKE_THEN_SEND = 'Make what is made to order, then pack the order and send it, and mark it as sent.';

    /**
     * What to do next, in a sentence, on the order's own page: the list's
     * sentence, except where that one says to open the order.
     */
    public function nextOnItsPage(Order $order): string
    {
        return $this === self::Attention
            ? 'Read what happened below, and follow its steps.'
            : $this->next($order);
    }

    /**
     * What to do next, in a sentence.
     */
    public function next(Order $order): string
    {
        $sentSome = $order->items->contains(fn (OrderItem $item): bool => ! $item->isDeclined() && $item->sending_state === SendingState::Sent);
        $refunded = $order->payment_state->wasPaid() ? $order->refundedCents() : 0;
        // Something in it is made to order and still to be sent.
        $toMake = $order->items->contains(fn (OrderItem $item): bool => $item->isMadeToOrder() && ! $item->isDeclined() && $item->sending_state !== SendingState::Sent);

        return match ($this) {
            self::Attention => 'Open it to see what happened and what to do.',
            self::ToSend => trim(($sentSome ? 'Part of it has been sent. Send the rest, then mark it as sent.' : ($toMake ? self::MAKE_THEN_SEND : 'Pack it and send it, then mark it as sent.'))
                .($refunded > 0 ? ' '.Money::cents($refunded)->formatExact().' of the payment was refunded.' : '')),
            self::ToRefund => 'Something in it will not be sent. Refund '.Money::cents(self::owedCents($order))->formatExact().' at the payment provider.',
            self::Waiting => 'Nothing to do yet. The buyer has not paid; the order closes by itself if they do not.',
            self::Sent => 'Nothing more to do.',
            self::PartlyRefunded => Money::cents($refunded)->formatExact().' of the payment was refunded. Nothing more to do.',
            self::Refunded => 'The whole payment was refunded. Nothing more to do.',
            self::Cancelled => 'Nothing more to do.',
            self::NotCompleted => 'The buyer did not pay. Nothing to do.',
        };
    }

    // The same rules for the list, in SQL ----------------------------------

    // Written out as constants, with the states' values spelled as the
    // enums spell them (OrderStatusTest compares the two answers).

    private const OPEN_ATTENTION = '(orders.attention_reason is not null and orders.attention_resolved_at is null)';

    private const PAID_NOT_ALL_BACK = "orders.payment_state in ('paid', 'partly_refunded')";

    private const TO_SEND = '('.self::PAID_NOT_ALL_BACK.' and exists (select 1 from order_items i where i.order_id = orders.id '
        ."and i.declined_at is null and i.sending_state = 'to_send'))";

    private const TO_REFUND = '('.self::PAID_NOT_ALL_BACK.' and not '.self::TO_SEND
        .' and (select coalesce(sum(i.quantity * i.unit_price_cents), 0) from order_items i where i.order_id = orders.id and i.declined_at is not null)'
        ." > (select coalesce(sum(r.amount_cents), 0) from refunds r where r.order_id = orders.id and r.state = 'succeeded'))";

    private const SETTLED = 'not '.self::OPEN_ATTENTION;

    /** rankInList(), for ORDER BY. */
    public const RANK = 'case when '.self::OPEN_ATTENTION.' then 0 when '.self::TO_SEND.' or '.self::TO_REFUND
        ." then 1 when orders.payment_state = 'waiting' then 2 else 3 end";

    /** What needs doing: the longest-waiting first. Nothing for the rest. */
    public const OLDEST_FIRST_IF_TO_DO = 'case when '.self::RANK.' < 2 then orders.id end asc';

    /**
     * Narrow a list of orders to one of FILTERS:
     *
     * - open: everything but orders that were never paid and are closed
     *   (an abandoned payment page is not something to look at every
     *   day); one of those that needs attention is still shown.
     * - to-do: needs attention, to send, to refund.
     * - waiting, sent (which includes partly refunded), refunded.
     * - not-paid: not completed, and cancelled.
     *
     * @param  Builder<Order>  $orders
     */
    public static function only(Builder $orders, string $filter): void
    {
        match ($filter) {
            'to-do' => $orders->whereRaw('('.self::OPEN_ATTENTION.' or '.self::TO_SEND.' or '.self::TO_REFUND.')'),
            'waiting' => $orders->whereRaw(self::SETTLED." and orders.payment_state = 'waiting' and orders.cancelled_at is null"),
            'sent' => $orders->whereRaw(self::SETTLED.' and '.self::PAID_NOT_ALL_BACK.' and not '.self::TO_SEND.' and not '.self::TO_REFUND),
            'refunded' => $orders->whereRaw(self::SETTLED." and orders.payment_state = 'refunded' and orders.cancelled_at is null"),
            'not-paid' => $orders->whereRaw(self::SETTLED." and (orders.cancelled_at is not null or orders.payment_state = 'not_completed')"),
            default => $orders->whereRaw('('.self::OPEN_ATTENTION." or (orders.payment_state <> 'not_completed' and orders.cancelled_at is null))"),
        };
    }
}
