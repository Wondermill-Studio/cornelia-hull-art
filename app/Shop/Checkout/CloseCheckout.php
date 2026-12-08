<?php

namespace App\Shop\Checkout;

use App\Enums\AttentionReason;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\User;
use App\Payments\CloseResult;
use App\Payments\Exceptions\CheckoutNotFound;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\Gateways;
use App\Shop\Announcements;
use App\Shop\ShopBusy;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Closes an order's unpaid checkout: at the gateway first, and only then
 * in the shop (plan section 5, "Closing").
 *
 * One routine for every reason to close: the page's time has come (the
 * reconciliation run), the visitor gave up before a page was recorded,
 * the studio cancels an unpaid order (cancel()), and later a quote is
 * withdrawn.
 *
 * Time passing is only ever the reason to try. What an order holds is
 * given up only on the gateway's word, and all of these words end in
 * ApplyPayment:
 *
 * - the gateway confirms that the page is closed and unpaid: released;
 * - the gateway says it was paid: that is a payment, however late, and is
 *   applied as one. Nothing is closed and nothing is cancelled;
 * - a checkout still "starting" is first settled with its idempotency
 *   key: a page that was made is recovered and then closed like any
 *   other; a page the gateway refuses to make does not exist: released;
 * - the gateway cannot be reached, or does not say: everything is kept
 *   and the next run tries again. An order kept this way for longer than
 *   `shop.checkout.attention_after_minutes` past its page's closing time
 *   is brought to the studio's attention. It is never released for that;
 * - the gateway says it knows no such page, of a page the site recorded:
 *   a contradiction. Everything is kept and the order needs attention at
 *   once (App\Payments\Exceptions\CheckoutNotFound).
 *
 * The one release that is a person's and not the gateway's is
 * endUnoffered(): a checkout that never got past "starting" and whose
 * time has run out (ApplyPayment::endedByStudio() says why that is safe).
 *
 * If the shop's own change has to give way to another and cannot be made
 * just now (App\Shop\ShopBusy), nothing is changed: close() lets that
 * through to the reconciliation run, which reports it and comes back;
 * cancel() and endUnoffered() answer "kept", and the person tries again.
 *
 * The gateway is called outside any transaction; each change in the shop
 * is ApplyPayment's own short one.
 */
