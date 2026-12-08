<?php

namespace Tests\Support\Shop;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * FOR TESTS. Stands where api.stripe.com would, behind Laravel's faked
 * HTTP client, so that no test ever calls Stripe. It answers the few calls
 * the site makes, with objects built by hand from the shapes in Stripe's
 * API reference as read on 8 December 2026 (version 2026-11-18.endive):
 * Checkout Sessions (create, retrieve, list, expire), Refunds (list) and
 * the balance. Every identifier is made up (`cs_test_FAKE…`); nothing here
 * was copied from a real account, and none of it proves what Stripe does:
 * it encodes what its documentation says, which the test-mode checks of
 * docs/stripe.md are to confirm.
 *
 * What it does as documented: remembers an idempotency key with its
 * answer and gives the same answer again, errors included, once the
 * endpoint began; does not remember a request refused for its parameters;
 * refuses a key used with other parameters; takes `expires_at` only from
 * 30 minutes to 24 hours ahead; expires only an open session; says
 * `resource_missing` (404) of an identifier it does not know.
 *
 * Where the documentation is silent it can be told to behave either way
 * (`$validateBeforeReplay`), so that the site is tested against both.
 */
final class FakeStripe
{
    public const KEY = 'sk_test_PLACEHOLDER';

    public const WEBHOOK_SECRET = 'whsec_PLACEHOLDER';

