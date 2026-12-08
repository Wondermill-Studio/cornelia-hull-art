<?php

namespace App\Shop\Checkout;

use App\Enums\AttentionReason;
use App\Enums\CheckoutState;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Payments\CheckoutFacts;
use App\Payments\Exceptions\CheckoutNotFound;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\GatewayEvent;
use App\Payments\GatewayEventKind;
use App\Payments\Gateways;
use App\Payments\PaymentGateway;
use App\Shop\Announcements;
use App\Shop\ShopBusy;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Takes a message from the gateway whose signature has been checked:
 * stores it, and applies it (plan section 6, "The webhook").
 *
 * - A message is stored first (payment_events), and is finished only when
 *   it is marked applied, which ApplyPayment does in the same transaction
 *   as the message's effects.
 * - One that is stored and not applied is applied now, whether this is
 *   its first delivery or its tenth: a known identifier is never a reason
 *   to pass it over. Only one that is stored and applied is left alone.
 * - If it cannot be applied, it stays stored and unapplied and the caller
 *   is told (false), so that the gateway is asked to send it again; the
 *   reconciliation run takes it up as well (settle()).
 *
 * **What is applied is never the message's own contents.** A message says
 * that something happened to a checkout; by the time it arrives, late,
 * twice or after a newer one, what it states may be old. So the gateway
 * is asked for that checkout's facts as they are now, and those are what
 * ApplyPayment is given. Three things follow:
 *
 * - the order messages arrive in does not matter: each one brings the
 *   order to where the gateway says it stands today;
 * - a stored message needs nothing in it to be believed later, and keeps
 *   nothing about the buyer; her details come with the fresh facts;
 * - a message that cannot be checked against the gateway (it cannot be
 *   reached) is not applied on its own word. It waits.
 *
 * The cost is one question to the gateway for each message.
 *
 * A message names a checkout, or (a refund's, a dispute's) only the
 * payment: the checkout is then found by the payment's reference, which
 * was recorded when it was paid, or the gateway is asked by the payment.
 *
 * A message about a reference the gateway itself says it does not know
 * is finished: there is nothing to apply, and sending it again would
 * change nothing (App\Payments\Exceptions\CheckoutNotFound).
 *
 * One that keeps failing is tried less and less often by the
 * reconciliation run (PaymentEvent::noteFailure()) and, after
 * `shop.reconcile.message_attention_attempts` failures, brought to the
 * studio's attention on its order, or to the log if its order cannot be
 * told.
 *
 * What follows a message's effects (emails) is not part of applying it:
 * a failure there is the announcement's own (App\Shop\Announcements) and
 * never makes a message that was applied look unapplied.
 */
