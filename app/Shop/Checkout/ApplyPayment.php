<?php

namespace App\Shop\Checkout;

use App\Enums\AnnouncementKind;
use App\Enums\AttentionReason;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\QuoteState;
use App\Enums\RefundState;
use App\Enums\ReservationState;
use App\Enums\SendingState;
use App\Models\Artwork;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentEvent;
use App\Models\PrintOption;
use App\Models\Quote;
use App\Models\Refund;
use App\Models\Reservation;
use App\Models\User;
use App\Payments\CheckoutFacts;
use App\Payments\CheckoutStatus;
use App\Payments\CustomerFacts;
use App\Payments\RefundFact;
use App\Payments\RefusalCode;
use App\Shop\Announcements;
use App\Shop\Money;
use App\Shop\PieceAvailability;
use App\Shop\ShopBusy;
use App\Shop\ShopTransaction;
use Illuminate\Database\Eloquent\Collection;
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
 * 1. locks the order of the checkout the facts name, then the checkout,
 *    and reads both as they are now. What the order holds is locked and
 *    read only when it is about to change, in the shop's one order of
 *    locks (App\Shop\ShopTransaction): the pieces, the print sizes, the
 *    holds. Every one of these is a locking read, so none of it depends
 *    on the isolation level the transaction runs at;
 * 2. checks that the facts belong to it: the order's number, the currency,
 *    and whichever of the amount before tax and the shipping the gateway
 *    states (it may state neither for a page nobody has paid); for a
 *    payment, that every amount is stated, that the page is complete and
 *    that the total is the sum of its parts;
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
 *   taken, an original becomes Sold, the tax the gateway charged, the
 *   payment's own reference and the buyer's details are recorded, the
 *   items wait to be sent, and the order's quote, if it came from one,
 *   becomes paid.
 * - **Closed and unpaid.** The checkout is closed, the holds are released
 *   (an original is Available again) and the order is not completed. This
 *   is the only place a hold is released, and only ever on the gateway's
 *   word: its facts say the page expired unpaid, it confirmed a request to
 *   close the page (closedAtGateway()), or it refused outright to make a
 *   page (refusedAtGateway()). Never because time has passed. The one
 *   exception is a person's: endedByStudio(), which says why it is safe.
 * - **Taken, and given back in full.** A payment that did not add up was
 *   never applied; once the gateway says all of it has been returned, on a
 *   page that is finished with, the checkout is closed and the holds are
 *   released like a page that closed unpaid (closeAsGivenBack()).
 * - **Refunds.** Each is recorded once, by its reference; the order
 *   becomes partly refunded or refunded. A refund releases nothing: a sold
 *   original stays Sold and print stock stays taken, until a person
 *   decides otherwise in the studio.
 * - **A dispute.** The buyer's bank disputes the payment: the order needs
 *   attention, and nothing else changes.
 *
 * "Paid" is never undone by "closed", and a payment stated for an order
 * that was closed is not applied: that order needs attention, because
 * what it held may have been sold to someone else since.
 *
 * A message given along with the facts is marked applied inside the same
 * transaction, so its effects and its being finished are stored together
 * or not at all.
 *
 * The gateway is never called from here. What is to be told of a change
 * (the order was paid, was not completed, was refunded, needs attention)
 * is written down in the same transaction and delivered after it
 * (App\Shop\Announcements), so it is not lost if the process stops then.
 *
 * A transaction that had to give way to another is run again
 * (App\Shop\ShopTransaction); if that does not help, ShopBusy is thrown
 * and nothing was written: every caller then says "try again".
 */
final class ApplyPayment
{
    /**
     * @param  string  $gateway  The gateway that states the facts: its checkouts are the only ones looked at.
     * @param  PaymentEvent|null  $message  The stored message these facts answer, to be marked applied with them.
     *
     * @throws ShopBusy
     */
    public function apply(string $gateway, CheckoutFacts $facts, ?PaymentEvent $message = null): Applied
    {
        // Found before the transaction begins, so that inside it nothing
        // is read before the order's lock is held. A reference never
        // changes once recorded.
        $checkout = Checkout::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $facts->reference)
            ->first();

