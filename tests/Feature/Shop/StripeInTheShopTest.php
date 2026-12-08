<?php

namespace Tests\Feature\Shop;

use App\Enums\AttentionReason;
use App\Enums\Availability;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\ReservationState;
use App\Events\Shop\OrderNeedsAttention;
use App\Events\Shop\OrderNotCompleted;
use App\Events\Shop\OrderPaid;
use App\Events\Shop\OrderRefunded;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Payments\CheckoutLine;
use App\Payments\CheckoutRequest;
use App\Payments\GatewayEventKind;
use App\Payments\RefusalCode;
use App\Payments\TaxStrategy;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\Reconcile;
use App\Shop\Checkout\StartStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Shop\FakeStripe;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * The shop with Stripe as its gateway, end to end inside the application:
 * the same checkout, message, reconciliation and closing code the fake
 * gateway is tested with (plan section 7), now through
 * App\Payments\Stripe against a stand-in for Stripe's API
 * (Tests\Support\Shop\FakeStripe). Nothing here calls Stripe, and it
 * verifies nothing about Stripe itself: that is docs/stripe.md's checklist.
 */
class StripeInTheShopTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheShop;

    private FakeStripe $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop(shippingCents: 1500);
        config([
            'shop.gateway' => null,
            'shop.stripe.secret' => FakeStripe::KEY,
            'shop.stripe.webhook_secret' => FakeStripe::WEBHOOK_SECRET,
        ]);
        $this->stripe = FakeStripe::install();
        Event::fake([OrderPaid::class, OrderNotCompleted::class, OrderRefunded::class, OrderNeedsAttention::class]);
    }

    protected function tearDown(): void
    {
        $faults = $this->stripe->faults;
        $inside = $this->stripe->insideTransaction;
        parent::tearDown();

        $this->assertSame([], $faults, 'the stand-in for Stripe failed by itself');
        $this->assertSame([], $inside, 'Stripe was called with a database transaction open');
    }

    private function waitingOrder(int $priceCents = 12000): Order
    {
        return $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale($priceCents)->id));
    }

    /**
     * @param  array{id: string, body: string, signature: string}  $event
     * @return TestResponse<Response>
     */
    private function post_(array $event): TestResponse
    {
        return $this->call('POST', '/payments/stripe/messages', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $event['signature']], $event['body']);
    }

    public function test_a_buyer_is_sent_to_stripes_page_pays_and_the_order_is_hers(): void
    {
        $start = $this->pressPay([LineRequest::original($this->pieceForSale(12000)->id)]);

        $this->assertSame(StartStatus::PayAt, $start->status);
        $order = $start->order;
        $this->assertNotNull($order);
        $checkout = $this->checkoutOf($order);
        $this->assertSame(['stripe', CheckoutState::Open], [$checkout->gateway, $checkout->state]);
        $this->assertStringStartsWith('cs_test_FAKE', (string) $checkout->gateway_reference);
        $this->assertSame($this->stripe->sessions[$checkout->gateway_reference]['url'], $checkout->page_url);

        // What Stripe was told the order is: its number, amounts, the buyer's own page to come back to.
        $session = $this->stripe->sessions[$checkout->gateway_reference];
        $this->assertSame([$order->number, 12000, 1500, 'usd'], [$session['client_reference_id'], $session['amount_subtotal'], $session['_shipping'], $session['currency']]);
        $this->assertSame($checkout->closes_at->getTimestamp(), $session['expires_at']);

        $payment = $this->stripe->pay($checkout->gateway_reference);
        $event = $this->stripe->sessionEvent('checkout.session.completed', $checkout->gateway_reference);
        $this->post_($event)->assertOk()->assertExactJson(['received' => true]);

        $order->refresh();
        $this->assertSame([PaymentState::Paid, 12000, 1500, 0, 13500], [$order->payment_state, $order->subtotal_cents, $order->shipping_cents, $order->tax_cents, $order->total_cents]);
        $this->assertSame(['buyer@example.test', 'Made Up Recipient', '1 Made Up Road', 'US'], [$order->email, $order->shipping_name, $order->shipping_line1, $order->shipping_country]);
        $this->assertSame([CheckoutState::Paid, $payment], [$this->checkoutOf($order)->state, $this->checkoutOf($order)->payment_reference]);
        Event::assertDispatchedTimes(OrderPaid::class, 1);

        // What is kept of the message holds nothing about the buyer and no page's address.
        $stored = PaymentEvent::query()->sole();
        $this->assertSame(['stripe', $event['id'], GatewayEventKind::CheckoutCompleted, $checkout->gateway_reference], [$stored->gateway, $stored->event_id, $stored->kind, $stored->reference]);
        $kept = (string) json_encode($stored->payload);
        foreach (['Made Up', 'buyer@example.test', 'Testville', 'checkout.stripe.com'] as $hers) {
            $this->assertStringNotContainsString($hers, $kept);
        }

        // The same message again changes nothing.
        $this->post_($event)->assertOk();
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    public function test_tax_worked_out_by_stripe_is_recorded_with_the_order(): void
    {
        config(['shop.tax.strategy' => 'gateway']);
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);

        parse_str($this->stripe->requests[0]['body'], $form);
        $this->assertSame('true', $form['automatic_tax']['enabled']);

        $this->stripe->pay($reference, taxCents: 1114);
        $this->post_($this->stripe->sessionEvent('checkout.session.completed', $reference))->assertOk();

        $order->refresh();
        $this->assertSame([PaymentState::Paid, 1114, 14614], [$order->payment_state, $order->tax_cents, $order->total_cents]);
        $this->assertFalse($order->needsAttention());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: AttentionReason}>
     */
    public static function whatDoesNotAddUp(): array
    {
        return [
            'a discount the site never gave' => [['amount_total' => 12500, 'total_details' => ['amount_discount' => 1000, 'amount_shipping' => 1500, 'amount_tax' => 0]], AttentionReason::AmountMismatch],
            'another amount for the lines' => [['amount_subtotal' => 100, 'amount_total' => 1600], AttentionReason::AmountMismatch],
            'another shipping' => [['shipping_cost' => ['amount_subtotal' => 0, 'amount_tax' => 0, 'amount_total' => 0], 'amount_total' => 12000], AttentionReason::AmountMismatch],
            'shipping not stated' => [['shipping_cost' => null], AttentionReason::AmountMismatch],
            'tax not stated' => [['total_details' => null], AttentionReason::AmountMismatch],
            'no total' => [['amount_total' => null], AttentionReason::AmountMismatch],
            'another currency' => [['currency' => 'eur'], AttentionReason::CurrencyMismatch],
            'another order' => [['client_reference_id' => '0000-0000', 'metadata' => []], AttentionReason::WrongOrder],
            'no order named' => [['client_reference_id' => null, 'metadata' => []], AttentionReason::WrongOrder],
        ];
    }

    /**
     * @param  array<string, mixed>  $wrong
     */
    #[DataProvider('whatDoesNotAddUp')]
    public function test_a_payment_that_does_not_add_up_is_brought_to_a_person_and_never_marked_paid(array $wrong, AttentionReason $reason): void
    {
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);
        $payment = $this->stripe->pay($reference, changes: $wrong);

        if (isset($wrong['amount_total'])) {
            // The payment itself agrees with the page here; what it says alone is another test.
            $this->stripe->intents[$payment]['amount'] = $wrong['amount_total'];
        }

        if (isset($wrong['currency'])) {
            $this->stripe->intents[$payment]['currency'] = $wrong['currency'];
        }

        $this->post_($this->stripe->sessionEvent('checkout.session.completed', $reference))->assertOk();

        $order->refresh();
        $this->assertSame([PaymentState::Waiting, $reason], [$order->payment_state, $order->attention_reason]);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all(), 'the piece stays held');
        Event::assertNotDispatched(OrderPaid::class);
    }

    public function test_a_charge_for_another_amount_than_the_page_states_is_brought_to_a_person(): void
    {
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);
        $payment = $this->stripe->pay($reference);
        $this->stripe->intents[$payment]['amount'] = 100;

        $this->post_($this->stripe->sessionEvent('checkout.session.completed', $reference))->assertOk();

        $this->assertSame([PaymentState::Waiting, AttentionReason::AmountMismatch], [$order->refresh()->payment_state, $order->attention_reason]);
    }

    public function test_a_charge_in_another_currency_than_the_page_states_is_brought_to_a_person(): void
    {
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);
        $payment = $this->stripe->pay($reference);
        $this->stripe->intents[$payment]['currency'] = 'eur';

        $this->post_($this->stripe->sessionEvent('checkout.session.completed', $reference))->assertOk();

        $this->assertSame([PaymentState::Waiting, AttentionReason::CurrencyMismatch], [$order->refresh()->payment_state, $order->attention_reason]);
    }

    public function test_a_page_that_expires_unpaid_gives_the_piece_back(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $reference = $this->referenceOf($order);

        $this->travel(36)->minutes();
        $this->post_($this->stripe->sessionEvent('checkout.session.expired', $reference))->assertOk();

        $this->assertSame([PaymentState::NotCompleted, CheckoutState::Closed], [$order->refresh()->payment_state, $this->checkoutOf($order)->state]);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
    }

    public function test_a_message_that_says_expired_about_a_page_that_was_paid_is_settled_by_what_stripe_states_now(): void
    {
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);

        // Made while the page was open, delivered late, after the payment.
        $late = $this->stripe->event('checkout.session.expired', [...$this->stripe->sessions[$reference], 'status' => 'expired']);
        $this->stripe->pay($reference);

        $this->post_($late)->assertOk();
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
    }

    /**
     * The review of Phase 5, M4(a). Where the page and the payment
     * disagree about the amount, the total is "not stated" (D-200), so
     * "all of it was given back" could never be worked out and the order
     * held its piece for ever. What the payment itself says was taken is
     * a fact of its own.
     */
    public function test_a_payment_that_disagrees_with_its_page_closes_once_all_that_was_taken_is_given_back(): void
    {
        $piece = $this->pieceForSale(12000);
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $reference = $this->referenceOf($order);
        $intent = $this->stripe->pay($reference);
        // The payment took more than the page says.
        $this->stripe->intents[$intent] = [...$this->stripe->intents[$intent], 'amount' => 20000, 'amount_received' => 20000,
            'latest_charge' => [...$this->stripe->intents[$intent]['latest_charge'], 'amount' => 20000, 'amount_captured' => 20000]];
        $this->post_($this->stripe->sessionEvent('checkout.session.completed', $reference))->assertOk();

        $this->assertSame([PaymentState::Waiting, AttentionReason::AmountMismatch], [$order->refresh()->payment_state, $order->attention_reason]);
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);

        // Part of it back: still held.
        $part = $this->stripe->refund($reference, 13500);
        app(Reconcile::class)->order($order);
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state, 'what the page says is not what was taken');
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);

        // All of it back.
        $this->stripe->refund($reference, 6500);
        app(Reconcile::class)->order($order);

        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        $this->assertSame(CheckoutState::Closed, $this->checkoutOf($order)->state);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->assertTrue($order->needsAttention());
        $this->assertNotSame('', $part);
    }

    public function test_refunds_made_in_stripes_dashboard_are_followed(): void
    {
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);
        $this->stripe->pay($reference);
        $this->post_($this->stripe->sessionEvent('checkout.session.completed', $reference))->assertOk();

        $part = $this->stripe->refund($reference, 3500, 'pending');
        $this->post_($this->stripe->refundEvent('refund.created', $part))->assertOk();
        $this->assertSame([PaymentState::Paid, 0], [$order->refresh()->payment_state, $order->refundedCents()]);

        $this->stripe->changeRefund($part, 'succeeded');
        $this->post_($this->stripe->refundEvent('refund.updated', $part))->assertOk();
        $this->assertSame([PaymentState::PartlyRefunded, 3500], [$order->refresh()->payment_state, $order->refundedCents()]);

        // Cancelled in the dashboard after it showed as gone through.
        $this->stripe->changeRefund($part, 'canceled');
        $this->post_($this->stripe->refundEvent('refund.failed', $part))->assertOk();
        // The refund no longer counts; the order is not quietly put back, and a person is told.
        $this->assertSame([PaymentState::PartlyRefunded, 0], [$order->refresh()->payment_state, $order->refundedCents()]);
        $this->assertSame(AttentionReason::Other, $order->attention_reason);

        $rest = $this->stripe->refund($reference, 13500, 'succeeded');
        // The older kind of message, about the charge, names the same payment.
        $this->post_($this->stripe->event('charge.refunded', $this->stripe->intents[$this->stripe->sessions[$reference]['payment_intent']]['latest_charge']))->assertOk();
        $this->assertSame([PaymentState::Refunded, 13500], [$order->refresh()->payment_state, $order->refundedCents()]);
        $this->assertNotSame('', $rest);
    }

    public function test_a_dispute_is_brought_to_a_person(): void
    {
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);
        $this->stripe->pay($reference);
        $this->post_($this->stripe->sessionEvent('checkout.session.completed', $reference))->assertOk();

        $this->stripe->dispute($reference);
        $this->post_($this->stripe->disputeEvent('charge.dispute.created', $reference))->assertOk();

        $this->assertSame(AttentionReason::Disputed, $order->refresh()->attention_reason);
        $this->assertSame(PaymentState::Paid, $order->payment_state);
    }

    public function test_a_forged_altered_or_stale_message_is_refused_and_changes_nothing(): void
    {
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);
        $this->stripe->pay($reference);
        $true = $this->stripe->sessionEvent('checkout.session.completed', $reference);

        foreach ([
            'another secret' => [...$true, 'signature' => FakeStripe::signature($true['body'], 'whsec_NOTTHESECRET', now()->getTimestamp())],
            'altered bytes' => [...$true, 'body' => str_replace('complete', 'Complete', $true['body'])],
            'too old' => [...$true, 'signature' => FakeStripe::signature($true['body'], FakeStripe::WEBHOOK_SECRET, now()->subMinutes(6)->getTimestamp())],
            'no signature' => [...$true, 'signature' => ''],
        ] as $what => $event) {
            $this->post_($event)->assertStatus(400)->assertExactJson(['received' => false]);
        }

        $this->assertSame(0, PaymentEvent::query()->count());
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);

        // The fake gateway's signature is nothing to Stripe's address, nor Stripe's to the fake's.
        $this->call('POST', '/payments/fake/messages', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $true['signature'], 'HTTP_X_FAKE_GATEWAY_SIGNATURE' => $true['signature']], $true['body'])->assertStatus(400);

        $this->post_($true)->assertOk();
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
    }

    public function test_a_message_is_not_marked_received_while_stripe_cannot_be_asked_and_is_applied_when_it_comes_again(): void
    {
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);
        $this->stripe->pay($reference);
        $event = $this->stripe->sessionEvent('checkout.session.completed', $reference);

        $this->stripe->script('retrieve', 503);
        $this->post_($event)->assertStatus(503);
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);

        $this->post_($event)->assertOk();
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
    }

    public function test_stripes_address_does_not_exist_where_stripe_is_not_set_up(): void
    {
        $order = $this->waitingOrder();
        $event = $this->stripe->sessionEvent('checkout.session.completed', $this->referenceOf($order));

        config(['shop.stripe.webhook_secret' => null]);
        $this->post_($event)->assertNotFound();

        config(['shop.stripe.webhook_secret' => FakeStripe::WEBHOOK_SECRET, 'shop.stripe.secret' => null]);
        $this->post_($event)->assertNotFound();
    }

    // Starting, and what reconciliation does with it ---------------------------

    /**
     * The review of Phase 5, L1: the ways of paying and the tax code were
     * read from the settings of the moment, and the email from the order,
     * on every repeat. A change between the first send and the repeat
     * changed the bytes under the same key, which Stripe refuses.
     */
    public function test_a_repeat_sends_the_same_bytes_whatever_the_settings_and_the_orders_email_have_become(): void
    {
        config(['shop.tax.strategy' => 'gateway', 'shop.stripe.payment_methods' => ['card'], 'shop.stripe.tax_code' => 'txcd_99999999']);
        $this->stripe->script('create', 'lost');
        $start = $this->pressPay([LineRequest::original($this->pieceForSale()->id)]);
        $order = $start->order;
        $this->assertNotNull($order);

        config(['shop.stripe.payment_methods' => ['card', 'link'], 'shop.stripe.tax_code' => 'txcd_00000000']);
        DB::table('orders')->where('id', $order->id)->update(['email' => 'changed@example.test']);
        app(Reconcile::class)->order($order);

        $posts = $this->stripe->requestsTo('POST', '#/v1/checkout/sessions\z#');
        $this->assertGreaterThanOrEqual(2, count($posts));
        $this->assertSame($posts[0]['body'], $posts[1]['body'], 'the same bytes under the same key');
        $this->assertStringContainsString('txcd_99999999', $posts[1]['body']);
        $this->assertStringNotContainsString('changed%40example.test', $posts[1]['body']);
    }

    public function test_the_stored_request_keeps_the_email_it_was_first_made_with(): void
    {
        $request = new CheckoutRequest('key-1', 'CH-1', [new CheckoutLine('A piece', 100, 1)], 0, 'USD', 'US', CarbonImmutable::now()->addHour(),
            'https://example.test/a', 'https://example.test/b', TaxStrategy::None, 'first@example.test', ['payment_methods' => ['card']]);

        $again = CheckoutRequest::fromStoredArray($request->toStoredArray(), 'changed@example.test');

        $this->assertNotNull($again);
        $this->assertSame('first@example.test', $again->customerEmail);
        $this->assertSame(['payment_methods' => ['card']], $again->options);
        $this->assertSame($request->fingerprint(), $again->fingerprint());
    }

    public function test_a_lost_answer_keeps_the_hold_and_the_page_is_found_again_with_the_same_key(): void
    {
        $piece = $this->pieceForSale();
        $this->stripe->script('create', 'lost');
        $start = $this->pressPay([LineRequest::original($piece->id)]);
        $order = $start->order;
        $this->assertNotNull($order);

        $this->assertSame(CheckoutState::Starting, $this->checkoutOf($order)->state);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());
        $this->assertCount(1, $this->stripe->sessions, 'Stripe made the page; the site never heard');

        // Minutes later the site asks again, with the same key and the same bytes.
        $this->travel(6)->minutes();
        app(Reconcile::class)->run();

        $posts = $this->stripe->requestsTo('POST', '#/v1/checkout/sessions\z#');
        $this->assertGreaterThanOrEqual(2, count($posts));
        $this->assertSame([$posts[0]['body'], $posts[0]['key']], [$posts[1]['body'], $posts[1]['key']]);
        $this->assertCount(1, $this->stripe->sessions, 'and no second page');

        // Her visit had ended: the page found is closed at Stripe, and only then is the piece given back.
        $this->assertSame('expired', $this->stripe->sessions[$this->referenceOf($order)]['status']);
        $this->assertSame([CheckoutState::Closed, PaymentState::NotCompleted], [$this->checkoutOf($order)->state, $order->refresh()->payment_state]);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
    }

    public function test_a_page_paid_while_the_site_did_not_know_of_it_is_found_and_the_order_is_paid(): void
    {
        $piece = $this->pieceForSale();
        $this->stripe->script('create', 'lost');
        $order = $this->pressPay([LineRequest::original($piece->id)])->order;
        $this->assertNotNull($order);
        $reference = (string) array_key_first($this->stripe->sessions);

        // However it came about: paid, a day later, the key long forgotten.
        $this->stripe->pay($reference);
        $this->travel(25)->hours();
        $this->stripe->forgetKeys();
        app(Reconcile::class)->run();

        $this->assertCount(1, $this->stripe->sessions);
        $this->assertCount(1, $this->stripe->requestsTo('POST', '#/v1/checkout/sessions\z#'), 'nothing is posted once the time has passed');
        $this->assertSame($reference, $this->referenceOf($order));
        $this->assertNull($this->checkoutOf($order)->page_url);
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);
    }

    public function test_a_page_that_was_never_made_is_settled_only_by_stripes_own_word(): void
    {
        $piece = $this->pieceForSale();
        // Stripe answers 500, and remembers that answer with the key.
        $this->stripe->instead = fn () => Http::response(['error' => ['type' => 'api_error', 'message' => 'made up']], 500);
        $order = $this->pressPay([LineRequest::original($piece->id)])->order;
        $this->assertNotNull($order);

        $this->travel(20)->minutes();
        app(Reconcile::class)->run();
        $this->assertSame([CheckoutState::Starting, PaymentState::Waiting], [$this->checkoutOf($order)->state, $order->refresh()->payment_state]);
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);

        // Its time passes; Stripe lists no page for it.
        $this->stripe->instead = null;
        $this->travel(15)->minutes();
        app(Reconcile::class)->run();

        $checkout = $this->checkoutOf($order);
        $this->assertSame([CheckoutState::Failed, RefusalCode::NeverMade, null], [$checkout->state, $checkout->failure_code, $checkout->gateway_reference]);
        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->assertCount(0, $this->stripe->sessions);
    }

    public function test_an_open_page_past_its_time_is_closed_at_stripe_before_anything_is_released(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $reference = $this->referenceOf($order);

        // Stripe cannot be reached: time alone releases nothing.
        $this->travel(44)->minutes();
        $this->stripe->script('expire', 'no_answer');
        $this->stripe->script('retrieve', 'no_answer', 5);
        $this->stripe->sessions[$reference]['expires_at'] += 3600; // not yet expired by itself, as far as Stripe says
        app(Reconcile::class)->run();
        $this->assertSame([PaymentState::Waiting, Availability::OnHold], [$order->refresh()->payment_state, $piece->refresh()->availability]);

        $this->stripe->script('retrieve', 'no_answer', 0);
        $this->travel(2)->minutes();
        $this->stripe->instead = null;
        // (whatever is left of the script is used up; then Stripe answers)
        for ($i = 0; $i < 6 && $order->refresh()->payment_state === PaymentState::Waiting; $i++) {
            app(Reconcile::class)->run();
            $this->travel(2)->minutes();
        }

        $this->assertSame('expired', $this->stripe->sessions[$reference]['status']);
        $this->assertSame([PaymentState::NotCompleted, Availability::Available], [$order->refresh()->payment_state, $piece->refresh()->availability]);
    }

    public function test_cancelling_an_order_whose_page_was_just_paid_keeps_the_payment(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $this->stripe->pay($this->referenceOf($order));

        app(CloseCheckout::class)->cancel($order);

        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);
    }

    public function test_a_page_stripe_no_longer_knows_is_for_a_person_and_never_taken_as_closed(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        unset($this->stripe->sessions[$this->referenceOf($order)]);

        $this->travel(44)->minutes();
        app(Reconcile::class)->run();

        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        $this->assertSame(AttentionReason::PageNotFound, $order->attention_reason);
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);
    }

    public function test_complete_and_not_paid_keeps_the_hold_and_tells_a_person(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $reference = $this->referenceOf($order);
        $this->stripe->completeUnpaid($reference, 'processing');

        $this->post_($this->stripe->sessionEvent('checkout.session.completed', $reference))->assertOk();
        $this->assertSame([PaymentState::Waiting, AttentionReason::PaymentIncomplete], [$order->refresh()->payment_state, $order->attention_reason]);
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);

        // It fails, and its page's time is over: now it is closed, unpaid.
        $this->travel(44)->minutes();
        $this->stripe->completeUnpaid($reference, 'requires_payment_method', ['last_payment_error' => ['code' => 'made_up']]);
        $this->post_($this->stripe->sessionEvent('checkout.session.async_payment_failed', $reference))->assertOk();

        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
    }

    public function test_nothing_of_stripes_reaches_the_log_in_the_course_of_an_order(): void
    {
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message.' '.json_encode($message->context);
        });

        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);
        $this->stripe->script('retrieve', 500);
        $this->stripe->pay($reference);
        $event = $this->stripe->sessionEvent('checkout.session.completed', $reference);
        $this->post_($event);
        $this->post_([...$event, 'signature' => 'nonsense']);
        $this->post_($event)->assertOk();
        $this->stripe->script('expire', 500);
        app(CloseCheckout::class)->cancel($order);

        $all = implode("\n", $logged);
        foreach (['sk_test_', 'whsec_', 'PLACEHOLDER', 'checkout.stripe.com', 'buyer@example.test', 'Made Up'] as $never) {
            $this->assertStringNotContainsString($never, $all, $never);
        }
    }
}
