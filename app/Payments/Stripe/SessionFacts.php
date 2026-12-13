<?php

namespace App\Payments\Stripe;

use App\Enums\RefundState;
use App\Payments\CheckoutFacts;
use App\Payments\CheckoutStatus;
use App\Payments\CustomerFacts;
use App\Payments\RefundFact;

/**
 * Turns a Checkout Session as Stripe states it into the shop's
 * CheckoutFacts. Everything here is from the object's documentation
 * (https://docs.stripe.com/api/checkout/sessions/object, with the
 * PaymentIntent, Charge and Refund objects beside it; read 8 December
 * 2026, API version 2026-11-18.endive). **None of it has been seen from a
 * real Stripe account yet** (docs/stripe.md).
 *
 * | The shop's fact | Stripe's field, and what its documentation says |
 * | --- | --- |
 * | reference | `id` |
 * | order's number | `client_reference_id`, and `metadata.order` must not contradict it |
 * | status | `status`: `open` "still in progress. Payment processing has not started"; `complete` "Payment processing may still be in progress"; `expired` "No further processing will occur" |
 * | paid | `payment_status` is `paid` ("the payment funds are available in your account"), or the session's PaymentIntent has `status` `succeeded`. `unpaid` and `no_payment_required` are not paid |
 * | amount before tax | `amount_subtotal` ("total of all items before discounts or taxes are applied") |
 * | shipping | `shipping_cost.amount_subtotal` ("total shipping cost before any discounts or taxes are applied") |
 * | tax | `total_details.amount_tax` ("the sum of all the tax amounts"; https://docs.stripe.com/tax/checkout/page says to read the tax from here) |
 * | total | `amount_total` ("total of all items after discounts and taxes are applied"); not stated if a succeeded PaymentIntent's `amount` is another |
 * | currency | `currency`; "XXX" (no currency) if a succeeded PaymentIntent's `currency` is another |
 * | payment's reference | `payment_intent` (its id) |
 * | disputed | the PaymentIntent's `latest_charge.disputed` |
 * | refunds | every Refund of the PaymentIntent (`GET /v1/refunds?payment_intent=`), each with `id`, `amount`, `status` |
 * | buyer | `customer_details.email` and `.name`; `collected_information.shipping_details` (`name`, `address`), once the page is complete |
 *
 * **An amount that is missing, null, negative or not a whole number is
 * "not stated"** (null), never zero: the shop refuses to mark an order
 * paid on facts that do not state every amount, and checks that the total
 * is the sum of its parts, which also catches a discount, a total that
 * includes something the site did not ask for, and tax that was meant to
 * be added on top and was not (App\Shop\Checkout\ApplyPayment).
 *
 * **A session with no currency, no status the site knows, or no
 * identifier cannot be read at all**, and is nobody's facts (null).
 *
 * **Complete and not paid.** With cards, the only way of paying the site
 * asks for, a session completes paid. If one is nonetheless complete and
 * unpaid, it is stated as it is ("complete", not paid: the order's hold is
 * kept and a person is told) for as long as its payment could still
 * arrive. It is stated as closed and unpaid only when all of this holds:
 * the PaymentIntent was read with it and is `canceled`, or is back at
 * `requires_payment_method` with a `last_payment_error` (a delayed payment
 * that failed, `checkout.session.async_payment_failed`); and the page's own
 * closing time (`expires_at`) has passed. A complete session takes no
 * further payment, so that is the end of it. This rule is the site's own
 * reading of the documentation and is to be checked in test mode.
 *
 * **Expired and yet being paid.** Stripe says this cannot be. If a session
 * says `expired` while its PaymentIntent is `processing` or
 * `requires_capture`, it is stated as complete and unpaid, so that nothing
 * is released; and if the PaymentIntent has `succeeded`, as paid on a page
 * that was not completed, which the shop brings to a person.
 */
final class SessionFacts
{
    /** ISO 4217's code for "no currency": stated when the page and its payment name different ones. */
    public const NO_CURRENCY = 'XXX';

    /**
     * @param  array<array-key, mixed>  $session
     * @param  list<array<array-key, mixed>>  $refunds  Refund objects, as listed.
     * @param  bool  $withBuyer  False for what a message states: nothing of the buyer's is read from one.
     */
    public static function read(array $session, array $refunds, int $now, bool $withBuyer = true): ?CheckoutFacts
    {
        $id = Redact::id($session['id'] ?? null);
        $status = is_string($session['status'] ?? null) ? CheckoutStatus::tryFrom($session['status']) : null;
        $currency = $session['currency'] ?? null;

        if (($session['object'] ?? null) !== 'checkout.session' || $id === null || $status === null || ! is_string($currency) || $currency === '') {
            return null;
        }

        $intent = self::intent($session);
        $intentStatus = is_string($intent['status'] ?? null) ? $intent['status'] : null;
        $charge = is_array($intent['latest_charge'] ?? null) ? $intent['latest_charge'] : null;
        $paid = ($session['payment_status'] ?? null) === 'paid' || $intentStatus === 'succeeded';
        $total = self::amount($session['amount_total'] ?? null);

        // What the payment itself says it was for must be what the page
        // says. Where the two disagree neither is believed: the total is
        // "not stated", and the currency is "XXX", which ISO 4217 keeps for
        // "no currency" and no order is in, so the shop finds that it does
        // not add up and brings it to a person.
        if ($intentStatus === 'succeeded') {
            if (array_key_exists('amount', $intent) && self::amount($intent['amount']) !== $total) {
                $total = null;
            }

            if (array_key_exists('currency', $intent) && (! is_string($intent['currency']) || strtolower($intent['currency']) !== strtolower($currency))) {
                $currency = self::NO_CURRENCY;
            }
        }

        if (! $paid && $status === CheckoutStatus::Expired && in_array($intentStatus, ['processing', 'requires_capture'], true)) {
            $status = CheckoutStatus::Complete;
        }

        if (! $paid && $status === CheckoutStatus::Complete && self::endedUnpaid($session, $intent, $now)) {
            $status = CheckoutStatus::Expired;
        }

        $shipping = is_array($session['shipping_cost'] ?? null) ? self::amount($session['shipping_cost']['amount_subtotal'] ?? null) : null;
        $tax = is_array($session['total_details'] ?? null) ? self::amount($session['total_details']['amount_tax'] ?? null) : null;

        return new CheckoutFacts(
            reference: $id,
            status: $status,
            paid: $paid,
            subtotalCents: self::amount($session['amount_subtotal'] ?? null),
            shippingCents: $shipping,
            taxCents: $tax,
            totalCents: $total,
            currency: strtoupper($currency),
            orderReference: self::orderReference($session),
            refunds: self::refunds($refunds),
            customer: $withBuyer && $session['status'] === 'complete' ? self::customer($session) : null,
            paymentReference: self::intentId($session),
            disputed: ($charge['disputed'] ?? null) === true,
            // What the payment itself took, whatever the page says.
            takenCents: $intentStatus === 'succeeded' ? self::amount($intent['amount_received'] ?? $intent['amount'] ?? null) : null,
        );
    }

