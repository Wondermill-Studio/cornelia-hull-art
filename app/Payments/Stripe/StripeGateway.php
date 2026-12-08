<?php

namespace App\Payments\Stripe;

use App\Payments\CheckoutFacts;
use App\Payments\CheckoutRequest;
use App\Payments\CheckoutStatus;
use App\Payments\CloseResult;
use App\Payments\Exceptions\CheckoutNotFound;
use App\Payments\Exceptions\CheckoutRefused;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\Exceptions\MessageRefused;
use App\Payments\Exceptions\OutcomeUnknown;
use App\Payments\GatewayEvent;
use App\Payments\GatewayEventKind;
use App\Payments\Gateways;
use App\Payments\OpenedCheckout;
use App\Payments\PaymentGateway;
use App\Payments\RefusalCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use JsonException;

/**
 * Stripe's hosted Checkout as the shop's payment gateway (D-004; plan
 * section 6; work package 8).
 *
 * **Written from Stripe's documentation as read on 8 December 2026 (API
 * version 2026-11-18.endive) and never yet run against Stripe.** No
 * account, no key and no call existed when it was written. Until the
 * test-mode checks of docs/stripe.md have been done and recorded it is
 * UNVERIFIED, and is to be described so. docs/stripe.md has every rule
 * below with the page it comes from.
 *
 * Nothing outside this folder knows Stripe's names for things. What the
 * shop is told is only ever the interface's: facts, a reference, one of
 * four answers to "close", or one of its exceptions, whose messages are
 * for the log and carry no key, no buyer's detail and no page's address
 * (App\Payments\Stripe\Redact).
 *
 * **Making a page** (openCheckout). One `POST /v1/checkout/sessions` with
 * the checkout's idempotency key. What each answer means:
 *
 * - 200 with a session that names this order: the page. The same key with
 *   the same request "returns the saved response", so asking again finds
 *   the page made before, for as long as Stripe remembers the key: "at
 *   least 24 hours".
 * - No answer, a timeout, 5xx: unknown. "Treat the outcome of a request
 *   that returns 500 as indeterminate." Stripe keeps a 500 with the key
 *   and answers it again each time, so this can stay unknown until the
 *   page's time has passed (below).
 * - 409 (another request with this key is running), 429, and an
 *   `idempotency_error` (the key was used with other parameters): unknown.
 * - 401 and 403 (the key is wrong or may not do this): unknown. Nothing
 *   was made by this call, but that says nothing of an earlier one, and
 *   it is the site's fault, not the request's.
 * - Any other 4xx: Stripe refused this request and made nothing by it.
 *   That alone is not taken as proof that no page exists for the key: a
 *   request repeated later can be refused only for being late (its closing
 *   time is by then less than Stripe's 30 minutes away) although the first
 *   one made a page. So Stripe is then asked to list the sessions made in
 *   the only time this checkout's could have been made, and the refusal
 *   stands only if none of them is this checkout's. If one is, that is the
 *   page. If the list cannot be had or read to its end: unknown.
 * - Once the page's closing time has passed, nothing is posted at all: a
 *   page can no longer be made, and the key may have been forgotten, in
 *   which case posting "can execute a new request". Only the list is
 *   asked. A page found is handed back, to be settled like any other; none
 *   found means none was made and none can be: refused.
 *
 * **Facts** (facts, factsByPayment): the session with its PaymentIntent and
 * that payment's latest charge, and every refund of the payment
 * (SessionFacts). "No such session" is CheckoutNotFound, never "closed".
 *
 * **Closing** (close): `POST /v1/checkout/sessions/{id}/expire`, which
 * Stripe allows only for a session that is `open`. "Closed" is answered
 * only for a session Stripe states as expired, not paid, with no payment
 * under way; "already paid" for one that was paid; everything else,
 * including a session that is complete and not paid, is "unknown".
 *
 * **Messages** (readMessage): the signature first (WebhookSignature), then
 * only which checkout or payment the message is about. Its contents are
 * never applied: the shop asks for the facts afresh.
 */
final class StripeGateway implements PaymentGateway
{
    /** Stripe allows at most 100 lines on a page. */
    private const MAX_LINES = 100;

    /** How far Stripe's record of when a page was made may differ from the site's reckoning, in seconds. */
    private const SLACK_SECONDS = 600;

    /** How long before a checkout was first written its page is still looked for: for a clock that is out. */
    private const LOOK_BACK_SECONDS = 3600;

