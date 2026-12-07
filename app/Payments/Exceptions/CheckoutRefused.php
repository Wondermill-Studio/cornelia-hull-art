<?php

namespace App\Payments\Exceptions;

/**
 * The provider refused outright to make a payment page, and said so. No
 * page exists: the checkout has failed and what it held can be released
 * (plan section 5).
 *
 * An implementation throws this only when it is certain no page was made.
 * In any doubt it throws OutcomeUnknown instead.
 */
final class CheckoutRefused extends GatewayException {}
