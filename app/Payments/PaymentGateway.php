<?php

namespace App\Payments;

use App\Payments\Exceptions\CheckoutRefused;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\Exceptions\MessageRefused;
use App\Payments\Exceptions\OutcomeUnknown;

/**
 * Everything the shop asks of a payment provider (D-004, plan section 6):
 * four operations (and the names it goes by), in the shop's own words. Nothing outside an
 * implementation knows a provider's names for things, and nothing shown to
 * Cornelia does either. Two implementations: Stripe's hosted checkout
 * (work package 8) and the fake one (App\Payments\Fake\FakeGateway).
 *
 * No implementation opens, or needs, a database transaction of the shop's:
 * the shop never calls one of these with a transaction open (D-165).
 *
 * The provider's word is only ever CheckoutFacts: from facts(), or inside
 * a verified message. What those facts mean for an order is decided in one
 * place in the shop, not here.
 */
interface PaymentGateway
{
    /** The name stored with every checkout, message and refund: "stripe", "fake". */
    public function name(): string;

    /**
     * Make a payment page for one checkout.
     *
     * Safe to ask again: the same idempotency key with the same request
     * gives the same page, never a second one. That is also how a page is
     * recovered when its answer was lost, or when the application stopped
     * before recording it (plan section 5).
     *
     * @throws CheckoutRefused The provider refused outright. No page exists.
     * @throws OutcomeUnknown No answer, a server error, or an answer that cannot be trusted. A page MAY exist: keep what is held and ask again with the same key.
     */
    public function openCheckout(CheckoutRequest $request): OpenedCheckout;

    /**
     * What the provider says now about a checkout, by its reference.
     *
     * @throws GatewayUnreachable Nothing is known. Not a statement about the checkout.
     */
    public function facts(string $reference): CheckoutFacts;

    /**
     * Ask the provider to close a payment page so that it can no longer be
     * paid. Never throws for an unreachable provider: that is "unknown",
     * and whoever asked keeps what is held and asks again later.
     */
    public function close(string $reference): CloseResult;

    /**
     * The name of the request header that carries a message's signature,
     * for the one address messages arrive at to hand to readMessage().
     */
    public function signatureHeader(): string;

    /**
     * Check a message's signature on its raw bytes, before anything in it
     * is read, and say what it states.
     *
     * @param  string  $rawBody  Exactly as received.
     * @param  string|null  $signature  The provider's signature header, as received.
     *
     * @throws MessageRefused The signature is missing, wrong or too old, or the message cannot be read. Nothing in it is to be believed.
     */
    public function readMessage(string $rawBody, ?string $signature): GatewayEvent;
}