final class ReceiveMessage
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly ApplyPayment $payments,
        private readonly StartCheckout $start,
    ) {}

    /**
     * @param  PaymentGateway  $gateway  The gateway that verified the message.
     * @return bool Whether the message is finished. False: it is stored, and to be sent or taken up again.
     */
    public function receive(PaymentGateway $gateway, GatewayEvent $event): bool
    {
        $message = PaymentEvent::keep($gateway->name(), $event);

        return $message->isApplied() || $this->settle($message);
    }

    /**
     * Apply a stored message that has not been applied. Never throws,
     * whatever fails, the noting of the failure included: a failure is
     * noted on the message, in words that say nothing of a buyer, and
     * answered false.
     */
    public function settle(PaymentEvent $message): bool
    {
        try {
            try {
                $unsettled = $this->apply($message);
            } catch (GatewayUnreachable|GatewayNotAvailable) {
                $unsettled = 'The payment provider could not be asked about it.';
            } catch (ShopBusy) {
                $unsettled = 'The shop was busy with the same order at that moment.';
            } catch (Throwable $error) {
                // Not the error's own words: a database error quotes the values
                // it was given, and those can be a buyer's name and address.
                $unsettled = 'The site failed while applying it ('.class_basename($error).').';
                Log::error('A message from the payment gateway could not be applied.', [
                    'message' => $message->event_id,
                    'error' => $error::class,
                    'at' => basename($error->getFile()).':'.$error->getLine(),
                ]);
            }

            if ($unsettled === null) {
                return true;
            }

            $message->noteFailure($unsettled);

            if ($message->attempts === 1 || $message->attempts % 60 === 0) {
                Log::warning('A message from the payment gateway is stored and not yet applied.', [
                    'message' => $message->event_id,
                    'kind' => $message->kind->value,
                    'attempts' => $message->attempts,
                    'why' => $unsettled,
                ]);
            }

            if ($message->attempts === max(1, (int) config('shop.reconcile.message_attention_attempts'))) {
                $this->bringToAttention($message);
            }
        } catch (Throwable $error) {
            try {
                Log::error('A failure to apply a message from the payment gateway could not be noted.', ['error' => $error::class]);
            } catch (Throwable) {
                // Nothing left to tell it to. The message is still stored and unapplied.
            }
        }

        return false;
    }

    /**
     * @return string|null Why it could not be finished, or null when it is.
     */
    private function apply(PaymentEvent $message): ?string
    {
        if ($message->isApplied()) {
            return null;
        }

        // Nothing the shop acts on. Finished by being noted.
        if ($message->kind === GatewayEventKind::Other || ($message->reference === null && $message->payment_reference === null)) {
            $message->markApplied();

            return null;
        }

        try {
            $facts = $this->factsFor($message);
        } catch (CheckoutNotFound) {
            Log::notice('A message from the payment gateway was about a payment page the gateway itself does not know.', [
                'message' => $message->event_id,
                'kind' => $message->kind->value,
            ]);
            $message->markApplied();

            return null;
        }

        $applied = $this->payments->apply($message->gateway, $facts, $message);

        if ($applied->isSettled()) {
            return null;
        }

        // No checkout has that reference. It may be a page that was made
        // and never recorded (plan section 5): if the order the facts name
        // has a checkout still "starting", asking again with its key
        // recovers the reference, and then the facts can be applied.
        $order = Order::query()->where('number', $facts->orderReference)->first();
        $own = $order === null ? null : Checkout::query()->where('order_id', $order->id)
            ->where('gateway', $message->gateway)->whereIn('state', [CheckoutState::Starting, CheckoutState::Ended])
            ->orderByDesc('id')->first();

        if ($order !== null && $own !== null) {
            if ($own->state === CheckoutState::Starting && $this->start->open($order, $own) === Opening::Unknown) {
                return 'It is about a payment page the site has not yet been able to recover.';
            }

            // One the studio ended: if this is its page after all, its
            // reference is kept, and a payment is "paid after closed".
            if ($own->state === CheckoutState::Ended) {
                $this->start->lookForPageOfEnded($order, $own);
            }

            if ($this->payments->apply($message->gateway, $facts, $message)->isSettled()) {
                return null;
            }
        }

        // Not a page of this site's making, as far as it can tell: there
        // is nothing to apply and nothing sending it again would change.
        // If money was taken in the name of one of its orders, a person
        // must look.
        if ($order !== null && $facts->paid) {
            $ended = $own !== null && $own->state === CheckoutState::Ended;

            Announcements::attention(
                $order,
                $ended ? AttentionReason::PaidAfterClosed : AttentionReason::WrongOrder,
                $ended
                    ? 'The payment provider reports a payment that names this order, whose unpaid checkout was ended by hand in the studio. '
                        .'It was not marked paid and nothing was held again: what it held may have been sold to someone else since. The buyer may need a refund.'
                    : 'The payment provider reports a payment that names this order, made on a payment page the site has no record of. '
                        .'Nothing was marked paid and nothing the order holds was changed. Look for the payment in the provider\'s dashboard.',
            );
        }

        Log::notice('A message from the payment gateway was about a payment page this site has no record of.', [
            'message' => $message->event_id,
            'kind' => $message->kind->value,
            'paid' => $facts->paid,
        ]);
        $message->markApplied();

        return null;
    }

    /**
     * The gateway's facts, as they are now, for whatever the message
     * names: the checkout, or the payment.
     *
     * @throws GatewayUnreachable
     * @throws GatewayNotAvailable
     * @throws CheckoutNotFound
     */
    private function factsFor(PaymentEvent $message): CheckoutFacts
    {
        $gateway = $this->gateways->named($message->gateway);

        if ($message->reference !== null) {
            return $gateway->facts($message->reference);
        }

        $known = Checkout::query()->where('gateway', $message->gateway)
            ->where('payment_reference', $message->payment_reference)->value('gateway_reference');

        return is_string($known) ? $gateway->facts($known) : $gateway->factsByPayment((string) $message->payment_reference);
    }

    /**
     * A message has failed again and again: a person is told, on the
     * order it is about if that can be told from what the site has, and
     * otherwise in the log, which says nothing of a buyer.
     */
    private function bringToAttention(PaymentEvent $message): void
    {
        $checkout = Checkout::query()->where('gateway', $message->gateway)
            ->where(fn ($named) => $named
                ->when($message->reference !== null, fn ($by) => $by->orWhere('gateway_reference', $message->reference))
                ->when($message->payment_reference !== null, fn ($by) => $by->orWhere('payment_reference', $message->payment_reference)))
            ->first();
        $number = $message->payload['order_reference'] ?? null;
        $order = $checkout !== null
            ? Order::query()->whereKey($checkout->order_id)->first()
            : (is_string($number) ? Order::query()->where('number', $number)->first() : null);

        if ($order === null) {
            Log::warning('A message from the payment gateway keeps failing to apply, and the order it is about cannot be told.', [
                'message' => $message->event_id,
                'kind' => $message->kind->value,
                'attempts' => $message->attempts,
                'why' => $message->last_error,
            ]);

            return;
        }

        Announcements::attention($order, AttentionReason::MessageNotApplied, 'A message from the payment provider about this order ('
            .$message->kind->value.') has failed to apply '.$message->attempts.' times. The last reason: '.$message->last_error
            .' The site keeps trying, less and less often. Check the payment in the provider\'s dashboard.');
    }
}
