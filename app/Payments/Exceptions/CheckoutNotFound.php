<?php

namespace App\Payments\Exceptions;

/**
 * The provider was reached and says it knows no checkout (or no payment)
 * by that reference. That is a statement about the reference, unlike
 * GatewayUnreachable, and each caller has a rule for it:
 *
 * - A stored message about such a reference is finished: sending it again
 *   would change nothing. It is noted in the log.
 * - It never releases what an order holds. A checkout the site recorded as
 *   open, which the provider now denies knowing, is a contradiction (the
 *   wrong account or keys, most likely): everything is kept and the order
 *   is brought to the studio's attention.
 * - It says nothing about a checkout that is still "starting". Such a one
 *   is only ever settled by asking for its page again with its own
 *   idempotency key, and only CheckoutRefused, the provider's answer to
 *   that very request that it made nothing, counts as proof that no page
 *   exists. An adapter must not turn "I have no record of that key" into
 *   CheckoutRefused: providers forget keys (Stripe after about a day)
 *   while the page made with one lives on.
 */
final class CheckoutNotFound extends GatewayException {}