    public const VERSION = '2026-11-18.endive';

    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];

    /** @var array<string, array<string, mixed>> */
    public array $intents = [];

    /** @var array<string, list<array<string, mixed>>> Refunds by PaymentIntent, newest first. */
    public array $refunds = [];

    /** @var array<string, array{body: string, status: int, answer: array<string, mixed>}> */
    public array $keys = [];

    /** @var list<array{method: string, path: string, body: string, query: array<array-key, mixed>, key: string|null, version: string|null, authorised: bool}> */
    public array $requests = [];

    /** @var array<string, list<int|string>> What to do instead of answering, by operation, in turn. */
    private array $script = [];

    /** @var list<string> Calls made with a database transaction open deeper than allowed. */
    public array $insideTransaction = [];

    /** Whether a repeated request's parameters are checked before the remembered answer is given. Undocumented. */
    public bool $validateBeforeReplay = false;

    public string $acceptedKey = self::KEY;

    /** When set, answers every call in this stand-in's place (for answers of shapes it would never give). */
    public ?\Closure $instead = null;

    /** @var list<string> Faults of this stand-in itself. A test that ends with any has proved nothing. */
    public array $faults = [];

    private int $counter = 0;

    private function __construct(private readonly int $allowedTransactionLevel) {}

    /** Put it in the place of Stripe for this test. Calls to anywhere else fail the test. */
    public static function install(): self
    {
        $stripe = new self(DB::transactionLevel());

        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/*' => function (Request $request) use ($stripe) {
            try {
                return $stripe->handle($request);
            } catch (ConnectionException $made) {
                throw $made;
            } catch (\Throwable $fault) {
                // The site treats any failure of a call as "no answer"; a
                // fault of this stand-in must not hide behind that.
                $stripe->faults[] = $fault::class.': '.$fault->getMessage().' at line '.$fault->getLine();

                throw $fault;
            }
        }]);

        return $stripe;
    }

    /**
     * The next call(s) of an operation ("create", "retrieve", "list",
     * "expire", "refunds", "balance") get this instead of their answer: an
     * HTTP status; "no_answer" (the call never arrives); or "lost" (it
     * arrives and is carried out, and its answer never comes back).
     */
    public function script(string $operation, int|string $behaviour, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->script[$operation][] = $behaviour;
        }
    }

    /** Stripe forgets idempotency keys once they are "at least 24 hours old". */
    public function forgetKeys(): void
    {
        $this->keys = [];
    }

    /** @return list<array{method: string, path: string, body: string, query: array<array-key, mixed>, key: string|null, version: string|null, authorised: bool}> */
    public function requestsTo(string $method, string $pathPattern): array
    {
        return array_values(array_filter($this->requests, fn (array $request): bool => $request['method'] === $method && preg_match($pathPattern, $request['path']) === 1));
    }

    // What a buyer, the dashboard or time does --------------------------------

    /**
     * The buyer pays on the page: complete and paid, with a PaymentIntent
     * that succeeded and its charge.
     *
     * @param  array<string, mixed>  $changes  Fields of the session to state otherwise.
     */
    public function pay(string $id, int $taxCents = 0, array $changes = []): string
    {
        $session = $this->sessions[$id];
        $shipping = (int) $session['_shipping'];
        $total = (int) $session['amount_subtotal'] + $shipping + $taxCents;
        $intent = $this->intent($id, 'succeeded', $total, withCharge: true);

        $this->sessions[$id] = [...$session, ...$this->completed($session), ...[
            'payment_status' => 'paid',
            'payment_intent' => $intent,
            'amount_total' => $total,
            'shipping_cost' => ['amount_subtotal' => $shipping, 'amount_tax' => 0, 'amount_total' => $shipping, 'shipping_rate' => 'shr_test_FAKE'.$this->next()],
            'total_details' => ['amount_discount' => 0, 'amount_shipping' => $shipping, 'amount_tax' => $taxCents],
        ], ...$changes];

        return $intent;
    }

    /**
     * The page was gone through with a way of paying that settles later:
     * complete, not paid, the PaymentIntent in the state given.
     *
     * @param  array<string, mixed>  $intentChanges
     */
    public function completeUnpaid(string $id, string $intentStatus = 'processing', array $intentChanges = []): string
    {
        $session = $this->sessions[$id];
        $intent = $this->intent($id, $intentStatus, (int) $session['amount_total'], withCharge: false);
        $this->intents[$intent] = [...$this->intents[$intent], ...$intentChanges];
        $this->sessions[$id] = [...$session, ...$this->completed($session), 'payment_status' => 'unpaid', 'payment_intent' => $intent];

        return $intent;
    }

    public function expire(string $id): void
    {
        $this->sessions[$id] = [...$this->sessions[$id], 'status' => 'expired', 'url' => null];
    }

    /** A refund made in the dashboard. */
    public function refund(string $id, ?int $cents = null, string $status = 'succeeded'): string
    {
        $intent = (string) $this->sessions[$id]['payment_intent'];
        $charge = $this->intents[$intent]['latest_charge'];
        $cents ??= (int) $charge['amount'];
        $refund = [
            'id' => 're_test_FAKE'.$this->next(), 'object' => 'refund', 'amount' => $cents, 'charge' => $charge['id'],
            'created' => now()->getTimestamp(), 'currency' => $charge['currency'], 'metadata' => [],
            'payment_intent' => $intent, 'reason' => null, 'status' => $status,
        ];

        array_unshift($this->refunds[$intent], $refund);
        $this->recount($intent);

        return $refund['id'];
    }

    public function changeRefund(string $refundId, string $status): void
    {
        foreach ($this->refunds as $intent => $refunds) {
            foreach ($refunds as $at => $refund) {
                if ($refund['id'] === $refundId) {
                    $this->refunds[$intent][$at]['status'] = $status;
                    $this->recount($intent);
                }
            }
        }
    }

    public function dispute(string $id): void
    {
        $intent = (string) $this->sessions[$id]['payment_intent'];
        $this->intents[$intent]['latest_charge']['disputed'] = true;
    }

    // Messages ----------------------------------------------------------------

    /**
     * An Event as Stripe posts it ("snapshot"), and its signature header.
     *
     * @param  array<string, mixed>  $object
     * @return array{id: string, body: string, signature: string}
     */
    public function event(string $type, array $object, ?string $secret = null, ?int $at = null, bool $livemode = false): array
    {
        $id = 'evt_test_FAKE'.$this->next();
        $body = (string) json_encode([
            'id' => $id, 'object' => 'event', 'api_version' => self::VERSION, 'created' => now()->getTimestamp(),
            'data' => ['object' => $object], 'livemode' => $livemode, 'pending_webhooks' => 1,
            'request' => ['id' => null, 'idempotency_key' => null], 'type' => $type,
        ], JSON_THROW_ON_ERROR);

        return ['id' => $id, 'body' => $body, 'signature' => self::signature($body, $secret ?? self::WEBHOOK_SECRET, $at ?? now()->getTimestamp())];
    }

    /** `checkout.session.completed` and the like: the session as an event carries it (its PaymentIntent by id). */
    public function sessionEvent(string $type, string $id): array
    {
        return $this->event($type, self::shown($this->sessions[$id]));
    }

    /** `refund.created` and the like. */
    public function refundEvent(string $type, string $refundId): array
    {
        foreach ($this->refunds as $refunds) {
            foreach ($refunds as $refund) {
                if ($refund['id'] === $refundId) {
                    return $this->event($type, $refund);
                }
            }
        }

        return $this->event($type, ['id' => $refundId, 'object' => 'refund', 'payment_intent' => null]);
    }

    /** `charge.dispute.created` and the like. */
    public function disputeEvent(string $type, string $sessionId): array
    {
        $intent = (string) $this->sessions[$sessionId]['payment_intent'];

        return $this->event($type, [
            'id' => 'du_test_FAKE'.$this->next(), 'object' => 'dispute', 'amount' => $this->intents[$intent]['amount'],
            'charge' => $this->intents[$intent]['latest_charge']['id'], 'payment_intent' => $intent, 'status' => 'needs_response',
        ]);
    }

    /** The header Stripe documents: `t=`, the time; `v1=`, HMAC-SHA256 of "time.body". Worked out here on its own, not by the code under test. */
    public static function signature(string $body, string $secret, int $at): string
    {
        return 't='.$at.',v1='.hash_hmac('sha256', $at.'.'.$body, $secret);
    }

    // The API -----------------------------------------------------------------

    private function handle(Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $method = $request->method();
        $authorised = $request->header('Authorization') === ['Basic '.base64_encode($this->acceptedKey.':')];

        $this->requests[] = [
            'method' => $method, 'path' => $path, 'body' => $request->body(), 'query' => $query,
            'key' => $request->header('Idempotency-Key')[0] ?? null, 'version' => $request->header('Stripe-Version')[0] ?? null,
            'authorised' => $authorised,
        ];

        if (DB::transactionLevel() > $this->allowedTransactionLevel) {
            $this->insideTransaction[] = $method.' '.$path;
        }

        if ($this->instead !== null) {
            return ($this->instead)($request);
        }

        $operation = match (true) {
            $method === 'POST' && $path === '/v1/checkout/sessions' => 'create',
            $method === 'POST' && str_ends_with($path, '/expire') => 'expire',
            $method === 'GET' && $path === '/v1/checkout/sessions' => 'list',
            $method === 'GET' && str_starts_with($path, '/v1/checkout/sessions/') => 'retrieve',
            $method === 'GET' && $path === '/v1/refunds' => 'refunds',
            $method === 'GET' && $path === '/v1/balance' => 'balance',
            default => 'unknown',
        };

        $scripted = isset($this->script[$operation]) ? array_shift($this->script[$operation]) : null;

        if ($scripted === 'no_answer') {
            throw new ConnectionException('cURL error 28: Operation timed out (made up for a test)');
        }

        if (is_int($scripted)) {
            return $this->answer($scripted, $this->error($scripted === 429 ? 'invalid_request_error' : 'api_error', 'Made up for a test.', $scripted === 429 ? 'rate_limit' : null));
        }

        if (! $authorised) {
            return $this->answer(401, $this->error('invalid_request_error', 'Invalid API Key provided: sk_test_***DER'));
        }

        parse_str($request->body(), $form);
        $id = explode('/', $path)[4] ?? '';

        [$status, $body, $headers] = match ($operation) {
            'create' => $this->create($request, $form),
            'expire' => $this->expireCall($id, $form),
            'list' => $this->listSessions($query),
            'retrieve' => isset($this->sessions[$id]) ? [200, $this->render($this->aged($id), (array) ($query['expand'] ?? [])), []] : $this->missing('checkout.session', $id),
            'refunds' => $this->listRefunds($query),
            'balance' => [200, ['object' => 'balance', 'available' => [['amount' => 0, 'currency' => 'usd']], 'livemode' => false, 'pending' => [['amount' => 0, 'currency' => 'usd']]], []],
            default => [404, $this->error('invalid_request_error', 'Unrecognized request URL.'), []],
        };

        if ($scripted === 'lost') {
            throw new ConnectionException('cURL error 52: Empty reply from server (made up for a test)');
        }

        return $this->answer($status, $body, $headers);
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function create(Request $request, array $form): array
    {
        $key = $request->header('Idempotency-Key')[0] ?? null;
        $known = $key !== null ? ($this->keys[$key] ?? null) : null;
        $invalid = $this->invalid($form);

        if ($known !== null && $this->validateBeforeReplay && $invalid !== null) {
            return [400, $invalid, []];
        }

        if ($known !== null) {
            return $known['body'] === $request->body()
                ? [$known['status'], $known['answer'], ['Idempotent-Replayed' => 'true']]
                : [400, $this->error('idempotency_error', 'Keys for idempotent requests can only be used with the same parameters they were first used with.'), []];
        }

        // "If incoming parameters fail validation… we don't save the idempotent result."
        if ($invalid !== null) {
            return [400, $invalid, []];
        }

        $id = 'cs_test_FAKE'.$this->next().Str::lower(Str::random(24));
        $subtotal = 0;

        foreach ($form['line_items'] as $line) {
            $subtotal += (int) $line['quantity'] * (int) $line['price_data']['unit_amount'];
        }

        $shipping = (int) ($form['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount'] ?? 0);

        $this->sessions[$id] = [
            'id' => $id, 'object' => 'checkout.session',
            'amount_subtotal' => $subtotal, 'amount_total' => $subtotal + $shipping,
            'automatic_tax' => ['enabled' => ($form['automatic_tax']['enabled'] ?? 'false') === 'true', 'liability' => null, 'status' => null],
            'cancel_url' => $form['cancel_url'] ?? null, 'client_reference_id' => $form['client_reference_id'] ?? null,
            'collected_information' => null, 'created' => now()->getTimestamp(), 'currency' => $form['line_items'][0]['price_data']['currency'],
            'customer' => null, 'customer_details' => null, 'customer_email' => $form['customer_email'] ?? null,
            'expires_at' => (int) $form['expires_at'], 'livemode' => false, 'metadata' => $form['metadata'] ?? [], 'mode' => 'payment',
            'payment_intent' => null, 'payment_method_types' => array_values($form['allowed_payment_method_types'] ?? ['card']),
            'payment_status' => 'unpaid',
            // Not stated until the buyer has gone through the page (an assumption of this stand-in: the harder case).
            'shipping_cost' => null, 'status' => 'open', 'success_url' => $form['success_url'] ?? null,
            'total_details' => ['amount_discount' => 0, 'amount_shipping' => 0, 'amount_tax' => 0],
            'ui_mode' => 'hosted_page', 'url' => 'https://checkout.stripe.com/c/pay/'.$id.'#FAKE',
            '_shipping' => $shipping, '_intent_metadata' => $form['payment_intent_data']['metadata'] ?? [],
        ];

        $answer = self::shown($this->sessions[$id]);

        if ($key !== null) {
            $this->keys[$key] = ['body' => $request->body(), 'status' => 200, 'answer' => $answer];
        }

        return [200, $answer, []];
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array<string, mixed>|null
     */
    private function invalid(array $form): ?array
    {
        $ahead = (int) ($form['expires_at'] ?? 0) - now()->getTimestamp();

        return match (true) {
            ($form['mode'] ?? null) !== 'payment' => $this->error('invalid_request_error', 'Missing required param: mode.', 'parameter_missing', 'mode'),
            ! is_array($form['line_items'] ?? null) => $this->error('invalid_request_error', 'Missing required param: line_items.', 'parameter_missing', 'line_items'),
            $ahead < 1800 || $ahead > 86400 => $this->error('invalid_request_error', 'The `expires_at` timestamp must be at least 30 minutes and at most 24 hours after Checkout Session creation.', null, 'expires_at'),
            default => null,
        };
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function expireCall(string $id, array $form): array
    {
        if (! isset($this->sessions[$id])) {
            return $this->missing('checkout.session', $id);
        }

        $session = $this->aged($id);

        if ($session['status'] !== 'open') {
            return [400, $this->error('invalid_request_error', 'Only Checkout Sessions with a status in ["open"] can be expired. This Checkout Session has a status of '.$session['status'].'.'), []];
        }

        $this->expire($id);

        return [200, $this->render($this->sessions[$id], (array) ($form['expand'] ?? [])), []];
    }

    /**
     * @param  array<array-key, mixed>  $query
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function listSessions(array $query): array
    {
        $intent = $query['payment_intent'] ?? null;

        if (is_string($intent) && ! isset($this->intents[$intent])) {
            return $this->missing('payment_intent', $intent);
        }

        $all = array_reverse(array_values(array_filter(array_map(fn (string $id): array => $this->aged($id), array_keys($this->sessions)), fn (array $session): bool => ($intent === null || $session['payment_intent'] === $intent)
            && (! isset($query['created']['gte']) || $session['created'] >= (int) $query['created']['gte'])
            && (! isset($query['created']['lte']) || $session['created'] <= (int) $query['created']['lte']))));

        return [200, $this->page($all, $query, '/v1/checkout/sessions', fn (array $session): array => $this->render($session, array_map(
            fn (string $path): string => (string) preg_replace('/\Adata\./', '', $path), (array) ($query['expand'] ?? []),
        ))), []];
    }

    /**
     * @param  array<array-key, mixed>  $query
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function listRefunds(array $query): array
    {
        $intent = (string) ($query['payment_intent'] ?? '');

        if (! isset($this->intents[$intent])) {
            return $this->missing('payment_intent', $intent);
        }

        return [200, $this->page($this->refunds[$intent] ?? [], $query, '/v1/refunds', fn (array $refund): array => $refund), []];
    }

    /**
     * @param  list<array<string, mixed>>  $all  Newest first.
     * @param  array<array-key, mixed>  $query
     * @param  callable(array<string, mixed>): array<string, mixed>  $render
     * @return array<string, mixed>
     */
    private function page(array $all, array $query, string $url, callable $render): array
    {
        $limit = max(1, min(100, (int) ($query['limit'] ?? 10)));
        $from = 0;

        if (isset($query['starting_after'])) {
            foreach ($all as $at => $one) {
                if ($one['id'] === $query['starting_after']) {
                    $from = $at + 1;
                }
            }
        }

        return [
            'object' => 'list', 'url' => $url, 'has_more' => count($all) > $from + $limit,
            'data' => array_map($render, array_slice($all, $from, $limit)),
        ];
    }

    /** A session whose time has come, unpaid, has expired by itself. */
    private function aged(string $id): array
    {
        if ($this->sessions[$id]['status'] === 'open' && $this->sessions[$id]['expires_at'] <= now()->getTimestamp()) {
            $this->expire($id);
        }

        return $this->sessions[$id];
    }

    /**
     * The session as the API states it, with what was asked to be expanded.
     *
     * @param  array<string, mixed>  $session
     * @param  array<array-key, mixed>  $expand
     * @return array<string, mixed>
     */
    private function render(array $session, array $expand): array
    {
        $shown = self::shown($session);
        $intent = is_string($session['payment_intent']) ? ($this->intents[$session['payment_intent']] ?? null) : null;

        if ($intent !== null && array_intersect(['payment_intent', 'payment_intent.latest_charge'], $expand) !== []) {
            if (! in_array('payment_intent.latest_charge', $expand, true) && is_array($intent['latest_charge'])) {
                $intent['latest_charge'] = $intent['latest_charge']['id'];
            }

            $shown['payment_intent'] = $intent;
        }

        return $shown;
    }

    /**
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private static function shown(array $session): array
    {
        return array_filter($session, fn (string $key): bool => ! str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY);
    }

    private function intent(string $sessionId, string $status, int $amount, bool $withCharge): string
    {
        $id = 'pi_test_FAKE'.$this->next();
        $currency = (string) $this->sessions[$sessionId]['currency'];

        $this->intents[$id] = [
            'id' => $id, 'object' => 'payment_intent', 'amount' => $amount, 'amount_received' => $status === 'succeeded' ? $amount : 0,
            'currency' => $currency, 'last_payment_error' => null, 'livemode' => false,
            'metadata' => $this->sessions[$sessionId]['_intent_metadata'], 'status' => $status,
            'latest_charge' => $withCharge ? [
                'id' => 'ch_test_FAKE'.$this->next(), 'object' => 'charge', 'amount' => $amount, 'amount_captured' => $amount,
                'amount_refunded' => 0, 'captured' => true, 'currency' => $currency, 'disputed' => false, 'paid' => true,
                'payment_intent' => $id, 'refunded' => false, 'status' => 'succeeded',
            ] : null,
        ];
        $this->refunds[$id] = [];

        return $id;
    }

    /**
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private function completed(array $session): array
    {
        return [
            'status' => 'complete', 'url' => null,
            'customer_details' => [
                'address' => ['city' => 'Testville', 'country' => 'US', 'line1' => '1 Made Up Road', 'line2' => null, 'postal_code' => '00000', 'state' => 'CA'],
                'email' => $session['customer_email'] ?? 'buyer@example.test', 'name' => 'Made Up Buyer', 'phone' => null, 'tax_exempt' => 'none',
            ],
            'collected_information' => ['business_name' => null, 'individual_name' => null, 'shipping_details' => [
                'address' => ['city' => 'Testville', 'country' => 'US', 'line1' => '1 Made Up Road', 'line2' => 'Flat 2', 'postal_code' => '00000', 'state' => 'CA'],
                'name' => 'Made Up Recipient',
            ]],
        ];
    }

    private function recount(string $intent): void
    {
        $charge = $this->intents[$intent]['latest_charge'];
        $back = array_sum(array_map(fn (array $refund): int => $refund['status'] === 'succeeded' ? (int) $refund['amount'] : 0, $this->refunds[$intent]));

        $this->intents[$intent]['latest_charge'] = [...$charge, 'amount_refunded' => $back, 'refunded' => $back >= $charge['amount']];
    }

    /**
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function missing(string $what, string $id): array
    {
        return [404, $this->error('invalid_request_error', "No such {$what}: '{$id}'", 'resource_missing', 'id'), []];
    }

    /**
     * @return array<string, mixed>
     */
    private function error(string $type, string $message, ?string $code = null, ?string $param = null): array
    {
        return ['error' => array_filter(['type' => $type, 'code' => $code, 'message' => $message, 'param' => $param, 'request_log_url' => 'https://dashboard.stripe.com/test/logs/req_FAKE'])];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function answer(int $status, array $body, array $headers = []): mixed
    {
        return Http::response($body, $status, [
            'Request-Id' => 'req_FAKE'.$this->next(), 'Stripe-Version' => self::VERSION,
            'Date' => now()->utc()->format('D, d M Y H:i:s').' GMT', ...$headers,
        ]);
    }

    private function next(): string
    {
        return str_pad((string) ++$this->counter, 4, '0', STR_PAD_LEFT);
    }
}