        if ($checkout === null) {
            return Applied::UnknownCheckout;
        }

        return ShopTransaction::run(function () use ($checkout, $facts, $message): Applied {
            [$order, $checkout] = $this->lock($checkout);
            $applied = $this->decide($order, $checkout, $facts);

            $message?->markApplied();

            return $applied;
        });
    }

    /**
     * The gateway was asked to close this checkout's page and confirmed
     * that it is closed and was not paid.
     *
     * @throws ShopBusy
     */
    public function closedAtGateway(Checkout $checkout): Applied
    {
        return ShopTransaction::run(function () use ($checkout): Applied {
            [$order, $checkout] = $this->lock($checkout);

            if ($checkout->state !== CheckoutState::Open || $order->payment_state !== PaymentState::Waiting) {
                return Applied::NoChange;
            }

            $this->giveUp($order, $checkout->markClosed());

            return Applied::Closed;
        });
    }

    /**
     * The gateway refused outright to make a payment page for this
     * checkout: none exists, and none can be paid.
     *
     * @param  RefusalCode  $why  The site's own code for it. The gateway's words are not stored.
     *
     * @throws ShopBusy
     */
    public function refusedAtGateway(Checkout $checkout, RefusalCode $why): Applied
    {
        return ShopTransaction::run(function () use ($checkout, $why): Applied {
            [$order, $checkout] = $this->lock($checkout);

            if ($checkout->state !== CheckoutState::Starting || $order->payment_state !== PaymentState::Waiting) {
                return Applied::NoChange;
            }

            $this->giveUp($order, $checkout->markFailed($why));

            return Applied::Closed;
        });
    }

    /**
     * A person in the studio ends a checkout that never got further than
     * "starting", and what it holds is given up: the one release that is
     * not on the gateway's word. Why that is safe, and when:
     *
     * - A "starting" checkout has no page address. The address comes only
     *   in the gateway's answer to this site, is recorded in the same
     *   step that makes the checkout "open", and a buyer is only ever
     *   sent to an address read from an open checkout
     *   (StartCheckout::advance()). So if a page was made at all, nobody
     *   was ever given its address: not the buyer, and not this site.
     *   The gateway does not send it to her either (the site asks for no
     *   emails about unfinished payments).
     * - It is only allowed once the page's closing time and the margin
     *   have passed. A page that did exist has by then closed by itself
     *   at the gateway, which was told that time when the page was asked
     *   for. So the piece is not given to someone else while a page that
     *   could still be paid may exist.
     * - The checkout becomes "ended", which is final: it can never become
     *   open (Checkout::markOpen() starts from "starting" only), so no
     *   later retry can offer a page for an order whose pieces are gone.
     * - What cannot be ruled out (a gateway that kept a page payable past
     *   its time, and an address that reached someone) is not passed over
     *   in silence: a payment for this order arriving later finds it
     *   closed and raises "a payment arrived for an order that was
     *   closed" (paid(), ReceiveMessage, Reconcile::order()), for a person
     *   to refund.
     *
     * @param  string  $why  The person's own reason, kept with the checkout.
     *
     * @throws ShopBusy
     */
    public function endedByStudio(Checkout $checkout, ?User $by, string $why): Applied
    {
        return ShopTransaction::run(function () use ($checkout, $by, $why): Applied {
            [$order, $checkout] = $this->lock($checkout);
            $margin = (int) config('shop.checkout.close_margin_minutes');

            if ($checkout->state !== CheckoutState::Starting || $order->payment_state !== PaymentState::Waiting
                || $checkout->closes_at->greaterThan(now()->subMinutes($margin))) {
                return Applied::NoChange;
            }

            $this->giveUp($order, $checkout->markEnded($by, $why));

            return Applied::Closed;
        });
    }

    private function decide(Order $order, Checkout $checkout, CheckoutFacts $facts): Applied
    {
        $wrong = $this->whatDoesNotAddUp($order, $facts);

        if ($wrong !== null && $this->closedAsGivenBack($order, $checkout)) {
            // Closed on these facts before. They are not said again, to
            // someone who may have settled the matter since; the one
            // thing that can still change is watched: the refunds.
            return $this->refundsOfAClosedOrder($order, $checkout, $facts);
        }

        if ($wrong !== null) {
            $applied = $this->attention($order, $wrong[0], $wrong[1]);

            return $this->takenAndGivenBack($facts) ? $this->closeAsGivenBack($order, $checkout, $facts, $applied) : $applied;
        }

        if ($facts->paymentReference !== null) {
            $checkout->notePayment($facts->paymentReference);
        }

        $applied = match (true) {
            $facts->paid => $this->paid($order, $checkout, $facts),
            $facts->status === CheckoutStatus::Expired => $this->closedUnpaid($order, $checkout),
            $facts->status === CheckoutStatus::Complete => $this->completeButUnpaid($order),
            default => Applied::NoChange,
        };

        if ($facts->refunds !== [] && $order->payment_state->wasPaid()) {
            $refunded = $this->refunds($order, $checkout, $facts);

            if ($applied === Applied::NoChange) {
                $applied = $refunded;
            }
        }

        // Said once: not again while it stands on the order, nor after a
        // person has dealt with it, although the gateway goes on saying it.
        if ($facts->disputed && $order->payment_state->wasPaid() && $order->attention_reason !== AttentionReason::Disputed) {
            $disputed = $this->attention($order, AttentionReason::Disputed, 'The payment provider says the buyer\'s bank disputes this '
                .'order\'s payment, or has taken it back. Nothing was changed on the order: what was sold stays sold. Answer the dispute '
                .'in the provider\'s dashboard.');

            if ($applied === Applied::NoChange) {
                $applied = $disputed;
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

        // What is stated is checked. A page nobody has paid may state less.
        $stated = fn (?int $cents): string => $cents === null ? 'no amount' : Money::cents($cents)->formatExact();

        if (($facts->subtotalCents !== null && $facts->subtotalCents !== $order->subtotal_cents)
            || ($facts->shippingCents !== null && $facts->shippingCents !== $order->shipping_cents)) {
            return [AttentionReason::AmountMismatch, sprintf(
                'The order is for %s plus %s shipping. The payment provider states %s plus %s shipping. '
                .'Nothing was marked paid and nothing the order holds was given up.',
                Money::cents($order->subtotal_cents)->formatExact(),
                Money::cents($order->shipping_cents)->formatExact(),
                $stated($facts->subtotalCents),
                $stated($facts->shippingCents),
            )];
        }

        if (! $facts->paid) {
            return null;
        }

        if ($facts->subtotalCents === null || $facts->shippingCents === null || $facts->taxCents === null || $facts->totalCents === null) {
            return [AttentionReason::AmountMismatch, 'The payment provider says this order was paid without saying how much '
                .'(the amount before tax, the shipping, the tax and the total). Nothing was marked paid and nothing the order holds was given up.'];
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
     * Whether the gateway says that money was taken on this page and that
     * all of it has since been given back, on a page that is finished
     * with: one that can never be paid again.
     */
    private function takenAndGivenBack(CheckoutFacts $facts): bool
    {
        // The most that may have been taken: what the payment says and
        // what the page says, whichever is more. Where the two disagree
        // the total is not stated (D-200) and the payment's own word is
        // what is left; where neither says, nothing is known to be back.
        $taken = $facts->mostTakenCents();

        return $facts->paid
            && $facts->status !== CheckoutStatus::Open
            && $taken !== null && $taken > 0
            && $facts->refundedCents() >= $taken;
    }

    /**
     * Whether this checkout is one that closeAsGivenBack() closed. Only
     * there are refunds kept for an order that was never paid, so that is
     * the mark: a page that merely ran out, and is then said to be paid,
     * has none and is brought to a person as before.
     */
    private function closedAsGivenBack(Order $order, Checkout $checkout): bool
    {
        return $checkout->state === CheckoutState::Closed
            && $order->payment_state === PaymentState::NotCompleted
            && Refund::query()->where('order_id', $order->id)->where('gateway', $checkout->gateway)->exists();
    }

    /**
     * The refunds of a payment that was never applied, as the gateway
     * lists them now, kept with the order so that its history can say
     * what was given back. Nothing else on the order is touched: it is
     * not paid and so never "refunded", and nothing is held again.
     *
     * A refund that went through and that the gateway now says did not:
     * the order was closed and what it held was let go on the gateway's
     * word that the money was back, and it is not. That is brought to a
     * person, once for each time a refund turns.
     */
    private function refundsOfAClosedOrder(Order $order, Checkout $checkout, CheckoutFacts $facts): Applied
    {
        $undone = false;

        foreach ($facts->refunds as $stated) {
            $refund = Refund::query()->where('gateway', $checkout->gateway)->where('gateway_reference', $stated->reference)->first();

            if ($refund !== null && $refund->order_id !== $order->id) {
                continue;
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

                continue;
            }

            if ($this->refundMayBecome($refund, $stated)) {
                $undone = $undone || $refund->state === RefundState::Succeeded;
                $refund->forceFill([
                    'state' => $stated->state,
                    'amount_cents' => $stated->amountCents,
                    'refunded_at' => $stated->state === RefundState::Succeeded ? now() : $refund->refunded_at,
                ])->save();
            }
        }

        if ($undone) {
            return $this->attention($order, AttentionReason::RefundNotGivenBack, 'The payment provider now says a refund of this order\'s '
                .'payment did not go through after all, after saying it had. The order was closed, and what it held was let go, when the '
                .'provider said everything was returned; that stays as it is. The buyer may still be owed money: check the payment in the '
                .'provider\'s dashboard and refund it there again.');
        }

        // Not "refunded": that is said of orders that were paid.
        return Applied::NoChange;
    }

    /**
     * A payment that did not add up, and so was never applied, has been
     * given back in full: the way a mismatched payment ends. The person
     * who was told of it refunded it in the provider's dashboard, and the
     * gateway now says so.
     *
     * The order's checkout is closed and what it holds is given up, as
     * for a page that closed unpaid, and on the same ground: the
     * gateway's own word that this page is finished with and that no
     * money is held on it. Nothing is ever marked paid here. The order
     * still says that it needs attention until a person says what was
     * done; the payment's reference is kept with the checkout, which is
     * how the order's history tells this ending from a page that simply
     * ran out.
     *
     * An order that is no longer waiting, or whose checkout is no longer
     * open, is left exactly as it is.
     */
    private function closeAsGivenBack(Order $order, Checkout $checkout, CheckoutFacts $facts, Applied $otherwise): Applied
    {
        if ($checkout->state !== CheckoutState::Open || $order->payment_state !== PaymentState::Waiting) {
            return $otherwise;
        }

        if ($facts->paymentReference !== null) {
            $checkout->notePayment($facts->paymentReference);
        }

        $this->giveUp($order, $checkout->markClosed());
        $this->refundsOfAClosedOrder($order, $checkout, $facts);

        return Applied::Closed;
    }

    private function paid(Order $order, Checkout $checkout, CheckoutFacts $facts): Applied
    {
        if ($order->payment_state->wasPaid()) {
            // Applied before. Only what an earlier application could not
            // know is added: the buyer's details, if it had none.
            $this->recordBuyer($order, $facts->customer, onlyIfEmpty: true);

            return Applied::NoChange;
        }

        $holds = $this->holds($order);
        $stillHeld = $holds->every(fn (Reservation $hold): bool => $hold->state === ReservationState::Held);

        if ($order->payment_state !== PaymentState::Waiting || $checkout->state !== CheckoutState::Open || ! $stillHeld) {
            return $this->attention($order, AttentionReason::PaidAfterClosed, 'The payment provider says this order was paid after its '
                .'payment page had been closed and what it held had been given up. It was not marked paid, and nothing was held again: '
                .'what it held may have been sold to someone else since. The buyer may need a refund.');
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
            'tax_cents' => (int) $facts->taxCents,
            'total_cents' => $order->subtotal_cents + $order->shipping_cents + (int) $facts->taxCents,
        ])->save();
        $this->recordBuyer($order, $facts->customer, onlyIfEmpty: false);

        OrderItem::query()->where('order_id', $order->id)
            ->whereNull('declined_at')
            ->where('sending_state', SendingState::NotYet)
            ->update(['sending_state' => SendingState::ToSend, 'updated_at' => now()]);

        Announcements::record($order->id, AnnouncementKind::Paid);
        $this->payTheQuote($order);

        return Applied::Paid;
    }

    /**
     * An order made from a quote was paid: so is the quote (plan section
     * 9), in the same transaction. The quote's row is the last thing
     * locked.
     *
     * - The quote was open ("sent"): paid, and nothing more to say. That
     *   includes a payment that completes on a page opened before the
     *   quote's date passed: the buyer paid what she was offered, in the
     *   half hour her payment page stayed open. A quote that has such a
     *   page open is not marked as run out until the page is closed
     *   (App\Shop\Requests\Quotes::sweep()).
     * - The quote was being withdrawn or replaced, and the buyer paid
     *   before her payment page could be closed: the payment stands on
     *   the terms she saw, the quote is paid, and a person decides what
     *   follows (needs attention).
     * - The quote was over already (which the order of things above does
     *   not allow, so something else went wrong): the same, and a person
     *   decides.
     */
    private function payTheQuote(Order $order): void
    {
        if ($order->quote_id === null) {
            return;
        }

        $quote = Quote::query()->whereKey($order->quote_id)->lockForUpdate()->first();

        if ($quote === null || $quote->state === QuoteState::Paid) {
            return;
        }

        $was = $quote->state;

        if ($quote->markPaid() && $was === QuoteState::Sent) {
            return;
        }

        $this->attention($order, AttentionReason::QuoteWithdrawn, $was === QuoteState::BeingWithdrawn
            ? 'The buyer paid this order while its quote was being withdrawn or replaced, before the payment page could be closed. '
                .'The order is marked paid, because the money was taken, on the terms the buyer saw. '
                .'Decide whether to make the piece or to refund the buyer.'
            : 'This order was paid, but its quote was no longer open when the payment arrived ('.mb_strtolower($was->label()).'). '
                .'The order is marked paid, because the money was taken. Decide whether to make the piece or to refund the buyer.');
    }

    /**
     * The gateway says the page is closed and was not paid.
     */
    private function closedUnpaid(Order $order, Checkout $checkout): Applied
    {
        // Paid stays paid, whatever a late "expired" says; closed stays closed.
        if ($checkout->state !== CheckoutState::Open || $order->payment_state !== PaymentState::Waiting) {
            return Applied::NoChange;
        }

        $this->giveUp($order, $checkout->markClosed());

        return Applied::Closed;
    }

    /**
     * The page was gone through to its end and the money has not been
     * taken (a way of paying that settles later, or one that failed). The
     * holds are kept; a person looks.
     */
    private function completeButUnpaid(Order $order): Applied
    {
        if ($order->payment_state !== PaymentState::Waiting) {
            return Applied::NoChange;
        }

        return $this->attention($order, AttentionReason::PaymentIncomplete, 'The buyer finished the payment page, but the payment provider '
            .'says the money has not been taken. The order was not marked paid; what it holds is kept until this is settled.');
    }

    /**
     * Refunds as the gateway lists them: each recorded once, by its
     * reference. Nothing here touches a reservation or a piece.
     */
    private function refunds(Order $order, Checkout $checkout, CheckoutFacts $facts): Applied
    {
        $wentThrough = false;
        $changed = false;

        foreach ($facts->refunds as $stated) {
            $refund = Refund::query()->where('gateway', $checkout->gateway)->where('gateway_reference', $stated->reference)->first();

            if ($refund !== null && $refund->order_id !== $order->id) {
                return $this->attention($order, AttentionReason::WrongOrder, 'The payment provider lists a refund for this order that '
                    .'the site has recorded for a different order. Nothing was changed.');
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
                        .'through after all, after saying it had. The order still shows it as refunded; check it with the provider.');
                }
            }
        }

        $refunded = $order->refundedCents();

        if ($refunded > 0) {
            $refunded >= $order->total_cents ? $order->markRefunded() : $order->markPartlyRefunded();
        }

        if ($wentThrough) {
            Announcements::record($order->id, AnnouncementKind::Refunded, ['in_full' => $order->payment_state === PaymentState::Refunded]);
        }

        return $changed ? Applied::Refunded : Applied::NoChange;
    }

    /**
     * A refund's state only moves on: from "on its way" to anything else,
     * and from "went through" to "did not" or "cancelled" (a provider can
     * take one back, and with Stripe a card refund that shows as gone
     * through can still be cancelled in its dashboard for a short while).
     * Facts fetched a moment before a newer change was applied can
     * therefore never put it back.
     */
    private function refundMayBecome(Refund $refund, RefundFact $stated): bool
    {
        if ($refund->state === $stated->state) {
            return false;
        }

        return $refund->state === RefundState::Pending
            || ($refund->state === RefundState::Succeeded && in_array($stated->state, [RefundState::Failed, RefundState::Cancelled], true));
    }

    /**
     * Give up what an unpaid order holds, its checkout being known closed.
     *
     * @param  bool  $marked  Whether the checkout's own change was made by the caller just now.
     */
    private function giveUp(Order $order, bool $marked): void
    {
        if (! $marked) {
            throw new LogicException('A checkout read under its order\'s lock could not be closed.');
        }

        foreach ($this->holds($order) as $hold) {
            if ($hold->release() && $hold->artwork_id !== null) {
                PieceAvailability::released($hold->artwork_id);
            }
        }

        if (! $order->markNotCompleted()) {
            throw new LogicException('An order that was waiting, under its lock, could not be marked not completed.');
        }

        Announcements::record($order->id, AnnouncementKind::NotCompleted);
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

    private function attention(Order $order, AttentionReason $reason, string $note): Applied
    {
        if ($order->raiseAttention($reason, $note)) {
            Announcements::record($order->id, AnnouncementKind::NeedsAttention, ['reason' => $reason->value]);
        }

        return Applied::NeedsAttention;
    }

    /**
     * The checkout's order, locked until the transaction ends, and then
     * the checkout: both read under their locks, so both as they are now
     * whatever the transaction read before.
     *
     * @return array{0: Order, 1: Checkout}
     */
    private function lock(Checkout $checkout): array
    {
        $order = Order::query()->whereKey($checkout->order_id)->lockForUpdate()->firstOrFail();

        return [$order, Checkout::query()->whereKey($checkout->id)->lockForUpdate()->firstOrFail()];
    }

    /**
     * What the order holds, about to be changed: after the order (locked
     * already), the pieces of its originals, then its print sizes, then
     * the holds themselves, each kind in the order of its numbers and
     * each read under its lock (App\Shop\ShopTransaction).
     *
     * Which pieces and sizes those are never changes once the order is
     * written, so that is learnt with a plain read; the holds' states are
     * what the locking read is for.
     *
     * @return Collection<int, Reservation>
     */
    private function holds(Order $order): Collection
    {
        $of = Reservation::query()->where('order_id', $order->id)->toBase()->get(['artwork_id', 'print_option_id']);
        $pieces = $of->pluck('artwork_id')->filter()->map(intval(...))->unique()->sort()->values()->all();
        $sizes = $of->pluck('print_option_id')->filter()->map(intval(...))->unique()->sort()->values()->all();

        if ($pieces !== []) {
            Artwork::withTrashed()->whereKey($pieces)->orderBy('id')->lockForUpdate()->toBase()->get(['id']);
        }

        if ($sizes !== []) {
            PrintOption::query()->whereKey($sizes)->orderBy('id')->lockForUpdate()->toBase()->get(['id']);
        }

        $holds = Reservation::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();

        // A plain read inside somebody else's older transaction could have
        // missed a hold; then its piece or size was not locked first.
        foreach ($holds as $hold) {
            if (($hold->artwork_id !== null && ! in_array($hold->artwork_id, $pieces, true))
                || ($hold->print_option_id !== null && ! in_array($hold->print_option_id, $sizes, true))) {
                throw new ShopBusy;
            }
        }

        return $holds;
    }
}
