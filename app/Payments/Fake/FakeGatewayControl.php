<?php

namespace App\Payments\Fake;

use App\Enums\RefundState;
use App\Payments\CheckoutFacts;
use App\Payments\CheckoutStatus;
use App\Payments\CustomerFacts;
use App\Payments\GatewayEventKind;
use App\Payments\RefundFact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * FAKE. The other side of the fake gateway: what the buyer and the
 * provider would do, and what tests tell the gateway to do wrong. None of
 * this is in the PaymentGateway interface, and no shop code calls it.
 *
 * What a buyer or the provider does:
 *
 * - pay(): she pays on the page. With `late`, the payment is one made in
 *   the page's last moment whose word arrives after the page should have
 *   closed. With a tax amount, the gateway worked the tax out.
 * - expire(): the page closes by itself, unpaid.
 * - refund(): a refund made in the provider's dashboard, partial or full.
 * - dispute(): the buyer's bank disputes the payment.
 *
 * Each queues a signed message, as a real provider would send one. Tests
 * deliver them themselves, so they choose how: signed() gives a message's
 * bytes and a fresh signature every time it is called, so one can be
 * delivered twice, late, or in any order. A message states the facts as
 * they were when it was made, so one delivered late is truly stale.
 *
 * What a test tells the gateway to do wrong:
 *
 * - script('open', NO_ANSWER): no answer, and no page was made.
 * - script('open', UNKNOWN_AFTER_MAKING): the page is made, the answer lost.
 * - script('open', STOP_AFTER_MAKING): the page is made, and the application
 *   stops before it can record it: an error that is no gateway's answer
 *   (ProcessStopped), which nothing in the shop catches.
 * - script('open', REFUSE): refused outright.
 * - script('facts' | 'close', UNREACHABLE): cannot be reached.
 * - script('facts' | 'close', NOT_FOUND): reached, and denies knowing the page.
 * - misstate(): state a wrong amount, currency or order, in its facts and
 *   in every message made afterwards.
 *
 * A script applies to the next call of its operation, `times` times (null:
 * until cleared), oldest first.
 */
final class FakeGatewayControl
{
    public const NO_ANSWER = 'no_answer';

    public const UNKNOWN_AFTER_MAKING = 'unknown_after_making';

    /** The page is made, and then the application itself stops (ProcessStopped). */
    public const STOP_AFTER_MAKING = 'stop_after_making';

    public const REFUSE = 'refuse';

    public const UNREACHABLE = 'unreachable';

    public const NOT_FOUND = 'not_found';

    private const SCRIPTS = [
        'open' => [self::NO_ANSWER, self::UNKNOWN_AFTER_MAKING, self::STOP_AFTER_MAKING, self::REFUSE],
        'facts' => [self::UNREACHABLE, self::NOT_FOUND],
        'close' => [self::UNREACHABLE, self::NOT_FOUND],
    ];

    /** What may be misstated: the columns of the facts. */
    private const MISSTATABLE = ['subtotal_cents', 'shipping_cents', 'tax_cents', 'total_cents', 'currency', 'order_reference', 'paid', 'status'];

    // Telling it to misbehave ----------------------------------------------

