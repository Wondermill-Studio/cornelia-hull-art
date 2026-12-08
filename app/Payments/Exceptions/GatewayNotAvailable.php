<?php

namespace App\Payments\Exceptions;

/**
 * No payment gateway can be had here as configured: the fake one asked for
 * in production, a name that is not known, or the real one without its
 * keys or with keys of the wrong kind for this site. The shop cannot take
 * payment; nothing else is affected. The message names the setting, never
 * its value.
 *
 * `inPlainWords` is the same reason for whoever turns the shop on in the
 * studio (App\Shop\ShopReadiness): one sentence, without a provider's
 * name or a setting's.
 */
final class GatewayNotAvailable extends GatewayException
{
    public function __construct(string $message, public readonly ?string $inPlainWords = null)
    {
        parent::__construct($message);
    }
}