    private readonly StripeClient $client;

    public function __construct(private readonly StripeConfig $config, ?StripeClient $client = null)
    {
        $this->client = $client ?? new StripeClient($config);
    }

    public function name(): string
    {
        return Gateways::STRIPE;
    }

    public function requestOptions(): array
    {
        return ['payment_methods' => $this->config->paymentMethods, 'tax_code' => $this->config->taxCode];
    }

    public function signatureHeader(): string
    {
        return WebhookSignature::HEADER;
    }

    public function openCheckout(CheckoutRequest $request): OpenedCheckout
    {
        if ($request->lines === [] || $request->subtotalCents() + $request->shippingCents <= 0) {
            // Nothing was sent, now or before: the same request never is.
            throw new CheckoutRefused('There is nothing to pay for. Stripe was not asked.', RefusalCode::NothingToPay);
        }

        if (count($request->lines) > self::MAX_LINES) {
            throw new CheckoutRefused('The order has more lines than a payment page takes. Stripe was not asked.', RefusalCode::Other);
        }

        $now = now()->getTimestamp();

        // Its time has passed: no page can be made now, and Stripe may no
        // longer know the key. Asked only whether one was made.
        if ($request->closesAt->getTimestamp() <= $now) {
            return $this->foundOrRefused($request, new CheckoutRefused(
                'The time by which this payment page was to close has passed, and Stripe has no page for it.',
                RefusalCode::NeverMade,
            ));
        }

        $answer = $this->client->post('/v1/checkout/sessions', SessionRequest::pairs($request, $this->config), $request->idempotencyKey);

        if ($answer->ok()) {
            return $this->opened($request, $answer);
        }

        $unknown = $answer->unanswered() || $answer->body === null || $answer->status >= 500
            || in_array($answer->status, [401, 403, 409, 429], true)
            || $answer->status < 400
            || in_array($answer->errorType(), ['idempotency_error', 'api_error', null], true);

        if ($unknown) {
            if (in_array($answer->status, [401, 403], true)) {
                Log::error('Stripe did not accept the site\'s key. No payment page can be made until that is put right.', ['said' => $answer->describe()]);
            }

            throw new OutcomeUnknown('Stripe was asked for a payment page and gave no answer that settles it ('.$answer->describe().'). A page may exist.');
        }

        return $this->foundOrRefused($request, new CheckoutRefused('Stripe refused to make a payment page: '.$answer->describe(), self::why($answer)));
    }

    public function facts(string $reference): CheckoutFacts
    {
        if (preg_match('/\Acs_[A-Za-z0-9_]{1,180}\z/', $reference) !== 1) {
            throw new CheckoutNotFound('That is not a reference Stripe could have given for a payment page.');
        }

        $answer = $this->client->get('/v1/checkout/sessions/'.rawurlencode($reference), [['expand[0]', 'payment_intent.latest_charge']]);

        if ($answer->saysNoSuchThing()) {
            throw new CheckoutNotFound('Stripe says it knows no payment page by that reference ('.$answer->describe().').');
        }

        if (! $answer->ok() || ($answer->body['id'] ?? null) !== $reference) {
            throw new GatewayUnreachable('Stripe could not be asked about a payment page ('.$answer->describe().').');
        }

        return $this->factsOf($answer->body);
    }

    public function factsByPayment(string $paymentReference): CheckoutFacts
    {
        if (preg_match('/\Api_[A-Za-z0-9_]{1,180}\z/', $paymentReference) !== 1) {
            throw new CheckoutNotFound('That is not a reference Stripe could have given for a payment.');
        }

        // "Only return the Checkout Session for the PaymentIntent specified."
        $answer = $this->client->get('/v1/checkout/sessions', [
            ['payment_intent', $paymentReference],
            ['limit', '1'],
            ['expand[0]', 'data.payment_intent.latest_charge'],
        ]);

        if ($answer->saysNoSuchThing()) {
            throw new CheckoutNotFound('Stripe says it knows no payment by that reference ('.$answer->describe().').');
        }

        $sessions = $answer->ok() && ($answer->body['object'] ?? null) === 'list' && is_array($answer->body['data'] ?? null) ? $answer->body['data'] : null;

        if ($sessions === null) {
            throw new GatewayUnreachable('Stripe could not be asked about a payment ('.$answer->describe().').');
        }

        $session = $sessions[0] ?? null;

        if (! is_array($session)) {
            throw new CheckoutNotFound('Stripe knows that payment, and it was not made on a payment page.');
        }

        if (SessionFacts::intentId($session) !== $paymentReference) {
            throw new GatewayUnreachable('Stripe answered about a different payment than the one it was asked about.');
        }

        return $this->factsOf($session);
    }

