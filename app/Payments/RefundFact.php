<?php

namespace App\Payments;

use App\Enums\RefundState;

/**
 * One refund of a checkout's payment, as the provider states it.
 */
final readonly class RefundFact
{
    public function __construct(
        public string $reference,
        public int $amountCents,
        public RefundState $state,
    ) {}

    /**
     * @return array{reference: string, amount_cents: int, state: string}
     */
    public function toArray(): array
    {
        return ['reference' => $this->reference, 'amount_cents' => $this->amountCents, 'state' => $this->state->value];
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $state = is_string($data['state'] ?? null) ? RefundState::tryFrom($data['state']) : null;

        if (! is_string($data['reference'] ?? null) || $data['reference'] === '' || ! is_int($data['amount_cents'] ?? null) || $data['amount_cents'] < 0 || $state === null) {
            return null;
        }

        return new self($data['reference'], $data['amount_cents'], $state);
    }
}
