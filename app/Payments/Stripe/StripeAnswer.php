<?php

namespace App\Payments\Stripe;

/**
 * What came of one call to Stripe: the HTTP status and the body, read.
 * Status 0 means no answer at all (no connection, a timeout): nothing is
 * known. A body that is not a JSON object is `null`, which nobody may take
 * for an answer.
 *
 * Statuses and error types, as Stripe documents them
 * (https://docs.stripe.com/api/errors, read 8 December 2026):
 * 2xx success; 400 "the request was unacceptable"; 401 "no valid API key";
 * 402 "the parameters were valid but the request failed"; 403 "the API key
 * doesn't have permissions"; 404 "the requested resource doesn't exist";
 * 409 "the request conflicts with another request (perhaps due to using
 * the same idempotent key)"; 429 "too many requests"; 500, 502, 503, 504
 * "something went wrong on Stripe's end". Types: `api_error`, `card_error`,
 * `idempotency_error`, `invalid_request_error`.
 */
final readonly class StripeAnswer
{
    /**
     * @param  array<string, mixed>|null  $body
     * @param  string|null  $requestId  Stripe's own name for the call (`req_…`), for finding it in the dashboard.
     * @param  int|null  $serverTime  The `Date` header, as a Unix time: Stripe's clock.
     * @param  string|null  $version  The `Stripe-Version` header of the answer, if it sent one.
     */
    public function __construct(
        public int $status,
        public ?array $body = null,
        public ?string $requestId = null,
        public ?int $serverTime = null,
        public ?string $version = null,
        public bool $replayed = false,
    ) {}

    /** No answer: the call never got one, or ran out of time. */
    public function unanswered(): bool
    {
        return $this->status === 0;
    }

    /** A plain yes with a body that can be read. */
    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300 && $this->body !== null;
    }

    public function errorType(): ?string
    {
        return $this->error('type');
    }

    public function errorCode(): ?string
    {
        return $this->error('code');
    }

    public function errorParam(): ?string
    {
        return $this->error('param');
    }

    /**
     * Stripe says it knows nothing by that identifier: 404, or the error
     * code `resource_missing` ("The ID provided isn't valid. Either the
     * resource doesn't exist, or an ID for a different resource has been
     * provided", https://docs.stripe.com/error-codes).
     */
    public function saysNoSuchThing(): bool
    {
        return $this->body !== null && $this->errorType() === 'invalid_request_error'
            && ($this->status === 404 || $this->errorCode() === 'resource_missing');
    }

    /**
     * For the log: what Stripe answered, without its secrets, the buyer's
     * email or any address (App\Payments\Stripe\Redact).
     */
    public function describe(): string
    {
        if ($this->unanswered()) {
            return 'no answer';
        }

        $parts = array_filter([
            $this->errorType(),
            $this->errorCode() !== null ? 'code '.$this->errorCode() : null,
            $this->errorParam() !== null ? 'about '.$this->errorParam() : null,
            $this->requestId !== null ? 'request '.$this->requestId : null,
        ]);
        $said = Redact::text($this->error('message'));

        return 'HTTP '.$this->status.($parts === [] ? '' : ' ('.implode(', ', $parts).')').($said === '' ? '' : ': '.$said);
    }

    private function error(string $key): ?string
    {
        $error = $this->body['error'] ?? null;
        $value = is_array($error) ? ($error[$key] ?? null) : null;

        return is_string($value) && $value !== '' ? Redact::text($value) : null;
    }
}
