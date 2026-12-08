<?php

namespace App\Payments\Exceptions;

use App\Payments\RefusalCode;

/**
 * The provider refused outright to make a payment page, and said so. No
 * page exists: the checkout has failed and what it held can be released
 * (plan section 5).
 *
 * An implementation throws this only when it is certain no page was made
 * for the idempotency key, by this request or any earlier one: the
 * provider answered this very request, with the key, that the request is
 * not acceptable (an answer of the "your request is wrong" kind, which a
 * provider gives before making anything). Never for a timeout, a server
 * error, "too many requests" (429), "a request with this key is in
 * progress" or "this key was used for something else" (409), or anything
 * it cannot read: those are OutcomeUnknown. In any doubt, OutcomeUnknown.
 *
 * The message is for the log. What is stored is the code.
 */
final class CheckoutRefused extends GatewayException
{
    public function __construct(string $message, public readonly RefusalCode $why = RefusalCode::Other)
    {
        parent::__construct($message);
    }
}
