<?php

namespace App\Payments;

/**
 * Who paid and where it is to be sent, as collected on the provider's
 * page. A buyer's details: they go onto the order and nowhere else. They
 * are never logged and are not part of a stored message
 * (CheckoutFacts::toStoredArray()).
 */
final readonly class CustomerFacts
{
    public function __construct(
        public ?string $email = null,
        public ?string $name = null,
        public ?string $shippingName = null,
        public ?string $line1 = null,
        public ?string $line2 = null,
        public ?string $city = null,
        public ?string $state = null,
        public ?string $postalCode = null,
        public ?string $country = null,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'email' => $this->email,
            'name' => $this->name,
            'shipping_name' => $this->shippingName,
            'line1' => $this->line1,
            'line2' => $this->line2,
            'city' => $this->city,
            'state' => $this->state,
            'postal_code' => $this->postalCode,
            'country' => $this->country,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $text = fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;

        return new self(
            $text('email'), $text('name'), $text('shipping_name'), $text('line1'), $text('line2'),
            $text('city'), $text('state'), $text('postal_code'), $text('country'),
        );
    }

    /**
     * Never the details themselves, in a dump or a log by mistake.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['customer' => '(not shown)'];
    }
}
