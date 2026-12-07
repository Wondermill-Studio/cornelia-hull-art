<?php

namespace App\Payments;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What the shop asks a payment page for. Everything in it comes from the
 * order as written and from the checkout's own row, so that asking again
 * for the same checkout sends exactly the same request (the same
 * fingerprint()), which is what makes a retry with the same key safe.
 */
final readonly class CheckoutRequest
{
    /**
     * @param  string  $idempotencyKey  The checkout's, made and stored before this is sent.
     * @param  string  $orderReference  The order's number: how the provider's facts name the order.
     * @param  list<CheckoutLine>  $lines
     * @param  string  $allowedCountry  The one country it may be shipped to, two letters.
     * @param  CarbonImmutable  $closesAt  When the page is to stop taking payment.
     * @param  string  $successUrl  Where the buyer returns after paying: her order's page.
     * @param  string  $cancelUrl  Where she returns if she leaves without paying.
     * @param  string|null  $customerEmail  Known beforehand only for a quote.
     */
    public function __construct(
        public string $idempotencyKey,
        public string $orderReference,
        public array $lines,
        public int $shippingCents,
        public string $currency,
        public string $allowedCountry,
        public CarbonImmutable $closesAt,
        public string $successUrl,
        public string $cancelUrl,
        public TaxStrategy $tax = TaxStrategy::None,
        public ?string $customerEmail = null,
    ) {
        if ($idempotencyKey === '' || $orderReference === '') {
            throw new InvalidArgumentException('A payment page is asked for with an idempotency key and the order it is for.');
        }

        if ($shippingCents < 0) {
            throw new InvalidArgumentException('Shipping cannot be negative.');
        }
    }

    /** The lines added up: the amount before shipping and tax. */
    public function subtotalCents(): int
    {
        return array_sum(array_map(fn (CheckoutLine $line): int => $line->totalCents(), $this->lines));
    }

    /**
     * The same for the same request and different for any other: how an
     * implementation tells a repeated request from a key used twice for
     * different things.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([
            $this->orderReference,
            array_map(fn (CheckoutLine $line): array => $line->toArray(), $this->lines),
            $this->shippingCents,
            strtoupper($this->currency),
            strtoupper($this->allowedCountry),
            $this->closesAt->getTimestamp(),
            $this->successUrl,
            $this->cancelUrl,
            $this->tax->value,
            $this->customerEmail,
        ], JSON_THROW_ON_ERROR));
    }
}