    public function close(string $reference): CloseResult
    {
        if (preg_match('/\Acs_[A-Za-z0-9_]{1,180}\z/', $reference) !== 1) {
            return CloseResult::NotFound;
        }

        $path = '/v1/checkout/sessions/'.rawurlencode($reference);
        $answer = $this->client->post($path.'/expire', [['expand[0]', 'payment_intent']]);

        if ($answer->saysNoSuchThing()) {
            return CloseResult::NotFound;
        }

        if ($answer->unanswered() || $answer->body === null || $answer->status >= 500 || in_array($answer->status, [401, 403, 409, 429], true)) {
            return CloseResult::Unknown;
        }

        if (! $answer->ok()) {
            // "Returns an error if the Checkout Session has already expired
            // or isn't in an expireable state": which of the two is asked.
            $answer = $this->client->get($path, [['expand[0]', 'payment_intent']]);

            if ($answer->saysNoSuchThing()) {
                return CloseResult::NotFound;
            }

            if (! $answer->ok()) {
                return CloseResult::Unknown;
            }
        }

        $facts = ($answer->body['id'] ?? null) === $reference ? SessionFacts::read($answer->body, [], now()->getTimestamp()) : null;

        return match (true) {
            $facts === null => CloseResult::Unknown,
            $facts->paid => CloseResult::AlreadyPaid,
            $facts->status === CheckoutStatus::Expired => CloseResult::Closed,
            default => CloseResult::Unknown,
        };
    }

    public function readMessage(string $rawBody, ?string $signature): GatewayEvent
    {
        if (! WebhookSignature::holds($rawBody, $signature, $this->config->webhookSecrets(), $this->config->toleranceSeconds, now()->getTimestamp())) {
            throw new MessageRefused('The message\'s signature is missing, wrong or too old.');
        }

        try {
            $event = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new MessageRefused('The message could not be read.');
        }

        $id = is_array($event) ? Redact::id($event['id'] ?? null) : null;
        $object = is_array($event) && is_array($event['data'] ?? null) && is_array($event['data']['object'] ?? null) ? $event['data']['object'] : null;

        // A "snapshot" event (https://docs.stripe.com/api/events/object).
        // The other format Stripe offers ("thin") is not what the site's
        // endpoint is to be set up for, and is refused where it shows.
        if (! is_array($event) || ($event['object'] ?? null) !== 'event' || $id === null || $object === null
            || ! is_string($event['type'] ?? null) || ! is_int($event['created'] ?? null) || ! is_bool($event['livemode'] ?? null)) {
            throw new MessageRefused('The message could not be read.');
        }

        if ($event['livemode'] !== $this->config->live()) {
            Log::warning('A signed message from Stripe was refused: it is from the other of Stripe\'s two modes than this site uses.', ['message' => $id]);

            throw new MessageRefused('The message is from the other of Stripe\'s two modes (test, live) than this site uses.');
        }

        $kind = self::kind($event['type']);
        $session = in_array($kind, [GatewayEventKind::CheckoutCompleted, GatewayEventKind::CheckoutExpired], true);
        $reference = $session ? Redact::id($object['id'] ?? null) : null;
        $payment = in_array($kind, [GatewayEventKind::RefundChanged, GatewayEventKind::PaymentDisputed], true)
            ? SessionFacts::intentId($object)
            : null;

        // A kind the shop acts on that names nothing it can ask about (a
        // refund of a payment made some other way) is noted and no more.
        if ($kind !== GatewayEventKind::Other && $reference === null && $payment === null) {
            $kind = GatewayEventKind::Other;
        }

        return new GatewayEvent(
            id: $id,
            kind: $kind,
            reference: $reference,
            // As stated when the message was made, without the buyer; kept
            // for the record and never applied (ReceiveMessage asks afresh).
            facts: $session && $reference !== null ? SessionFacts::read($object, [], now()->getTimestamp(), withBuyer: false) : null,
            occurredAt: CarbonImmutable::createFromTimestamp($event['created']),
            paymentReference: $payment,
        );
    }

