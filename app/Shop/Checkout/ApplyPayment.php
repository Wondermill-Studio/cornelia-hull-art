<?php

namespace App\Shop\Checkout;

use App\Enums\AttentionReason;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Enums\ReservationState;
use App\Enums\SendingState;
use App\Events\Shop\OrderNeedsAttention;
use App\Events\Shop\OrderNotCompleted;
use App\Events\Shop\OrderPaid;
use App\Events\Shop\OrderRefunded;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentEvent;
use App\Models\Refund;
use App\Models\Reservation;
use App\Payments\CheckoutFacts;
use App\Payments\CheckoutStatus;
use App\Payments\CustomerFacts;
use App\Payments\RefundFact;
use App\Shop\Money;
use App\Shop\PieceAvailability;
use App\Support\ReadCommittedTransaction;
use ArrayObject;
use Closure;
use Illuminate\Support\Str;
use LogicException;

/**
 * The one way an order's payment state changes (plan section 6).
 *
 * Everything that learns something from the gateway ends here: a message
 * to the webhook, the reconciliation run, a visitor's retry, the studio's
 * "Check this payment again". apply() is given the facts as the gateway
 * states them and, in one transaction:
 *
 * 1. finds the checkout the facts name and locks its order;
 * 2. checks that the facts belong to it: the order's number, the currency,
 *    the amount before tax and the shipping, and for a payment that the
 *    page is complete and the total is the sum of its parts;
 * 3. makes the change the facts call for, if the order is not already
 *    there. Every change is one conditional UPDATE from the state it
 *    starts from (App\Shop\StateChange), so applying the same facts twice,
 *    or two sets of facts in the other order, changes nothing more;
 * 4. on anything that does not add up, marks the order as needing
 *    attention and changes nothing else: nothing is marked paid and
 *    nothing is released.
 *
 * What the facts can call for:
 *
 * - **Paid.** The checkout and the order become paid, every hold becomes
 *   taken, an original becomes Sold, the tax the gateway charged and the
 *   buyer's details are recorded, and the items wait to be sent.
 * - **Closed and unpaid.** The checkout is closed, the holds are released
 *   (an original is Available again) and the order is not completed. This
 *   is the only place a hold is released, and only ever on the gateway's
 *   word: its facts say the page expired unpaid, it confirmed a request to
 *   close the page (closedAtGateway()), or it refused outright to make a
 *   page (refusedAtGateway()). Never because time has passed.
 * - **Refunds.** Each is recorded once, by its reference; the order
 *   becomes partly refunded or refunded. A refund releases nothing: a sold
 *   original stays Sold and print stock stays taken, until a person
 *   decides otherwise in the studio.
 *
 * "Paid" is never undone by "closed", and a payment stated for an order
 * that was closed is not applied: that order needs attention, because
 * what it held may have been sold to someone else since.
 *
 * A message given along with the facts is marked applied inside the same
 * transaction, so its effects and its being finished are stored together
 * or not at all.
 *
 * The gateway is never called from here, and this is never called with a
 * transaction open: the events it fires (OrderPaid and the others) go out
 * after its own transaction has committed, once each, from whichever
 * caller made the change.
 */
final class ApplyPayment
{
    /**
     * @param  string  $gateway  The gateway that states the facts: its checkouts are the only ones looked at.
     * @param  PaymentEvent|null  $message  The stored message these facts answer, to be marked applied with them.
     */
    public function apply(string $gateway, CheckoutFacts $facts, ?PaymentEvent $message = null): Applied
    {
        return $this->change(function (ArrayObject $events) use ($gateway, $facts, $message): Applied {
            $checkout = Checkout::query()
                ->where('gateway', $gateway)
                ->where('gateway_reference', $facts->reference)
                ->first();

            if ($checkout === null) {
                return Applied::UnknownCheckout;
            }

            [$order, $checkout] = $this->lock($checkout);
            $applied = $this->decide($order, $checkout, $facts, $events);

            $message?->markApplied();

            return $applied;
        });
    }

    /**
     * The gateway was asked to close this checkout's page and confirmed
     * that it is closed and was not paid.
     */
    public function closedAtGateway(Checkout $checkout): Applied
    {
        return $this->change(function (ArrayObject $events) use ($checkout): Applied {
            [$order, $checkout] = $this->lock($checkout);

            if ($checkout->state !== CheckoutState::Open || $order->payment_state !== PaymentState::Waiting) {
                return Applied::NoChange;
            }

            $this->giveUp($order, $checkout->markClosed(), $events);

            return Applied::Closed;
        });
    }

