<?php

namespace App\Payments;

/**
 * A payment page that exists: the provider's reference for it, and the
 * address to send the buyer to.
 */
final readonly class OpenedCheckout
{
    public function __construct(
        public string $reference,
        public string $url,
    ) {}
}