    /**
     * Stripe's kinds of message, in the shop's
     * (https://docs.stripe.com/api/events/types). The two "async" kinds
     * are for ways of paying that settle later, which the site does not
     * offer; should one come all the same, it means "look at this page
     * again", like "completed".
     */
    private static function kind(string $type): GatewayEventKind
    {
        return match (true) {
            in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed'], true) => GatewayEventKind::CheckoutCompleted,
            $type === 'checkout.session.expired' => GatewayEventKind::CheckoutExpired,
            in_array($type, ['refund.created', 'refund.updated', 'refund.failed', 'charge.refunded', 'charge.refund.updated'], true) => GatewayEventKind::RefundChanged,
            str_starts_with($type, 'charge.dispute.') => GatewayEventKind::PaymentDisputed,
            default => GatewayEventKind::Other,
        };
    }

    /** The page Stripe answered with, if it is this order's. */
    private function opened(CheckoutRequest $request, StripeAnswer $answer): OpenedCheckout
    {
        $session = $answer->body ?? [];
        $id = Redact::id($session['id'] ?? null);

        if (($session['object'] ?? null) !== 'checkout.session' || $id === null || ! str_starts_with($id, 'cs_')
            || SessionFacts::orderReference($session) !== $request->orderReference
            || ($session['livemode'] ?? null) !== $this->config->live()) {
            Log::error('Stripe answered a request for a payment page with something that is not this order\'s page.', [
                'order' => $request->orderReference, 'said' => $answer->describe(),
            ]);

            throw new OutcomeUnknown('Stripe\'s answer to a request for a payment page could not be trusted. A page may exist.');
        }

        return new OpenedCheckout($id, self::pageAddress($session));
    }

    /**
     * Whether a page exists for this checkout, by looking through what
     * Stripe lists (there is no asking by the order's number). A page
     * found is the answer; none found, with the list read to its end,
     * lets the refusal stand; anything less is "unknown".
     *
     * A page with a closing time T was made no later than T less 30
     * minutes, since Stripe takes no other (`expires_at`), and no
     * earlier than the checkout itself was first written
     * (CheckoutRequest::$madeAt), so only that stretch is listed, with
     * an hour before it for a clock that is out: Stripe's `created` is by
     * its clock. However many pages a day brings, the stretch is about an
     * hour and a half of them, so the number the site reads through
     * (`shop.stripe.lookup_pages`, a hundred each) is not reached. A
     * request that does not say when it was made is looked for through
     * the whole day before T, as Stripe allows a page to live that long.
     * A list that cannot be read to its end is still "unknown".
     *
     * @throws CheckoutRefused
     * @throws OutcomeUnknown
     */
    private function foundOrRefused(CheckoutRequest $request, CheckoutRefused $refusal): OpenedCheckout
    {
        $closesAt = $request->closesAt->getTimestamp();
        $mark = SessionRequest::fingerprint($request->idempotencyKey);
        $after = null;
        $found = [];
        $from = $request->madeAt !== null && $request->madeAt->getTimestamp() < $closesAt
            ? max($closesAt - SessionRequest::MAXIMUM_SECONDS - self::SLACK_SECONDS, $request->madeAt->getTimestamp() - self::LOOK_BACK_SECONDS)
            : $closesAt - SessionRequest::MAXIMUM_SECONDS - self::SLACK_SECONDS;

        for ($page = 0; $page < $this->config->lookupPages; $page++) {
            $answer = $this->client->get('/v1/checkout/sessions', [
                ['limit', '100'],
                ['created[gte]', (string) $from],
                ['created[lte]', (string) ($closesAt - SessionRequest::MINIMUM_SECONDS + self::SLACK_SECONDS)],
                ...($after !== null ? [['starting_after', $after]] : []),
            ]);

            $sessions = $answer->ok() && ($answer->body['object'] ?? null) === 'list' && is_array($answer->body['data'] ?? null) ? $answer->body['data'] : null;
            $more = $answer->body['has_more'] ?? null;

            if ($sessions === null || ! is_bool($more)) {
                throw new OutcomeUnknown('Stripe could not say whether a payment page exists ('.$answer->describe().'). One may.');
            }

            foreach ($sessions as $session) {
                $metadata = is_array($session) && is_array($session['metadata'] ?? null) ? $session['metadata'] : [];

                if (is_array($session) && ($session['client_reference_id'] ?? null) === $request->orderReference && ($metadata['checkout'] ?? null) === $mark) {
                    $found[] = $session;
                }

                $after = is_array($session) ? Redact::id($session['id'] ?? null) : null;
            }

            if (! $more) {
                break;
            }

            if ($after === null || $page === $this->config->lookupPages - 1) {
                throw new OutcomeUnknown('Stripe lists more payment pages than the site reads through. Whether one exists for this checkout is not known.');
            }
        }

        if ($found === []) {
            throw $refusal;
        }

        if (count($found) > 1) {
            // Never expected: one key makes one page. Said loudly, and
            // the paid one, if any, is the one the site must know about.
            Log::error('Stripe lists more than one payment page for one checkout.', ['order' => $request->orderReference, 'pages' => count($found)]);
            usort($found, fn (array $a, array $b): int => (($b['payment_status'] ?? null) === 'paid') <=> (($a['payment_status'] ?? null) === 'paid'));
        }

        $id = Redact::id($found[0]['id'] ?? null);

        if ($id === null || ($found[0]['livemode'] ?? null) !== $this->config->live()) {
            throw new OutcomeUnknown('Stripe lists a payment page for this checkout that cannot be read.');
        }

        return new OpenedCheckout($id, self::pageAddress($found[0]));
    }

