<?php

namespace App\Payments\Fake;

use App\Payments\CheckoutFacts;
use App\Payments\CheckoutRequest;
use App\Payments\CheckoutStatus;
use App\Payments\CloseResult;
use App\Payments\Exceptions\CheckoutNotFound;
use App\Payments\Exceptions\CheckoutRefused;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\Exceptions\MessageRefused;
use App\Payments\Exceptions\OutcomeUnknown;
use App\Payments\GatewayEvent;
use App\Payments\GatewayEventKind;
use App\Payments\Gateways;
use App\Payments\OpenedCheckout;
use App\Payments\PaymentGateway;
use App\Payments\RefusalCode;
use App\Payments\TaxStrategy;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use LogicException;
use stdClass;

/**
 * FAKE. A payment gateway that takes no money and needs no keys, for
 * development and every automated test (D-004, plan section 6). It keeps
 * the whole of the interface's promises, so that what is built against it
 * holds for a real one:
 *
 * - The same idempotency key with the same request gives the same page,
 *   never a second. The same key with a different request is answered
 *   "unknown", never "refused": a page exists for that key.
 * - It refuses outright what a real gateway would: no lines, nothing to
 *   pay, a currency other than US dollars, a page asked to close sooner
 *   than MINIMUM_MINUTES from now.
 * - A page whose closing time has come unpaid is expired, and says so in a
 *   message, as a real one does by itself.
 * - It says "no such checkout" of a reference it does not know, which is
 *   not the same as not answering.
 * - Like Stripe, it states the tax and the total of a page only once the
 *   page was paid, and its messages about refunds and disputes name the
 *   payment, not the checkout.
 * - Its messages are signed (HMAC-SHA256 over the time and the exact
 *   bytes, with a local secret) and refused when the signature is missing,
 *   wrong or older than the tolerance.
 *
 * Its memory is four tables of its own (`fake_gateway_*`), so that every
 * process of an instance sees the same gateway. Tests tell it to misbehave
 * through FakeGatewayControl.
 *
 * It cannot exist in production: App\Payments\Gateways refuses to choose
 * it there and so does its own constructor.
 */
final class FakeGateway implements PaymentGateway
{
    /** The soonest a page may be asked to close, as Stripe documents it ("30 minutes to 24 hours after Checkout Session creation"; docs/stripe.md). */
    public const MINIMUM_MINUTES = 30;

    public const SIGNATURE_HEADER = 'Fake-Gateway-Signature';

    /** @var list<string> Calls made with a database transaction open deeper than allowed (refuseInsideATransaction()). */
    private static array $transactionViolations = [];

    public function __construct()
    {
        if (app()->environment('production')) {
            throw new GatewayNotAvailable('The fake payment gateway cannot be used in production.');
        }
    }

    public function name(): string
    {
        return Gateways::FAKE;
    }

    public function requestOptions(): array
    {
        return [];
    }

    public function signatureHeader(): string
    {
        return self::SIGNATURE_HEADER;
    }

    public function openCheckout(CheckoutRequest $request): OpenedCheckout
    {
        $this->refuseInsideATransaction('openCheckout');

        $existing = DB::table('fake_gateway_checkouts')->where('idempotency_key', $request->idempotencyKey)->first();

        if ($existing !== null && ! hash_equals((string) $existing->request_hash, $request->fingerprint())) {
            throw new OutcomeUnknown('The idempotency key was used before for a different request. A payment page exists for it.');
        }

        // A refusal is only ever said of a request that made nothing.
        $script = FakeGatewayControl::take('open', except: $existing !== null ? [FakeGatewayControl::REFUSE] : []);

        if ($script === FakeGatewayControl::NO_ANSWER) {
            throw new OutcomeUnknown('The fake gateway was told not to answer. No payment page was made by this call.');
        }

        if ($script === FakeGatewayControl::REFUSE) {
            throw new CheckoutRefused('The fake gateway was told to refuse.', RefusalCode::Other);
        }

        $existing ??= $this->make($request);

        if ($script === FakeGatewayControl::UNKNOWN_AFTER_MAKING) {
            throw new OutcomeUnknown('The fake gateway was told to lose its answer. A payment page exists.');
        }

        if ($script === FakeGatewayControl::STOP_AFTER_MAKING) {
            throw new ProcessStopped('The application was told to stop here: a payment page exists that nothing has recorded.');
        }

        return new OpenedCheckout((string) $existing->reference, (string) $existing->url);
    }