    /**
     * The gateway refused outright to make a payment page for this
     * checkout: none exists, and none can be paid.
     *
     * @param  string  $reason  The gateway's own words. Never a buyer's details.
     */
    public function refusedAtGateway(Checkout $checkout, string $reason): Applied
    {
        return $this->change(function (ArrayObject $events) use ($checkout, $reason): Applied {
            [$order, $checkout] = $this->lock($checkout);

            if ($checkout->state !== CheckoutState::Starting || $order->payment_state !== PaymentState::Waiting) {
                return Applied::NoChange;
            }

            $this->giveUp($order, $checkout->markFailed($reason), $events);

            return Applied::Closed;
        });
    }

    /**
     * @param  ArrayObject<int, object>  $events
     */
    private function decide(Order $order, Checkout $checkout, CheckoutFacts $facts, ArrayObject $events): Applied
    {
        $wrong = $this->whatDoesNotAddUp($order, $facts);

        if ($wrong !== null) {
            return $this->attention($order, $wrong[0], $wrong[1], $events);
        }

        $applied = match (true) {
            $facts->paid => $this->paid($order, $checkout, $facts, $events),
            $facts->status === CheckoutStatus::Expired => $this->closedUnpaid($order, $checkout, $events),
            $facts->status === CheckoutStatus::Complete => $this->completeButUnpaid($order, $events),
            default => Applied::NoChange,
        };

        if ($facts->refunds !== [] && $order->payment_state->wasPaid()) {
            $refunded = $this->refunds($order, $checkout, $facts, $events);

            if ($applied === Applied::NoChange) {
                $applied = $refunded;
            }
        }

        return $applied;
    }

    /**
     * Whether the facts are this order's. Checked for every set of facts,
     * whatever they go on to say: nothing is paid and nothing is released
     * on facts that are not.
     *
     * @return array{0: AttentionReason, 1: string}|null
     */
    private function whatDoesNotAddUp(Order $order, CheckoutFacts $facts): ?array
    {
        if ($facts->orderReference !== $order->number) {
            return [AttentionReason::WrongOrder, 'The payment provider\'s record of this order\'s payment page names a different order. '
                .'Nothing was marked paid and nothing the order holds was given up.'];
        }

        if (strtoupper($facts->currency) !== strtoupper($order->currency)) {
            return [AttentionReason::CurrencyMismatch, 'The payment provider states this order\'s payment in a currency other than '
                .$order->currency.'. Nothing was marked paid and nothing the order holds was given up.'];
        }

        if ($facts->subtotalCents !== $order->subtotal_cents || $facts->shippingCents !== $order->shipping_cents) {
            return [AttentionReason::AmountMismatch, sprintf(
                'The order is for %s plus %s shipping. The payment provider states %s plus %s shipping. '
                .'Nothing was marked paid and nothing the order holds was given up.',
                Money::cents($order->subtotal_cents)->formatExact(),
                Money::cents($order->shipping_cents)->formatExact(),
                Money::cents($facts->subtotalCents)->formatExact(),
                Money::cents($facts->shippingCents)->formatExact(),
            )];
        }

        if (! $facts->paid) {
            return null;
        }

        if ($facts->totalCents !== $facts->subtotalCents + $facts->shippingCents + $facts->taxCents) {
            return [AttentionReason::AmountMismatch, sprintf(
                'The payment provider says %s was paid, which is not the order\'s %s plus %s shipping and %s tax. '
                .'Nothing was marked paid and nothing the order holds was given up.',
                Money::cents($facts->totalCents)->formatExact(),
                Money::cents($facts->subtotalCents)->formatExact(),
                Money::cents($facts->shippingCents)->formatExact(),
                Money::cents($facts->taxCents)->formatExact(),
            )];
        }

        if ($facts->status !== CheckoutStatus::Complete) {
            return [AttentionReason::PaymentIncomplete, 'The payment provider says this order was paid, but also that its payment page '
                .'was not completed. Nothing was marked paid and nothing the order holds was given up.'];
        }

        return null;
    }

