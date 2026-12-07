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
 */
final readonly class CheckoutFacts
{
    /**
     * @param  string  $reference  The provider's reference for the checkout.
     * @param  bool  $paid  The money was taken. Never inferred from the status.
     * @param  string  $orderReference  The order number the page was made for.
     * @param  list<RefundFact>  $refunds  Every refund of this payment so far.
     * @param  CustomerFacts|null  $customer  Present once the page was completed. Not kept in stored messages.
     */
    public function __construct(
        public string $reference,
        public CheckoutStatus $status,
        public bool $paid,
        public int $subtotalCents,
        public int $shippingCents,
        public int $taxCents,
        public int $totalCents,
        public string $currency,
        public string $orderReference,
        public array $refunds = [],
        public ?CustomerFacts $customer = null,
    ) {}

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

        foreach (['subtotal_cents', 'shipping_cents', 'tax_cents', 'total_cents'] as $key) {
            if (! is_int($data[$key] ?? null) || $data[$key] < 0) {
                return null;
            }
        }

        if ($status === null || ! is_bool($data['paid'] ?? null) || ! is_array($data['refunds'] ?? [])) {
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
            subtotalCents: $data['subtotal_cents'],
            shippingCents: $data['shipping_cents'],
            taxCents: $data['tax_cents'],
            totalCents: $data['total_cents'],
            currency: $data['currency'],
            orderReference: $data['order_reference'],
            refunds: $refunds,
            customer: is_array($data['customer'] ?? null) ? CustomerFacts::fromArray($data['customer']) : null,
        );
    }
}
