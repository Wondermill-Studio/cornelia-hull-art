<?php

namespace App\Payments;

use App\Payments\Exceptions\CheckoutNotFound;
use App\Payments\Exceptions\CheckoutRefused;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\Exceptions\MessageRefused;
use App\Payments\Exceptions\OutcomeUnknown;

/**
 * Everything the shop asks of a payment provider (D-004, plan section 6):
 * five operations (and the names it goes by), in the shop's own words. Nothing outside an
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
 *
 * **Time.** Every call to a provider has a short, explicit limit, from
 * `shop.gateway_timeouts.connect_seconds` and `shop.gateway_timeouts.total_seconds`;
 * an implementation never waits on a provider without one. A call that
 * runs out of time is "unknown" or "unreachable", as below. The
 * reconciliation run has its own limit on top (`shop.reconcile.max_seconds`).
 *
 * **What an implementation answers when the provider does not give a
 * plain yes.** openCheckout(): OutcomeUnknown for no answer, a timeout, a
 * server error (5xx), an answer that cannot be read, "too many requests"
 * (429), and "this key is in use or was used for something else" (409).
 * CheckoutRefused ONLY when the provider answered this very request that
 * it is not acceptable and so made nothing (see that class). facts():
 * CheckoutNotFound when the provider says it knows no such checkout;
 * GatewayUnreachable for everything else that is not an answer, 429
 * included. close(): never throws; "unknown" for anything unclear.
 */
interface PaymentGateway
{
    /** The name stored with every checkout, message and refund: "stripe", "fake". */
    public function name(): string;

    /**
     * What of its own settings this gateway puts into a request for a
     * payment page (which ways of paying, a tax code…), as they are now.
     * The shop keeps them with the request when it is first made
     * (CheckoutRequest::$options) and an implementation builds the
     * request from those, never from its settings of the moment: a
     * repeat under the same idempotency key must be the same request.
     *
     * @return array<string, mixed> Plain values that survive being stored as JSON. No secret.
     */
    public function requestOptions(): array;

    /**
     * Make a payment page for one checkout.
     *
     * Safe to ask again: the same idempotency key with the same request
     * gives the same page, never a second one. That is also how a page is
     * recovered when its answer was lost, or when the application stopped
     * before recording it (plan section 5).
     *
     * @throws CheckoutRefused The provider refused outright. No page exists.
     * @throws OutcomeUnknown No answer, a server error, 409, 429, or an answer that cannot be trusted. A page MAY exist: keep what is held and ask again with the same key.
     */
    public function openCheckout(CheckoutRequest $request): OpenedCheckout;

    /**
     * What the provider says now about a checkout, by its reference.
     *
     * @throws GatewayUnreachable Nothing is known. Not a statement about the checkout.
     * @throws CheckoutNotFound The provider was reached and knows no checkout by that reference.
     */
    public function facts(string $reference): CheckoutFacts;

    /**
     * The same facts, found by the provider's reference for the payment
     * itself: what a message about a refund or a dispute names. Only
     * needed for a payment the site has not yet recorded against a
     * checkout; one it has is asked about by the checkout's reference.
     *
     * @throws GatewayUnreachable
     * @throws CheckoutNotFound The provider knows no such payment, or it was not made through a checkout.
     */
    public function factsByPayment(string $paymentReference): CheckoutFacts;

    /**
     * Ask the provider to close a payment page so that it can no longer be
     * paid. Never throws for an unreachable provider: that is "unknown",
     * and whoever asked keeps what is held and asks again later. A page
     * the provider says it does not know is "not found", and releases
     * nothing either.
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