final class CloseCheckout
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly StartCheckout $start,
        private readonly ApplyPayment $payments,
    ) {}

    public function close(Order $order): Closing
    {
        $order = Order::query()->whereKey($order->id)->firstOrFail();
        $checkout = $this->unsettled($order);

        if ($checkout === null || $order->payment_state !== PaymentState::Waiting) {
            return Closing::NothingToClose;
        }

        if ($checkout->state === CheckoutState::Starting) {
            $opening = $this->start->open($order, $checkout);

            if ($opening === Opening::Refused) {
                return Closing::Closed;
            }

            $checkout = $this->unsettled($order);

            if ($opening === Opening::Unknown || $checkout === null || $checkout->state !== CheckoutState::Open) {
                return $this->kept($order, $checkout);
            }
        }

        // Noted before asking: one that cannot be asked about still takes
        // its turn behind the others in the reconciliation run.
        $checkout->touchChecked();

        try {
            $gateway = $this->gateways->named($checkout->gateway);
            $result = $gateway->close((string) $checkout->gateway_reference);

            if ($result === CloseResult::Closed) {
                $this->payments->closedAtGateway($checkout);

                return $this->whereItStands($order, $checkout);
            }

            if ($result === CloseResult::AlreadyPaid) {
                $applied = $this->payments->apply($checkout->gateway, $gateway->facts((string) $checkout->gateway_reference));

                return $applied === Applied::NeedsAttention ? Closing::NeedsAttention : $this->whereItStands($order, $checkout);
            }

            if ($result === CloseResult::NotFound) {
                return $this->notFound($order);
            }
        } catch (CheckoutNotFound) {
            return $this->notFound($order);
        } catch (GatewayUnreachable|GatewayNotAvailable) {
            // Nothing is known: as if it had not been asked.
        }

        return $this->kept($order, $checkout);
    }

    /**
     * The studio ends an unpaid order whose checkout never got further
     * than "starting": the gateway never gave a usable answer about its
     * payment page, so no page was ever recorded or offered to the buyer.
     * What the order holds is given up and the order is cancelled.
     *
     * Allowed only once the page's closing time and the margin have
     * passed, and only for a checkout that is still "starting"; anything
     * else is cancel()'s. The checkout becomes "ended" for good, with who
     * ended it and why. Whether the person may do this
     * (StudioPermission::ManageOrders) is for the screen that calls it.
     *
     * @param  string  $why  The person's reason, in her words. Required.
     * @return Closing Closed: ended and released. Kept: not yet allowed (its time has not passed), or the shop was busy. NothingToClose: no checkout is "starting".
     */
    public function endUnoffered(Order $order, User $by, string $why): Closing
    {
        if (trim($why) === '') {
            throw new InvalidArgumentException('Ending an unpaid order by hand needs a reason.');
        }

        $order = Order::query()->whereKey($order->id)->firstOrFail();
        $checkout = $this->unsettled($order);

        if ($checkout === null || $checkout->state !== CheckoutState::Starting || $order->payment_state !== PaymentState::Waiting) {
            return Closing::NothingToClose;
        }

        try {
            $applied = $this->payments->endedByStudio($checkout, $by, $why);
        } catch (ShopBusy) {
            return Closing::Kept;
        }

        if ($applied !== Applied::Closed) {
            return Closing::Kept;
        }

        Log::notice('An unpaid order whose payment page was never offered was ended by hand.', ['order' => $order->number, 'by' => $by->id]);

        Order::query()->whereKey($order->id)
            ->where('payment_state', PaymentState::NotCompleted)->whereNull('cancelled_at')
            ->toBase()->update(['cancelled_at' => now(), 'cancelled_by' => $by->id, 'updated_at' => now()]);

        return Closing::Closed;
    }

    /**
     * The studio cancels an order that has not been paid. Closed at the
     * gateway first; only an order known to be closed unpaid is marked
     * cancelled. If it turns out to have been paid, the payment stands and
     * the answer says so. The buyer cancels her own order the same way,
     * with nobody named (work package 5). `Closed` is answered to the one
     * caller that marked the order cancelled.
     */
    public function cancel(Order $order, ?User $by = null): Closing
    {
        try {
            $closing = $this->close($order);
        } catch (ShopBusy) {
            return Closing::Kept;
        }

        if ($closing === Closing::Closed || $closing === Closing::NothingToClose) {
            $cancelled = Order::query()->whereKey($order->id)
                ->where('payment_state', PaymentState::NotCompleted)
                ->whereNull('cancelled_at')
                ->toBase()->update(['cancelled_at' => now(), 'cancelled_by' => $by?->id, 'updated_at' => now()]);

            // One caller cancels it. Another who pressed at the same
            // moment (the buyer and the studio, or two tabs) finds it
            // already cancelled: for her there was nothing left to close,
            // so that what follows a cancelling (the activity entry, the
            // email) follows once.
            return $cancelled === 1 ? Closing::Closed : Closing::NothingToClose;
        }

        return $closing;
    }

    /**
     * Say that an order's checkout could not be settled this time. Past
     * the set time, the order is brought to the studio's attention, once.
     */
    public function kept(Order $order, ?Checkout $checkout): Closing
    {
        $limit = (int) config('shop.checkout.attention_after_minutes');

        if ($checkout !== null && $checkout->closes_at->lessThanOrEqualTo(now()->subMinutes($limit))) {
            try {
                $raised = Announcements::attention($order, AttentionReason::HeldTooLong, 'The payment provider could not be asked whether this order\'s '
                    .'payment page is closed, for more than '.$limit.' minutes after it should have closed. What the order holds is still '
                    .'kept, because it may have been paid. The site keeps trying; you can also check the payment in the provider\'s dashboard. '
                    .($checkout->state === CheckoutState::Starting ? 'No payment page was ever offered to the buyer for it, so you can also end it by hand.' : ''));
            } catch (ShopBusy) {
                $raised = false;
            }

            if ($raised) {
                Log::warning('An order\'s payment could not be checked for a long time; it now needs attention.', ['order' => $order->number]);
            }
        }

        return Closing::Kept;
    }

    /**
     * The gateway says it knows no page by the reference the site
     * recorded for this order. Nothing is given up on that: a person looks.
     */
    private function notFound(Order $order): Closing
    {
        try {
            Announcements::attention($order, AttentionReason::PageNotFound, 'The payment provider says it has no record of this order\'s '
                .'payment page, though the site recorded one. Nothing was marked paid and nothing the order holds was given up. '
                .'This usually means the site is using different keys or a different account than when the order was placed.');
        } catch (ShopBusy) {
            return Closing::Kept;
        }

        return Closing::NeedsAttention;
    }

    /** After the gateway's word was applied: closed, paid, or neither yet. */
    private function whereItStands(Order $order, Checkout $checkout): Closing
    {
        $order = Order::query()->whereKey($order->id)->firstOrFail();

        return match (true) {
            $order->payment_state === PaymentState::NotCompleted => Closing::Closed,
            $order->payment_state->wasPaid() => Closing::Paid,
            $order->needsAttention() => Closing::NeedsAttention,
            default => $this->kept($order, $checkout),
        };
    }

    private function unsettled(Order $order): ?Checkout
    {
        return Checkout::query()->where('order_id', $order->id)
            ->whereIn('state', [CheckoutState::Starting, CheckoutState::Open])
            ->orderByDesc('id')->first();
    }
}