    public static function script(string $operation, string $behaviour, ?int $times = 1): void
    {
        if (! in_array($behaviour, self::SCRIPTS[$operation] ?? [], true)) {
            throw new InvalidArgumentException("The fake gateway cannot be told to [{$behaviour}] on [{$operation}].");
        }

        if ($times !== null && $times < 1) {
            throw new InvalidArgumentException('A script applies at least once.');
        }

        DB::table('fake_gateway_scripts')->insert([
            'operation' => $operation,
            'behaviour' => $behaviour,
            'remaining' => $times,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * State something wrongly from now on.
     *
     * @param  array<string, int|string|bool>  $wrong  By column of the facts: total_cents, currency, order_reference…
     */
    public static function misstate(string $reference, array $wrong): void
    {
        if (array_diff(array_keys($wrong), self::MISSTATABLE) !== []) {
            throw new InvalidArgumentException('The fake gateway can misstate only: '.implode(', ', self::MISSTATABLE).'.');
        }

        $checkout = self::checkout($reference);
        $misstated = [...self::misstatedOf($checkout), ...$wrong];

        DB::table('fake_gateway_checkouts')->where('id', $checkout->id)
            ->update(['misstated' => json_encode($misstated, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
    }

    /** Forget every script: it behaves again. */
    public static function behave(): void
    {
        DB::table('fake_gateway_scripts')->delete();
    }

    /** Forget everything: pages, refunds, messages and scripts. */
    public static function reset(): void
    {
        DB::table('fake_gateway_scripts')->delete();
        DB::table('fake_gateway_messages')->delete();
        DB::table('fake_gateway_refunds')->delete();
        DB::table('fake_gateway_checkouts')->delete();
    }

    // What the buyer and the provider do -------------------------------------

    /**
     * The buyer pays. Returns the number of the message that says so.
     *
     * @param  CustomerFacts|null  $customer  A made-up buyer; one is supplied if none is given.
     * @param  int  $taxCents  What the gateway charged in tax; only for a page asked to work tax out.
     * @param  bool  $late  Paid in the page's last moment: allowed although its closing time has passed.
     */
    public static function pay(string $reference, ?CustomerFacts $customer = null, int $taxCents = 0, bool $late = false): int
    {
        $checkout = self::checkout($reference);

        if ((bool) $checkout->paid) {
            throw new LogicException('That payment page was already paid.');
        }

        if ($checkout->status !== CheckoutStatus::Open->value) {
            throw new LogicException('That payment page is closed and cannot be paid.');
        }

        if (! $late && now()->greaterThanOrEqualTo($checkout->closes_at)) {
            throw new LogicException('That payment page has reached its closing time. Pay with late: true for a payment made in its last moment.');
        }

        if ($taxCents < 0 || ($taxCents > 0 && ! (bool) $checkout->tax_by_gateway)) {
            throw new LogicException('The page was not asked to work out tax.');
        }

        $customer ??= self::madeUpBuyer();

        if ($customer->country !== null && strtoupper($customer->country) !== $checkout->allowed_country) {
            throw new LogicException('That payment page ships only to '.$checkout->allowed_country.'.');
        }

        // Conditional: paid only if still open and unpaid, as close() is.
        $paid = DB::table('fake_gateway_checkouts')->where('id', $checkout->id)
            ->where('status', CheckoutStatus::Open->value)->where('paid', false)
            ->update([
                'status' => CheckoutStatus::Complete->value,
                'paid' => true,
                'payment_reference' => 'fake_pi_'.Str::lower(Str::random(24)),
                'tax_cents' => $taxCents,
                'total_cents' => (int) $checkout->subtotal_cents + (int) $checkout->shipping_cents + $taxCents,
                'customer' => json_encode($customer->toArray(), JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);

        if ($paid !== 1) {
            throw new LogicException('That payment page was closed or paid at the same moment.');
        }

        return self::queueMessage(GatewayEventKind::CheckoutCompleted, $reference);
    }

    /** The page closes by itself, unpaid. Returns the message's number. */
    public static function expire(string $reference): int
    {
        $checkout = self::checkout($reference);

        $expired = DB::table('fake_gateway_checkouts')->where('id', $checkout->id)
            ->where('status', CheckoutStatus::Open->value)->where('paid', false)
            ->update(['status' => CheckoutStatus::Expired->value, 'updated_at' => now()]);

        if ($expired !== 1) {
            throw new LogicException('Only an open, unpaid payment page expires.');
        }

        return self::queueMessage(GatewayEventKind::CheckoutExpired, $reference);
    }

    /**
     * A refund made in the provider's dashboard. Returns the message's number.
     *
     * @param  int|null  $amountCents  Null for all that is left.
     */
    public static function refund(string $reference, ?int $amountCents = null, RefundState $state = RefundState::Succeeded): int
    {
        $checkout = self::checkout($reference);

        if (! (bool) $checkout->paid) {
            throw new LogicException('Only a paid checkout can be refunded.');
        }

        $left = (int) $checkout->total_cents - (int) DB::table('fake_gateway_refunds')
            ->where('fake_gateway_checkout_id', $checkout->id)
            ->where('status', RefundState::Succeeded->value)
            ->sum('amount_cents');
        $amountCents ??= $left;

        if ($amountCents < 1 || $amountCents > $left) {
            throw new LogicException('A refund is of something, and of no more than was paid and not yet refunded.');
        }

        DB::table('fake_gateway_refunds')->insert([
            'fake_gateway_checkout_id' => $checkout->id,
            'reference' => 'fake_re_'.Str::lower(Str::random(24)),
            'amount_cents' => $amountCents,
            'status' => $state->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return self::queueMessage(GatewayEventKind::RefundChanged, $reference);
    }

    /** The buyer's bank disputes the payment. Returns the message's number. */
    public static function dispute(string $reference): int
    {
        $checkout = self::checkout($reference);

        if (! (bool) $checkout->paid) {
            throw new LogicException('Only a payment can be disputed.');
        }

        DB::table('fake_gateway_checkouts')->where('id', $checkout->id)->update(['disputed' => true, 'updated_at' => now()]);

        return self::queueMessage(GatewayEventKind::PaymentDisputed, $reference);
    }

    /** The payment's own reference, once the page was paid. */
    public static function paymentReferenceOf(string $reference): ?string
    {
        $payment = self::checkout($reference)->payment_reference;

        return is_string($payment) ? $payment : null;
    }

    // Messages ---------------------------------------------------------------

    /**
     * The messages made so far, oldest first: their numbers and kinds.
     *
     * @return list<array{id: int, event_id: string, kind: string, deliveries: int}>
     */
    public static function messages(?string $reference = null): array
    {
        $rows = DB::table('fake_gateway_messages')
            ->when($reference !== null, fn ($query) => $query->where('fake_gateway_checkout_id', self::checkout((string) $reference)->id))
            ->orderBy('id')->get(['id', 'event_id', 'kind', 'deliveries']);

        $messages = [];

        foreach ($rows as $row) {
            $messages[] = [
                'id' => (int) $row->id,
                'event_id' => (string) $row->event_id,
                'kind' => (string) $row->kind,
                'deliveries' => (int) $row->deliveries,
            ];
        }

        return $messages;
    }

    /**
     * A message as it goes over the wire, signed now: its exact bytes and
     * its signature header. Call again to deliver it again.
     *
     * @return array{body: string, signature: string, event_id: string}
     */
    public static function signed(int $messageId): array
    {
        $message = DB::table('fake_gateway_messages')->where('id', $messageId)->first()
            ?? throw new InvalidArgumentException('The fake gateway made no such message.');

        DB::table('fake_gateway_messages')->where('id', $messageId)->increment('deliveries');

        return [
            'body' => (string) $message->body,
            'signature' => FakeGateway::sign((string) $message->body),
            'event_id' => (string) $message->event_id,
        ];
    }

    // For the fake gateway itself --------------------------------------------

    /**
     * The next script for an operation, used up by being taken; null when
     * there is none and the gateway behaves.
     *
     * @param  list<string>  $except  Behaviours that cannot apply to this call; such a script is left for a later one.
     *
     * @internal
     */
    public static function take(string $operation, array $except = []): ?string
    {
        $scripts = DB::table('fake_gateway_scripts')->where('operation', $operation)
            ->when($except !== [], fn ($query) => $query->whereNotIn('behaviour', $except))
            ->orderBy('id')->get();

        foreach ($scripts as $script) {
            if ($script->remaining === null) {
                return (string) $script->behaviour;
            }

            // Conditional, so that two processes never both use the last one.
            $taken = DB::table('fake_gateway_scripts')->where('id', $script->id)->where('remaining', '>', 0)
                ->update(['remaining' => DB::raw('remaining - 1'), 'updated_at' => now()]);

            if ($taken === 1) {
                DB::table('fake_gateway_scripts')->where('id', $script->id)->where('remaining', 0)->delete();

                return (string) $script->behaviour;
            }
        }

        return null;
    }

    /**
     * The facts of a checkout as the fake gateway states them now, with
     * whatever it was told to misstate; null if it knows no such checkout.
     *
     * @internal
     */
    public static function factsOf(string $reference): ?CheckoutFacts
    {
        $checkout = DB::table('fake_gateway_checkouts')->where('reference', $reference)->first();

        if ($checkout === null) {
            return null;
        }

        $refunds = DB::table('fake_gateway_refunds')->where('fake_gateway_checkout_id', $checkout->id)->orderBy('id')->get()
            ->map(fn (stdClass $refund): RefundFact => new RefundFact(
                (string) $refund->reference,
                (int) $refund->amount_cents,
                RefundState::from((string) $refund->status),
            ))->all();

        $customer = is_string($checkout->customer) ? json_decode($checkout->customer, true) : null;
        $stated = [
            'subtotal_cents' => (int) $checkout->subtotal_cents,
            'shipping_cents' => (int) $checkout->shipping_cents,
            'tax_cents' => (int) $checkout->tax_cents,
            'total_cents' => (int) $checkout->total_cents,
            'currency' => (string) $checkout->currency,
            'order_reference' => (string) $checkout->order_reference,
            'paid' => (bool) $checkout->paid,
            'status' => (string) $checkout->status,
            ...array_intersect_key(self::misstatedOf($checkout), array_flip(self::MISSTATABLE)),
        ];

        // As Stripe does: what tax and what total, only once it was paid.
        // Until then they are not stated at all, unless told to misstate.
        if (! (bool) $checkout->paid) {
            $stated = [...$stated, 'tax_cents' => null, 'total_cents' => null, ...array_intersect_key(self::misstatedOf($checkout), array_flip(self::MISSTATABLE))];
        }

        $amount = fn (string $key): ?int => $stated[$key] === null ? null : (int) $stated[$key];

        return new CheckoutFacts(
            reference: (string) $checkout->reference,
            status: CheckoutStatus::from((string) $stated['status']),
            paid: (bool) $stated['paid'],
            subtotalCents: $amount('subtotal_cents'),
            shippingCents: $amount('shipping_cents'),
            taxCents: $amount('tax_cents'),
            totalCents: $amount('total_cents'),
            currency: (string) $stated['currency'],
            orderReference: (string) $stated['order_reference'],
            refunds: array_values($refunds),
            // Only a completed page has a buyer's details to state.
            customer: (bool) $checkout->paid && is_array($customer) ? CustomerFacts::fromArray($customer) : null,
            paymentReference: is_string($checkout->payment_reference) ? $checkout->payment_reference : null,
            disputed: (bool) $checkout->disputed,
            // What it really took, whatever it was told to misstate.
            takenCents: (bool) $checkout->paid ? (int) $checkout->total_cents : null,
        );
    }

    /**
     * What the fake payment page shows of a checkout and where it sends
     * the buyer afterwards (App\Http\Controllers\Shop\FakeGatewayController);
     * null if the fake gateway knows no such checkout.
     *
     * @return array{order: string, lines: list<array<string, mixed>>, subtotalCents: int, shippingCents: int, open: bool, paid: bool, closesAt: string, successUrl: string, cancelUrl: string}|null
     */
    public static function pageOf(string $reference): ?array
    {
        $checkout = DB::table('fake_gateway_checkouts')->where('reference', $reference)->first();

        if ($checkout === null) {
            return null;
        }

        $lines = json_decode((string) $checkout->lines, true);

        return [
            'order' => (string) $checkout->order_reference,
            'lines' => is_array($lines) ? array_values(array_filter($lines, is_array(...))) : [],
            'subtotalCents' => (int) $checkout->subtotal_cents,
            'shippingCents' => (int) $checkout->shipping_cents,
            'open' => $checkout->status === CheckoutStatus::Open->value && ! (bool) $checkout->paid,
            'paid' => (bool) $checkout->paid,
            'closesAt' => (string) $checkout->closes_at,
            'successUrl' => (string) $checkout->success_url,
            'cancelUrl' => (string) $checkout->cancel_url,
        ];
    }

    /**
     * Make a message stating the checkout's facts as they are now. Returns
     * its number.
     *
     * @internal
     */
    public static function queueMessage(GatewayEventKind $kind, string $reference): int
    {
        $facts = self::factsOf($reference) ?? throw new LogicException('The fake gateway knows no checkout by that reference.');
        $eventId = 'fake_evt_'.Str::lower(Str::random(24));

        return (int) DB::table('fake_gateway_messages')->insertGetId([
            'event_id' => $eventId,
            'kind' => $kind->value,
            'fake_gateway_checkout_id' => self::checkout($reference)->id,
            'body' => json_encode([
                'id' => $eventId,
                'kind' => $kind->value,
                'created' => now()->getTimestamp(),
                'reference' => $reference,
                'payment_reference' => $facts->paymentReference,
                'facts' => [...$facts->toStoredArray(), 'customer' => $facts->customer?->toArray()],
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** A buyer who does not exist, at an address that does not either. */
    public static function madeUpBuyer(): CustomerFacts
    {
        return new CustomerFacts(
            email: 'ada.example@example.com',
            name: 'Ada Example',
            shippingName: 'Ada Example',
            line1: '1 Example Street',
            line2: null,
            city: 'Exampleville',
            state: 'IL',
            postalCode: '00000',
            country: 'US',
        );
    }

    private static function checkout(string $reference): stdClass
    {
        return DB::table('fake_gateway_checkouts')->where('reference', $reference)->first()
            ?? throw new InvalidArgumentException('The fake gateway knows no checkout by that reference.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function misstatedOf(stdClass $checkout): array
    {
        $misstated = is_string($checkout->misstated ?? null) ? json_decode($checkout->misstated, true) : null;

        return is_array($misstated) ? $misstated : [];
    }
}