    public function facts(string $reference): CheckoutFacts
    {
        $this->refuseInsideATransaction('facts');

        $script = FakeGatewayControl::take('facts');

        if ($script === FakeGatewayControl::UNREACHABLE) {
            throw new GatewayUnreachable('The fake gateway was told to be unreachable.');
        }

        if ($script === FakeGatewayControl::NOT_FOUND) {
            throw new CheckoutNotFound('The fake gateway was told to deny knowing the checkout.');
        }

        $this->expireIfDue($reference);

        return FakeGatewayControl::factsOf($reference)
            ?? throw new CheckoutNotFound('The fake gateway knows no checkout by that reference.');
    }

    public function factsByPayment(string $paymentReference): CheckoutFacts
    {
        $reference = DB::table('fake_gateway_checkouts')->where('payment_reference', $paymentReference)->value('reference');

        if (! is_string($reference)) {
            $this->refuseInsideATransaction('factsByPayment');

            throw new CheckoutNotFound('The fake gateway knows no payment by that reference.');
        }

        return $this->facts($reference);
    }

    public function close(string $reference): CloseResult
    {
        $this->refuseInsideATransaction('close');

        $script = FakeGatewayControl::take('close');

        if ($script === FakeGatewayControl::UNREACHABLE) {
            return CloseResult::Unknown;
        }

        $checkout = DB::table('fake_gateway_checkouts')->where('reference', $reference)->first();

        if ($checkout === null || $script === FakeGatewayControl::NOT_FOUND) {
            return CloseResult::NotFound;
        }

        if ((bool) $checkout->paid) {
            return CloseResult::AlreadyPaid;
        }

        // Conditional, so that a payment landing at this very moment wins
        // or loses cleanly: closed only if still open and unpaid.
        $closed = DB::table('fake_gateway_checkouts')->where('id', $checkout->id)
            ->where('status', CheckoutStatus::Open->value)->where('paid', false)
            ->update(['status' => CheckoutStatus::Expired->value, 'updated_at' => now()]);

        if ($closed === 1) {
            FakeGatewayControl::queueMessage(GatewayEventKind::CheckoutExpired, $reference);

            return CloseResult::Closed;
        }

        $now = DB::table('fake_gateway_checkouts')->where('id', $checkout->id)->first();

        return match (true) {
            $now !== null && (bool) $now->paid => CloseResult::AlreadyPaid,
            $now !== null && $now->status === CheckoutStatus::Expired->value => CloseResult::Closed,
            default => CloseResult::Unknown,
        };
    }

    public function readMessage(string $rawBody, ?string $signature): GatewayEvent
    {
        if (! self::signatureHolds($rawBody, $signature)) {
            throw new MessageRefused('The message\'s signature is missing, wrong or too old.');
        }

        try {
            $message = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new MessageRefused('The message could not be read.');
        }

        if (! is_array($message) || ! is_string($message['id'] ?? null) || $message['id'] === '' || ! is_int($message['created'] ?? null)) {
            throw new MessageRefused('The message could not be read.');
        }

        $kind = (is_string($message['kind'] ?? null) ? GatewayEventKind::tryFrom($message['kind']) : null) ?? GatewayEventKind::Other;
        $facts = is_array($message['facts'] ?? null) ? CheckoutFacts::fromArray($message['facts']) : null;

        if ($kind !== GatewayEventKind::Other && $facts === null) {
            throw new MessageRefused('The message could not be read.');
        }

        // A message about a refund or a dispute names the payment only.
        $namesThePayment = in_array($kind, [GatewayEventKind::RefundChanged, GatewayEventKind::PaymentDisputed], true);
        $reference = $facts !== null ? $facts->reference : (is_string($message['reference'] ?? null) ? $message['reference'] : null);
        $payment = is_string($message['payment_reference'] ?? null) && $message['payment_reference'] !== '' ? $message['payment_reference'] : null;

        return new GatewayEvent(
            id: $message['id'],
            kind: $kind,
            reference: $namesThePayment && $payment !== null ? null : $reference,
            facts: $facts,
            occurredAt: CarbonImmutable::createFromTimestamp($message['created']),
            paymentReference: $payment,
        );
    }

    /**
     * The signature header for a body: "t=<unix time>,v1=<hex HMAC-SHA256
     * of '<time>.<body>'>".
     */
    public static function sign(string $body, ?int $at = null): string
    {
        $at ??= now()->getTimestamp();

        return 't='.$at.',v1='.hash_hmac('sha256', $at.'.'.$body, self::secret());
    }

    private static function signatureHolds(string $body, ?string $signature): bool
    {
        if (! is_string($signature) || preg_match('/\At=(\d{1,12}),v1=([0-9a-f]{64})\z/', $signature, $parts) !== 1) {
            return false;
        }

        $at = (int) $parts[1];
        $tolerance = max(1, (int) config('shop.fake.tolerance_seconds', 300));

        return hash_equals(hash_hmac('sha256', $at.'.'.$body, self::secret()), $parts[2])
            && abs(now()->getTimestamp() - $at) <= $tolerance;
    }