    /**
     * @param  array<array-key, mixed>  $session  Already known to be a session of this site's making.
     */
    private function factsOf(array $session): CheckoutFacts
    {
        if (($session['livemode'] ?? null) !== $this->config->live()) {
            throw new GatewayUnreachable('Stripe answered from the other of its two modes (test, live) than this site uses.');
        }

        $payment = SessionFacts::intentId($session);
        $intent = is_array($session['payment_intent'] ?? null) ? $session['payment_intent'] : [];
        $facts = SessionFacts::read($session, $payment !== null && ($intent['latest_charge'] ?? null) !== null ? $this->refundsOf($payment) : [], now()->getTimestamp());

        return $facts ?? throw new GatewayUnreachable('Stripe\'s answer about a payment page could not be read.');
    }

    /**
     * Every refund of a payment, however many: "Returns a list of all
     * refunds you created… `payment_intent`: only return refunds for the
     * PaymentIntent specified" (https://docs.stripe.com/api/refunds/list).
     * A list that cannot be read to its end is no list: half the refunds
     * are not the refunds.
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws GatewayUnreachable
     */
    private function refundsOf(string $payment): array
    {
        $refunds = [];
        $after = null;

        for ($page = 0; $page < $this->config->lookupPages; $page++) {
            $answer = $this->client->get('/v1/refunds', [
                ['payment_intent', $payment],
                ['limit', '100'],
                ...($after !== null ? [['starting_after', $after]] : []),
            ]);

            $listed = $answer->ok() && ($answer->body['object'] ?? null) === 'list' && is_array($answer->body['data'] ?? null) ? $answer->body['data'] : null;
            $more = $answer->body['has_more'] ?? null;

            if ($listed === null || ! is_bool($more)) {
                throw new GatewayUnreachable('Stripe could not be asked about a payment\'s refunds ('.$answer->describe().').');
            }

            foreach ($listed as $refund) {
                if (! is_array($refund) || Redact::id($refund['id'] ?? null) === null) {
                    throw new GatewayUnreachable('Stripe\'s list of a payment\'s refunds could not be read.');
                }

                $refunds[] = $refund;
                $after = Redact::id($refund['id']);
            }

            if (! $more) {
                return $refunds;
            }
        }

        throw new GatewayUnreachable('Stripe lists more refunds of one payment than the site reads through.');
    }

    /**
     * The page's address, to send the buyer to and for nothing else: it is
     * never logged. Empty if Stripe gives none ("only present when the
     * session is active"), and then the page is never offered.
     *
     * @param  array<array-key, mixed>  $session
     */
    private static function pageAddress(array $session): string
    {
        $url = $session['url'] ?? null;

        return is_string($url) && str_starts_with($url, 'https://') ? $url : '';
    }

    /** The site's own word for why, from what Stripe's refusal was about. Stripe's sentence is not kept. */
    private static function why(StripeAnswer $answer): RefusalCode
    {
        $about = (string) $answer->errorParam();
        $code = (string) $answer->errorCode();

        return match (true) {
            str_starts_with($about, 'expires_at') => RefusalCode::ClosesTooSoon,
            str_contains($about, 'currency') => RefusalCode::CurrencyNotAccepted,
            str_starts_with($about, 'shipping_address_collection') => RefusalCode::CountryNotAccepted,
            $code === 'amount_too_small' => RefusalCode::NothingToPay,
            default => RefusalCode::Other,
        };
    }
}
