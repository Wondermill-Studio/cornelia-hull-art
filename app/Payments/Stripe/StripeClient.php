<?php

namespace App\Payments\Stripe;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The few calls the shop makes to Stripe's API, over Laravel's HTTP
 * client. Small on purpose: it sends, it reads, and it never decides what
 * an answer means (StripeGateway does).
 *
 * - **The version is pinned** by the `Stripe-Version` header on every
 *   call, so the account's default version, and a change to it in the
 *   dashboard, cannot alter what the site sends or reads ("specify the API
 *   version that you're integrating against in your code instead of
 *   relying on your account's default", https://docs.stripe.com/upgrades;
 *   https://docs.stripe.com/api/versioning names 2026-11-18.endive as
 *   current; both read 8 December 2026).
 * - **Time.** Every call has a connect limit and a total limit
 *   (`shop.gateway_timeouts`). It is never retried here: a call that got
 *   no answer is answered "no answer" (status 0), and what to do about it
 *   is the caller's, which knows whether asking again is safe.
 * - **Redirects are not followed**, and an answer that is not a JSON
 *   object is no answer.
 * - **The key** is sent as HTTP Basic auth's user name, as Stripe asks
 *   (https://docs.stripe.com/api/authentication), and appears nowhere
 *   else: not in an exception (none is let out), not in a log.
 * - A `POST` carries the caller's `Idempotency-Key`
 *   (https://docs.stripe.com/api/idempotent_requests). A `GET` never does:
 *   "Don't send idempotency keys in GET and DELETE requests".
 *
 * Never called with a database transaction open (D-165); the gateway that
 * uses it is only ever called that way.
 */
final class StripeClient
{
    /** The version of Stripe's API this code was written against, from its documentation of 8 December 2026. */
    public const API_VERSION = '2026-11-18.endive';

    public const BASE = 'https://api.stripe.com';

    public function __construct(private readonly StripeConfig $config) {}

    /**
     * @param  list<array{0: string, 1: string}>  $query
     */
    public function get(string $path, array $query = []): StripeAnswer
    {
        return $this->send(fn (PendingRequest $request): Response => $request->get(self::BASE.$path.($query === [] ? '' : '?'.self::encode($query))));
    }

    /**
     * @param  list<array{0: string, 1: string}>  $form  In the order given: the same pairs make the same bytes.
     */
    public function post(string $path, array $form, ?string $idempotencyKey = null): StripeAnswer
    {
        return $this->send(fn (PendingRequest $request): Response => $request
            ->withHeaders($idempotencyKey !== null ? ['Idempotency-Key' => $idempotencyKey] : [])
            ->withBody(self::encode($form), 'application/x-www-form-urlencoded')
            ->post(self::BASE.$path));
    }

    /**
     * Form encoding as Stripe's API takes it, with nothing left to a
     * library's choice: each pair in the order given, RFC 3986.
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     */
    public static function encode(array $pairs): string
    {
        return implode('&', array_map(
            fn (array $pair): string => rawurlencode($pair[0]).'='.rawurlencode($pair[1]),
            $pairs,
        ));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): StripeAnswer
    {
        try {
            $response = $call(
                Http::withBasicAuth($this->config->secret(), '')
                    ->withHeaders(['Stripe-Version' => self::API_VERSION])
                    ->acceptJson()
                    ->connectTimeout($this->config->connectSeconds)
                    ->timeout($this->config->totalSeconds)
                    ->withoutRedirecting()
            );
        } catch (ConnectionException) {
            return new StripeAnswer(0);
        } catch (Throwable) {
            // Whatever it was, nothing was learnt; and its own words are
            // not passed on, since a client's error can quote its request.
            return new StripeAnswer(0);
        }

        $body = json_decode($response->body(), true, 64);
        $date = $response->header('Date');

        try {
            $serverTime = $date !== '' ? CarbonImmutable::parse($date)->getTimestamp() : null;
        } catch (Throwable) {
            $serverTime = null;
        }

        return new StripeAnswer(
            status: $response->status(),
            body: is_array($body) && ! array_is_list($body) ? $body : null,
            requestId: Redact::id($response->header('Request-Id')),
            serverTime: $serverTime,
            version: $response->header('Stripe-Version') !== '' ? Redact::text($response->header('Stripe-Version')) : null,
            replayed: strtolower($response->header('Idempotent-Replayed')) === 'true',
        );
    }
}