    /**
     * @param  ArrayObject<int, object>  $events
     */
    private function paid(Order $order, Checkout $checkout, CheckoutFacts $facts, ArrayObject $events): Applied
    {
        if ($order->payment_state->wasPaid()) {
            // Applied before. Only what an earlier application could not
            // know is added: the buyer's details, if it had none.
            $this->recordBuyer($order, $facts->customer, onlyIfEmpty: true);

            return Applied::NoChange;
        }

        $holds = Reservation::query()->where('order_id', $order->id)->orderBy('artwork_id')->orderBy('id')->get();
        $stillHeld = $holds->every(fn (Reservation $hold): bool => $hold->state === ReservationState::Held);

        if ($order->payment_state !== PaymentState::Waiting || $checkout->state !== CheckoutState::Open || ! $stillHeld) {
            return $this->attention($order, AttentionReason::PaidAfterClosed, 'The payment provider says this order was paid after its '
                .'payment page had been closed and what it held had been given up. It was not marked paid, and nothing was held again: '
                .'what it held may have been sold to someone else since. The buyer may need a refund.', $events);
        }

        if (! $checkout->markPaid() || ! $order->markPaid()) {
            throw new LogicException('An order that was waiting, under its lock, could not be marked paid.');
        }

        foreach ($holds as $hold) {
            if ($hold->take() && $hold->artwork_id !== null) {
                PieceAvailability::sold($hold->artwork_id);
            }
        }

        // The tax is whatever the gateway charged (plan section 6, "Tax");
        // the amount before tax and the shipping were checked above.
        $order->forceFill([
            'tax_cents' => $facts->taxCents,
            'total_cents' => $order->subtotal_cents + $order->shipping_cents + $facts->taxCents,
        ])->save();
        $this->recordBuyer($order, $facts->customer, onlyIfEmpty: false);

        OrderItem::query()->where('order_id', $order->id)
            ->whereNull('declined_at')
            ->where('sending_state', SendingState::NotYet)
            ->update(['sending_state' => SendingState::ToSend, 'updated_at' => now()]);

        $events->append(new OrderPaid($order->id));

        return Applied::Paid;
    }

    /**
     * The gateway says the page is closed and was not paid.
     *
     * @param  ArrayObject<int, object>  $events
     */
    private function closedUnpaid(Order $order, Checkout $checkout, ArrayObject $events): Applied
    {
        // Paid stays paid, whatever a late "expired" says; closed stays closed.
        if ($checkout->state !== CheckoutState::Open || $order->payment_state !== PaymentState::Waiting) {
            return Applied::NoChange;
        }

        $this->giveUp($order, $checkout->markClosed(), $events);

        return Applied::Closed;
    }

    /**
     * The page was gone through to its end and the money has not been
     * taken (a way of paying that settles later, or one that failed). The
     * holds are kept; a person looks.
     *
     * @param  ArrayObject<int, object>  $events
     */
    private function completeButUnpaid(Order $order, ArrayObject $events): Applied
    {
        if ($order->payment_state !== PaymentState::Waiting) {
            return Applied::NoChange;
        }

        return $this->attention($order, AttentionReason::PaymentIncomplete, 'The buyer finished the payment page, but the payment provider '
            .'says the money has not been taken. The order was not marked paid; what it holds is kept until this is settled.', $events);
    }

    /**
     * Refunds as the gateway lists them: each recorded once, by its
     * reference. Nothing here touches a reservation or a piece.
     *
     * @param  ArrayObject<int, object>  $events
     */
    private function refunds(Order $order, Checkout $checkout, CheckoutFacts $facts, ArrayObject $events): Applied
    {
        $wentThrough = false;
        $changed = false;

        foreach ($facts->refunds as $stated) {
            $refund = Refund::query()->where('gateway', $checkout->gateway)->where('gateway_reference', $stated->reference)->first();

            if ($refund !== null && $refund->order_id !== $order->id) {
                return $this->attention($order, AttentionReason::WrongOrder, 'The payment provider lists a refund for this order that '
                    .'the site has recorded for a different order. Nothing was changed.', $events);
            }

            if ($refund === null) {
                Refund::query()->create([
                    'order_id' => $order->id,
                    'amount_cents' => $stated->amountCents,
                    'currency' => $order->currency,
                    'gateway' => $checkout->gateway,
                    'gateway_reference' => $stated->reference,
                    'state' => $stated->state,
                    'refunded_at' => $stated->state === RefundState::Succeeded ? now() : null,
                ]);
                $changed = true;
                $wentThrough = $wentThrough || $stated->state === RefundState::Succeeded;

                continue;
            }

            if ($this->refundMayBecome($refund, $stated)) {
                $undone = $refund->state === RefundState::Succeeded;
                $refund->forceFill([
                    'state' => $stated->state,
                    'amount_cents' => $stated->amountCents,
                    'refunded_at' => $stated->state === RefundState::Succeeded ? now() : $refund->refunded_at,
                ])->save();
                $changed = true;
                $wentThrough = $wentThrough || $stated->state === RefundState::Succeeded;

                if ($undone) {
                    $this->attention($order, AttentionReason::Other, 'The payment provider now says a refund of this order did not go '
                        .'through after all, after saying it had. The order still shows it as refunded; check it with the provider.', $events);
                }
            }
        }

        $refunded = $order->refundedCents();

        if ($refunded > 0) {
            $refunded >= $order->total_cents ? $order->markRefunded() : $order->markPartlyRefunded();
        }

        if ($wentThrough) {
            $events->append(new OrderRefunded($order->id, $order->payment_state === PaymentState::Refunded));
        }

        return $changed ? Applied::Refunded : Applied::NoChange;
    }

