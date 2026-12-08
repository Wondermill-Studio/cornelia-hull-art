<?php

namespace App\Payments;

use Carbon\CarbonImmutable;

/**
 * A message from the provider whose signature was checked: its identifier
 * (the same when the provider sends it again), what it is about, and the
 * facts it stated at the time it was made. Those facts may be old by the
 * time it arrives; messages come late, twice and in any order.
 */
final readonly class GatewayEvent
{
    /**
     * @param  string|null  $reference  The checkout it is about, if it names one.
     * @param  string|null  $paymentReference  The payment it is about, if it names one: a refund's or a dispute's message names the payment and not the checkout.
     * @param  CheckoutFacts|null  $facts  As stated when the message was made; null for a kind that carries none.
     */
    public function __construct(
        public string $id,
        public GatewayEventKind $kind,
        public ?string $reference,
        public ?CheckoutFacts $facts,
        public CarbonImmutable $occurredAt,
        public ?string $paymentReference = null,
    ) {}
}
