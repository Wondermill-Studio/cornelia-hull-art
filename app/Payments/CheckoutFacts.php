<?php

namespace App\Payments;

use App\Enums\RefundState;

/**
 * The facts of one checkout as the provider states them, from facts() or
 * inside a verified message (plan section 6). The one thing the shop
 * applies to an order, wherever it came from.
 *
 * Amounts are whole cents. `subtotalCents` is the lines before shipping
 * and tax; with `shippingCents` it is what the site checks against the
 * order. `taxCents` is what the provider charged, recorded as it says.
 *
 * An amount is null when the provider does not state it, which it may not
 * for a page that is still open or closed unpaid (shipping and tax are
 * settled on the page). The site checks what is stated. For a page that
 * was paid every amount must be stated: facts that say "paid" without
 * saying how much are not applied (App\Shop\Checkout\ApplyPayment).
 *
 * `takenCents` is another thing: what the payment itself says was taken,
 * whatever the page says the order came to. It is never checked against
 * the order and never makes an order paid. It answers one question only:
 * for a payment that did not add up, whether all of it has been given
 * back (ApplyPayment::takenAndGivenBack()). Where the page and the
 * payment disagree, the total is "not stated" and this still is.
 */
final readonly class CheckoutFacts
{
    /**
     * @param  string  $reference  The provider's reference for the checkout.
     * @param  bool  $paid  The money was taken. Never inferred from the status.
     * @param  string  $orderReference  The order number the page was made for.
     * @param  list<RefundFact>  $refunds  Every refund of this payment so far.
     * @param  CustomerFacts|null  $customer  Present once the page was completed. Not kept in stored messages.
     * @param  string|null  $paymentReference  The provider's reference for the payment itself, once there is one. Refunds and disputes name it.
     * @param  bool  $disputed  The buyer's bank disputes the payment or has taken it back.
     * @param  int|null  $takenCents  What the payment itself says was taken; null when it does not say.
     */
    public function __construct(
        public string $reference,
        public CheckoutStatus $status,
        public bool $paid,
        public ?int $subtotalCents,
        public ?int $shippingCents,
        public ?int $taxCents,
        public ?int $totalCents,
        public string $currency,
        public string $orderReference,
        public array $refunds = [],
        public ?CustomerFacts $customer = null,
        public ?string $paymentReference = null,
        public bool $disputed = false,
        public ?int $takenCents = null,
    ) {}

    /** Whether every amount is stated, as it must be for a payment. */
    public function statesEveryAmount(): bool
    {
        return $this->subtotalCents !== null && $this->shippingCents !== null && $this->taxCents !== null && $this->totalCents !== null;
    }

    /**
     * The most that may have been taken: the greater of what the payment
     * says and what the page says. Null when neither says, and then
     * nothing can be known to have been given back in full.
     */
    public function mostTakenCents(): ?int
    {
        $stated = array_filter([$this->takenCents, $this->totalCents], is_int(...));

        return $stated === [] ? null : max($stated);
    }

    /** What has been given back, counting only refunds that went through. */
    public function refundedCents(): int
    {
        return array_sum(array_map(
            fn (RefundFact $refund): int => $refund->state === RefundState::Succeeded ? $refund->amountCents : 0,
            $this->refunds,
        ));
    }

    /**
     * What a stored message keeps (`payment_events.payload`): enough to
     * apply it again, and nothing about the buyer. Whoever applies a stored
     * message and needs the buyer's details asks the provider for the facts
     * afresh.
     *
     * @return array<string, mixed>
     */
    public function toStoredArray(): array
    {
        return [
            'reference' => $this->reference,
            'status' => $this->status->value,
            'paid' => $this->paid,
            'subtotal_cents' => $this->subtotalCents,
            'shipping_cents' => $this->shippingCents,
            'tax_cents' => $this->taxCents,
            'total_cents' => $this->totalCents,
            'currency' => $this->currency,
            'order_reference' => $this->orderReference,
            'refunds' => array_map(fn (RefundFact $refund): array => $refund->toArray(), $this->refunds),
            'payment_reference' => $this->paymentReference,
            'disputed' => $this->disputed,
            'taken_cents' => $this->takenCents,
        ];
    }

    /**
     * Facts from what toStoredArray() made, or from a message's body.
     * Null if anything needed is missing or of the wrong kind: half-read
     * facts are never facts.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $status = is_string($data['status'] ?? null) ? CheckoutStatus::tryFrom($data['status']) : null;

        foreach (['reference', 'currency', 'order_reference'] as $key) {
            if (! is_string($data[$key] ?? null) || $data[$key] === '') {
                return null;
            }
        }

        if ($status === null || ! is_bool($data['paid'] ?? null) || ! is_array($data['refunds'] ?? [])) {
            return null;
        }

        // Stated, or left out; never of the wrong kind. All of them for a payment.
        foreach (['subtotal_cents', 'shipping_cents', 'tax_cents', 'total_cents'] as $key) {
            $amount = $data[$key] ?? null;

            if (($amount === null && $data['paid']) || ($amount !== null && (! is_int($amount) || $amount < 0))) {
                return null;
            }
        }

        if (! in_array($data['payment_reference'] ?? null, [null, ''], true) && ! is_string($data['payment_reference'])) {
            return null;
        }

        $refunds = [];

        foreach ($data['refunds'] ?? [] as $refund) {
            $refund = is_array($refund) ? RefundFact::fromArray($refund) : null;

            if ($refund === null) {
                return null;
            }

            $refunds[] = $refund;
        }

        return new self(
            reference: $data['reference'],
            status: $status,
            paid: $data['paid'],
            subtotalCents: $data['subtotal_cents'] ?? null,
            shippingCents: $data['shipping_cents'] ?? null,
            taxCents: $data['tax_cents'] ?? null,
            totalCents: $data['total_cents'] ?? null,
            currency: $data['currency'],
            orderReference: $data['order_reference'],
            refunds: $refunds,
            customer: is_array($data['customer'] ?? null) ? CustomerFacts::fromArray($data['customer']) : null,
            paymentReference: is_string($data['payment_reference'] ?? null) && $data['payment_reference'] !== '' ? $data['payment_reference'] : null,
            disputed: ($data['disputed'] ?? false) === true,
            takenCents: is_int($data['taken_cents'] ?? null) && $data['taken_cents'] >= 0 ? $data['taken_cents'] : null,
        );
    }
}