    /**
     * A refund's state only moves on: from "on its way" to anything else,
     * and from "went through" to "did not" (a provider can take one back).
     * Facts fetched a moment before a newer change was applied can
     * therefore never put it back.
     */
    private function refundMayBecome(Refund $refund, RefundFact $stated): bool
    {
        if ($refund->state === $stated->state) {
            return false;
        }

        return $refund->state === RefundState::Pending
            || ($refund->state === RefundState::Succeeded && $stated->state === RefundState::Failed);
    }

    /**
     * Give up what an unpaid order holds, its checkout being known closed.
     *
     * @param  bool  $marked  Whether the checkout's own change was made by the caller just now.
     * @param  ArrayObject<int, object>  $events
     */
    private function giveUp(Order $order, bool $marked, ArrayObject $events): void
    {
        if (! $marked) {
            throw new LogicException('A checkout read under its order\'s lock could not be closed.');
        }

        // In the order the pieces were locked when they were held.
        $holds = Reservation::query()->where('order_id', $order->id)
            ->where('state', ReservationState::Held)
            ->orderBy('artwork_id')->orderBy('id')->get();

        foreach ($holds as $hold) {
            if ($hold->release() && $hold->artwork_id !== null) {
                PieceAvailability::released($hold->artwork_id);
            }
        }

        if (! $order->markNotCompleted()) {
            throw new LogicException('An order that was waiting, under its lock, could not be marked not completed.');
        }

        $events->append(new OrderNotCompleted($order->id));
    }

    /**
     * The buyer's name, email and address, from the gateway's page and
     * nowhere else, cut to what the columns hold. Not written again once
     * they have been removed from the order.
     */
    private function recordBuyer(Order $order, ?CustomerFacts $customer, bool $onlyIfEmpty): void
    {
        if ($customer === null || $order->buyer_details_removed_at !== null) {
            return;
        }

        if ($onlyIfEmpty && collect(Order::BUYER_DETAILS)->contains(fn (string $column): bool => filled($order->getAttribute($column)))) {
            return;
        }

        $cut = fn (?string $value, int $length): ?string => $value === null ? null : Str::limit(trim($value), $length, '');
        $country = $customer->country !== null && preg_match('/\A[A-Za-z]{2}\z/', $customer->country) === 1
            ? strtoupper($customer->country)
            : null;

        $order->forceFill([
            'name' => $cut($customer->name, 100),
            'email' => $cut($customer->email, 254),
            'shipping_name' => $cut($customer->shippingName, 100),
            'shipping_line1' => $cut($customer->line1, 255),
            'shipping_line2' => $cut($customer->line2, 255),
            'shipping_city' => $cut($customer->city, 100),
            'shipping_state' => $cut($customer->state, 100),
            'shipping_postal_code' => $cut($customer->postalCode, 20),
            'shipping_country' => $country,
        ])->save();
    }

    /**
     * @param  ArrayObject<int, object>  $events
     */
    private function attention(Order $order, AttentionReason $reason, string $note, ArrayObject $events): Applied
    {
        if ($order->raiseAttention($reason, $note)) {
            $events->append(new OrderNeedsAttention($order->id, $reason));
        }

        return Applied::NeedsAttention;
    }

    /**
     * The checkout's order, locked until the transaction ends, and the
     * checkout as it is now that nobody else can change it.
     *
     * @return array{0: Order, 1: Checkout}
     */
    private function lock(Checkout $checkout): array
    {
        $order = Order::query()->whereKey($checkout->order_id)->lockForUpdate()->firstOrFail();

        return [$order, Checkout::query()->whereKey($checkout->id)->firstOrFail()];
    }

    /**
     * One transaction, and afterwards, only if it committed, its events.
     *
     * @param  Closure(ArrayObject<int, object>): Applied  $change
     */
    private function change(Closure $change): Applied
    {
        /** @var ArrayObject<int, object> $events */
        $events = new ArrayObject;

        $applied = ReadCommittedTransaction::run(fn (): Applied => $change($events));

        foreach ($events as $event) {
            event($event);
        }

        return $applied;
    }
}