    /**
     * The PaymentIntent's id of a session (or of a refund, a charge or a
     * dispute: each names it by `payment_intent`), whether it came as an
     * id or as the object.
     *
     * @param  array<array-key, mixed>  $session
     */
    public static function intentId(array $session): ?string
    {
        $intent = $session['payment_intent'] ?? null;

        return Redact::id(is_array($intent) ? ($intent['id'] ?? null) : $intent);
    }

    /**
     * The order a session says it is for: `client_reference_id`, which
     * `metadata.order` must not contradict. Empty when it names none, or
     * two: that is no order of the site's.
     *
     * @param  array<array-key, mixed>  $session
     */
    public static function orderReference(array $session): string
    {
        $named = is_string($session['client_reference_id'] ?? null) ? $session['client_reference_id'] : '';
        $metadata = is_array($session['metadata'] ?? null) ? $session['metadata'] : [];
        $also = is_string($metadata['order'] ?? null) ? $metadata['order'] : '';

        if ($named !== '' && $also !== '' && $named !== $also) {
            return '';
        }

        return $named !== '' ? $named : $also;
    }

    /**
     * @param  array<array-key, mixed>  $session
     * @return array<array-key, mixed>
     */
    private static function intent(array $session): array
    {
        return is_array($session['payment_intent'] ?? null) ? $session['payment_intent'] : [];
    }

    /**
     * @param  array<array-key, mixed>  $session
     * @param  array<array-key, mixed>  $intent
     */
    private static function endedUnpaid(array $session, array $intent, int $now): bool
    {
        $status = $intent['status'] ?? null;
        $failed = $status === 'canceled' || ($status === 'requires_payment_method' && is_array($intent['last_payment_error'] ?? null));
        $closesAt = $session['expires_at'] ?? null;

        return $failed && is_int($closesAt) && $closesAt <= $now;
    }

    private static function amount(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    /**
     * Refunds as the shop counts them. Stripe's statuses
     * (https://docs.stripe.com/api/refunds/object: "`pending`,
     * `requires_action`, `succeeded`, `failed`, or `canceled`"): only
     * `succeeded` counts as money given back. A status the site does not
     * know is "on its way", which counts for nothing.
     *
     * @param  list<array<array-key, mixed>>  $refunds
     * @return list<RefundFact>
     */
    private static function refunds(array $refunds): array
    {
        $stated = [];

        foreach ($refunds as $refund) {
            $id = Redact::id($refund['id'] ?? null);
            $amount = self::amount($refund['amount'] ?? null);

            if ($id === null || $amount === null) {
                continue;
            }

            $stated[] = new RefundFact($id, $amount, match ($refund['status'] ?? null) {
                'succeeded' => RefundState::Succeeded,
                'failed' => RefundState::Failed,
                'canceled' => RefundState::Cancelled,
                default => RefundState::Pending,
            });
        }

        return $stated;
    }

    /**
     * @param  array<array-key, mixed>  $session
     */
    private static function customer(array $session): CustomerFacts
    {
        $details = is_array($session['customer_details'] ?? null) ? $session['customer_details'] : [];
        $collected = is_array($session['collected_information'] ?? null) ? $session['collected_information'] : [];
        // Where the page put the address in this version; `shipping_details`
        // on the session itself is where older versions had it.
        $shipping = is_array($collected['shipping_details'] ?? null) ? $collected['shipping_details']
            : (is_array($session['shipping_details'] ?? null) ? $session['shipping_details'] : []);
        $address = is_array($shipping['address'] ?? null) ? $shipping['address'] : [];
        $text = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? $value : null;

        return new CustomerFacts(
            email: $text($details['email'] ?? null),
            name: $text($details['name'] ?? null),
            shippingName: $text($shipping['name'] ?? null),
            line1: $text($address['line1'] ?? null),
            line2: $text($address['line2'] ?? null),
            city: $text($address['city'] ?? null),
            state: $text($address['state'] ?? null),
            postalCode: $text($address['postal_code'] ?? null),
            country: $text($address['country'] ?? null),
        );
    }
}
