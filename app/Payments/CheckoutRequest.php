<?php

namespace App\Payments;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What the shop asks a payment page for. Everything in it comes from the
 * order as written and from the checkout's own row, so that asking again
 * for the same checkout sends exactly the same request (the same
 * fingerprint()), which is what makes a retry with the same key safe.
 *
 * The addresses, the country and the way tax is worked out come from the
 * site's settings, and those can change between the first asking and the
 * next (a deploy in between). So the request is stored with the checkout
 * when it is first made (toStoredArray(), `checkouts.request`) and every
 * later asking is made from what was stored, not from the settings of
 * the moment (App\Shop\Checkout\StartCheckout::request()). The buyer's
 * email is the one thing not stored a second time: it is the order's.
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

    /**
     * Everything but the buyer's email, to be stored with the checkout.
     *
     * @return array<string, mixed>
     */
    public function toStoredArray(): array
    {
        return [
            'idempotency_key' => $this->idempotencyKey,
            'order_reference' => $this->orderReference,
            'lines' => array_map(fn (CheckoutLine $line): array => $line->toArray(), $this->lines),
            'shipping_cents' => $this->shippingCents,
            'currency' => $this->currency,
            'allowed_country' => $this->allowedCountry,
            'closes_at' => $this->closesAt->getTimestamp(),
            'success_url' => $this->successUrl,
            'cancel_url' => $this->cancelUrl,
            'tax' => $this->tax->value,
        ];
    }

    /**
     * The request toStoredArray() kept, with the order's email put back.
     * Null if what was stored is not whole: the caller then has no
     * request to repeat, and must not make up another.
     *
     * @param  array<array-key, mixed>  $stored
     */
    public static function fromStoredArray(array $stored, ?string $customerEmail): ?self
    {
        $tax = is_string($stored['tax'] ?? null) ? TaxStrategy::tryFrom($stored['tax']) : null;

        foreach (['idempotency_key', 'order_reference', 'currency', 'allowed_country', 'success_url', 'cancel_url'] as $key) {
            if (! is_string($stored[$key] ?? null) || $stored[$key] === '') {
                return null;
            }
        }

        if ($tax === null || ! is_int($stored['shipping_cents'] ?? null) || ! is_int($stored['closes_at'] ?? null) || ! is_array($stored['lines'] ?? null)) {
            return null;
        }

        $lines = [];

        foreach ($stored['lines'] as $line) {
            if (! is_array($line) || ! is_string($line['title'] ?? null) || ! is_int($line['unit_price_cents'] ?? null) || ! is_int($line['quantity'] ?? null)) {
                return null;
            }

            $lines[] = new CheckoutLine($line['title'], $line['unit_price_cents'], $line['quantity'], is_string($line['description'] ?? null) ? $line['description'] : null);
        }

        return new self(
            idempotencyKey: $stored['idempotency_key'],
            orderReference: $stored['order_reference'],
            lines: $lines,
            shippingCents: $stored['shipping_cents'],
            currency: $stored['currency'],
            allowedCountry: $stored['allowed_country'],
            closesAt: CarbonImmutable::createFromTimestamp($stored['closes_at']),
            successUrl: $stored['success_url'],
            cancelUrl: $stored['cancel_url'],
            tax: $tax,
            customerEmail: $customerEmail,
        );
    }
}
