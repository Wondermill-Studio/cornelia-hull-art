<?php

namespace App\Shop\Checkout;

use App\Enums\AttentionReason;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Events\Shop\OrderNeedsAttention;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\User;
use App\Payments\CloseResult;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\Gateways;
use Illuminate\Support\Facades\Log;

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
 *   is brought to the studio's attention. It is never released for that.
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

        try {
            $gateway = $this->gateways->named($checkout->gateway);
            $result = $gateway->close((string) $checkout->gateway_reference);
            $checkout->touchChecked();

            if ($result === CloseResult::Closed) {
                $this->payments->closedAtGateway($checkout);

                return $this->whereItStands($order, $checkout);
            }

            if ($result === CloseResult::AlreadyPaid) {
                $applied = $this->payments->apply($checkout->gateway, $gateway->facts((string) $checkout->gateway_reference));

                return $applied === Applied::NeedsAttention ? Closing::NeedsAttention : $this->whereItStands($order, $checkout);
            }
        } catch (GatewayUnreachable|GatewayNotAvailable) {
            // Nothing is known: as if it had not been asked.
        }

        return $this->kept($order, $checkout);
    }

    /**
     * The studio cancels an order that has not been paid. Closed at the
     * gateway first; only an order known to be closed unpaid is marked
     * cancelled. If it turns out to have been paid, the payment stands and
     * the answer says so.
     */
    public function cancel(Order $order, ?User $by = null): Closing
    {
        $closing = $this->close($order);

        if ($closing === Closing::Closed || $closing === Closing::NothingToClose) {
            $cancelled = Order::query()->whereKey($order->id)
                ->where('payment_state', PaymentState::NotCompleted)
                ->whereNull('cancelled_at')
                ->toBase()->update(['cancelled_at' => now(), 'cancelled_by' => $by?->id, 'updated_at' => now()]);

            if ($cancelled === 1) {
                return Closing::Closed;
            }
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
            $raised = $order->raiseAttention(AttentionReason::HeldTooLong, 'The payment provider could not be asked whether this order\'s '
                .'payment page is closed, for more than '.$limit.' minutes after it should have closed. What the order holds is still '
                .'kept, because it may have been paid. The site keeps trying; you can also check the payment in the provider\'s dashboard.');

            if ($raised) {
                Log::warning('An order\'s payment could not be checked for a long time; it now needs attention.', ['order' => $order->number]);
                event(new OrderNeedsAttention($order->id, AttentionReason::HeldTooLong));
            }
        }

        return Closing::Kept;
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