    /** A local secret: the one given, or one made from the application key. */
    private static function secret(): string
    {
        $given = config('shop.fake.secret');

        return is_string($given) && $given !== ''
            ? $given
            : hash_hmac('sha256', 'fake-payment-gateway', (string) config('app.key'));
    }

    private function make(CheckoutRequest $request): stdClass
    {
        if ($request->lines === [] || $request->subtotalCents() + $request->shippingCents <= 0) {
            throw new CheckoutRefused('There is nothing to pay for.', RefusalCode::NothingToPay);
        }

        if (strtoupper($request->currency) !== 'USD') {
            throw new CheckoutRefused('The fake gateway takes US dollars only.', RefusalCode::CurrencyNotAccepted);
        }

        if (preg_match('/\A[A-Za-z]{2}\z/', $request->allowedCountry) !== 1) {
            throw new CheckoutRefused('The country is not a two-letter code.', RefusalCode::CountryNotAccepted);
        }

        if ($request->closesAt->lessThan(now()->addMinutes(self::MINIMUM_MINUTES))) {
            throw new CheckoutRefused('A payment page cannot be asked to close sooner than '.self::MINIMUM_MINUTES.' minutes from now.', RefusalCode::ClosesTooSoon);
        }

        $reference = 'fake_cs_'.Str::lower(Str::random(32));
        $subtotal = $request->subtotalCents();

        try {
            DB::table('fake_gateway_checkouts')->insert([
                'reference' => $reference,
                'idempotency_key' => $request->idempotencyKey,
                'request_hash' => $request->fingerprint(),
                'order_reference' => $request->orderReference,
                'lines' => json_encode(array_map(fn ($line) => $line->toArray(), $request->lines), JSON_THROW_ON_ERROR),
                'subtotal_cents' => $subtotal,
                'shipping_cents' => $request->shippingCents,
                // Worked out, if at all, when the buyer has given an address.
                'tax_cents' => 0,
                'total_cents' => $subtotal + $request->shippingCents,
                'currency' => strtoupper($request->currency),
                'allowed_country' => strtoupper($request->allowedCountry),
                'status' => CheckoutStatus::Open->value,
                'paid' => false,
                'customer' => $request->customerEmail !== null ? json_encode(['email' => $request->customerEmail], JSON_THROW_ON_ERROR) : null,
                'tax_by_gateway' => $request->tax === TaxStrategy::Gateway,
                'closes_at' => $request->closesAt,
                'url' => rtrim((string) config('app.url'), '/').'/fake-gateway/pay/'.$reference,
                'success_url' => $request->successUrl,
                'cancel_url' => $request->cancelUrl,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two requests with the same key at once: one page, for both.
        }

        return DB::table('fake_gateway_checkouts')->where('idempotency_key', $request->idempotencyKey)->first()
            ?? throw new LogicException('The fake gateway lost a payment page it had just made.');
    }

    /**
     * A page whose time has come unpaid closes by itself and says so.
     */
    private function expireIfDue(string $reference): void
    {
        $expired = DB::table('fake_gateway_checkouts')->where('reference', $reference)
            ->where('status', CheckoutStatus::Open->value)->where('paid', false)
            ->where('closes_at', '<=', now())
            ->update(['status' => CheckoutStatus::Expired->value, 'updated_at' => now()]);

        if ($expired === 1) {
            FakeGatewayControl::queueMessage(GatewayEventKind::CheckoutExpired, $reference);
        }
    }

    /**
     * The shop never calls a gateway with a database transaction open
     * (D-165). Where `shop.fake.max_transaction_level` is set, the fake
     * gateway holds it to that: tests set it to the depth they themselves
     * run at (1 inside the usual test transaction, 0 without one).
     */
    private function refuseInsideATransaction(string $operation): void
    {
        $allowed = config('shop.fake.max_transaction_level');

        if (is_int($allowed) && DB::transactionLevel() > $allowed) {
            // Remembered as well as thrown: much of the shop catches
            // whatever a gateway call throws and carries on (a message
            // is answered 500, a reconciliation run reports and goes on),
            // so the exception alone would pass unseen. The shop's tests
            // look here when each one ends (Tests\Support\Shop\RunsTheShop).
            self::$transactionViolations[] = sprintf('%s at transaction level %d (allowed: %d)', $operation, DB::transactionLevel(), $allowed);

            throw new LogicException('The payment gateway was called with a database transaction open.');
        }
    }

    /**
     * Every call refused for having been made with a transaction open,
     * since the list was last emptied.
     *
     * @return list<string>
     */
    public static function transactionViolations(): array
    {
        return self::$transactionViolations;
    }

    public static function forgetTransactionViolations(): void
    {
        self::$transactionViolations = [];
    }
}
