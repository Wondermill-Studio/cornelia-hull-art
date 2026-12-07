<?php

namespace App\Shop\Checkout;

use App\Enums\AttentionReason;
use App\Enums\CheckoutState;
use App\Events\Shop\OrderNeedsAttention;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\GatewayEvent;
use App\Payments\GatewayEventKind;
use App\Payments\Gateways;
use App\Payments\PaymentGateway;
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
     * Apply a stored message that has not been applied. Never throws: a
     * failure is noted on the message, in words that say nothing of a
     * buyer, and answered false.
     */
    public function settle(PaymentEvent $message): bool
    {
        try {
            $unsettled = $this->apply($message);
        } catch (GatewayUnreachable|GatewayNotAvailable) {
            $unsettled = 'The payment provider could not be asked about it.';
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
        if ($message->kind === GatewayEventKind::Other || $message->reference === null) {
            $message->markApplied();

            return null;
        }

        $facts = $this->gateways->named($message->gateway)->facts($message->reference);
        $applied = $this->payments->apply($message->gateway, $facts, $message);

        if ($applied->isSettled()) {
            return null;
        }

        // No checkout has that reference. It may be a page that was made
        // and never recorded (plan section 5): if the order the facts name
        // has a checkout still "starting", asking again with its key
        // recovers the reference, and then the facts can be applied.
        $order = Order::query()->where('number', $facts->orderReference)->first();
        $starting = $order === null ? null : Checkout::query()->where('order_id', $order->id)
            ->where('gateway', $message->gateway)->where('state', CheckoutState::Starting)->first();

        if ($order !== null && $starting !== null) {
            if ($this->start->open($order, $starting) === Opening::Unknown) {
                return 'It is about a payment page the site has not yet been able to recover.';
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
            $raised = $order->raiseAttention(AttentionReason::WrongOrder, 'The payment provider reports a payment that names this order, '
                .'made on a payment page the site has no record of. Nothing was marked paid and nothing the order holds was changed. '
                .'Look for the payment in the provider\'s dashboard.');

            if ($raised) {
                event(new OrderNeedsAttention($order->id, AttentionReason::WrongOrder));
            }
        }

        Log::notice('A message from the payment gateway was about a payment page this site has no record of.', [
            'message' => $message->event_id,
            'kind' => $message->kind->value,
            'paid' => $facts->paid,
        ]);
        $message->markApplied();

        return null;
    }
}
