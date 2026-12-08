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
use App\Payments\Fake\FakeGateway;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Payments\Fake\ProcessStopped;
use App\Payments\GatewayEventKind;
use App\Shop\Checkout\LineRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * The address the payment gateway posts its messages to (plan section 6,
 * "The webhook"; the rows of section 7 about forged, repeated, reordered
 * and interrupted messages).
 */
class PaymentMessagesTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop(shippingCents: 1500);
        Event::fake([OrderPaid::class, OrderNotCompleted::class, OrderRefunded::class, OrderNeedsAttention::class]);
    }

    private function waitingOrder(): Order
    {
        return $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale(12000)->id));
    }

    public function test_a_signed_message_is_stored_applied_and_marked_applied_together(): void
    {
        $order = $this->waitingOrder();
        $message = Control::pay($this->referenceOf($order));

        $response = $this->deliver($message);

        $response->assertOk()->assertExactJson(['received' => true]);
        // No session, no cookie: the sender is known by its signature alone.
        $this->assertSame([], $response->headers->getCookies());
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        $stored = PaymentEvent::query()->sole();
        $this->assertSame(['fake', Control::signed($message)['event_id'], GatewayEventKind::CheckoutCompleted, $this->referenceOf($order), 0], [
            $stored->gateway, $stored->event_id, $stored->kind, $stored->reference, $stored->attempts,
        ]);
        $this->assertTrue($stored->isApplied());
        // What is kept of it holds nothing about the buyer.
        $kept = (string) json_encode($stored->payload);
        foreach (['Ada', 'ada.example', 'Example Street', 'Exampleville', '00000', 'customer'] as $hers) {
            $this->assertStringNotContainsString($hers, $kept);
        }
    }

    /** Section 7: "A forged message is posted to the webhook". */
    public function test_a_forged_message_is_refused_on_its_signature_before_anything_is_read_or_written(): void
    {
        $order = $this->waitingOrder();
        $signed = Control::signed(Control::pay($this->referenceOf($order)));
        $forged = str_replace($this->referenceOf($order), 'fake_cs_another_page_entirely', $signed['body']);
        config(['shop.fake.secret' => 'the-real-local-secret']);
        $wrongKey = 't='.now()->getTimestamp().',v1='.hash_hmac('sha256', now()->getTimestamp().'.'.$signed['body'], 'not-the-secret');
        $old = FakeGateway::sign($signed['body'], now()->subMinutes(10)->getTimestamp());

        DB::enableQueryLog();

        foreach ([
            'no signature' => [$signed['body'], null],
            'an empty signature' => [$signed['body'], ''],
            'a signature of other bytes' => [$forged, FakeGateway::sign($signed['body'])],
            'a signature made with another secret' => [$signed['body'], $wrongKey],
            'a signature made with the application\'s old default secret' => [$signed['body'], $signed['signature']],
            'a signature too old' => [$signed['body'], $old],
            'not a signature' => [$signed['body'], 'paid=true'],
            'nothing at all' => ['', null],
        ] as $what => [$body, $signature]) {
            $this->postMessage($body, $signature)->assertStatus(400)->assertExactJson(['received' => false]);
        }

        // Nothing was written, and nothing of the shop's was even read.
        $shops = fn (): array => array_column(array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/payment_events|orders|checkouts|reservations|artworks|fake_gateway/', $query['query']) === 1), 'query');
        $this->assertSame([], $shops());
        $this->assertSame(0, PaymentEvent::query()->count());
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        Event::assertNothingDispatched();

        // The same bytes with their true signature are believed: and
        // then the same log does show the shop's tables, so the check
        // above could have failed.
        DB::flushQueryLog();
        $this->postMessage($signed['body'], FakeGateway::sign($signed['body']))->assertOk();
        $this->assertNotSame([], $shops(), 'a believed message reads and writes the shop\'s tables, and the log sees it');
        DB::disableQueryLog();
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
    }

    /** Section 7: "The same message arrives twice". */
    public function test_the_same_message_arriving_twice_is_applied_once(): void
    {
        $order = $this->waitingOrder();
        $message = Control::pay($this->referenceOf($order));

        $this->deliver($message)->assertOk();
        $appliedAt = PaymentEvent::query()->sole()->applied_at;
        $this->travel(5)->seconds();
        // Stored and applied: answered, and left alone, without a word to the gateway.
        Control::script('facts', Control::UNREACHABLE, times: null);
        $this->deliver($message)->assertOk()->assertExactJson(['received' => true]);
        $this->deliver($message)->assertOk();

        $this->assertSame(1, PaymentEvent::query()->count());
        $this->assertTrue($appliedAt?->equalTo(PaymentEvent::query()->sole()->applied_at));
        $this->assertSame([ReservationState::Taken], $order->reservations()->pluck('state')->all());
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    /** Section 7: "Messages arrive out of order". */
    public function test_messages_in_any_order_bring_the_order_to_where_the_gateway_says_it_stands(): void
    {
        // A refund's message before the payment's own.
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);
        $paid = Control::pay($reference);
        $refunded = Control::refund($reference, 2500);

        $this->deliver($refunded)->assertOk();
        $this->assertSame([PaymentState::PartlyRefunded, 2500], [$order->refresh()->payment_state, $order->refundedCents()]);
        $this->assertNotNull($order->paid_at);
        $this->deliver($paid)->assertOk();
        $this->assertSame([PaymentState::PartlyRefunded, 2500], [$order->refresh()->payment_state, $order->refundedCents()]);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        Event::assertDispatchedTimes(OrderRefunded::class, 1);

        // An "expired" message that arrives after "paid": paid is not undone.
        $piece = $this->pieceForSale();
        $other = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $this->deliver(Control::pay($this->referenceOf($other)))->assertOk();
        $this->deliver(Control::queueMessage(GatewayEventKind::CheckoutExpired, $this->referenceOf($other)))->assertOk();
        $this->assertSame([PaymentState::Paid, Availability::Sold], [$other->refresh()->payment_state, $piece->refresh()->availability]);

        // A "completed" message that arrives after the page was closed
        // unpaid: the gateway, asked, says expired, and that is what holds.
        $third = $this->waitingOrder();
        $this->deliver(Control::expire($this->referenceOf($third)))->assertOk();
        $this->deliver(Control::queueMessage(GatewayEventKind::CheckoutCompleted, $this->referenceOf($third)))->assertOk();
        $this->assertSame(PaymentState::NotCompleted, $third->refresh()->payment_state);
        $this->assertFalse($third->needsAttention());
        $this->assertSame(0, PaymentEvent::query()->whereNull('applied_at')->count());
    }

    public function test_what_is_applied_is_what_the_gateway_says_now_never_the_messages_own_contents(): void
    {
        // The message says "paid, in full, for this order". By the time it
        // arrives the gateway states another amount.
        $order = $this->waitingOrder();
        $message = Control::pay($this->referenceOf($order));
        Control::misstate($this->referenceOf($order), ['subtotal_cents' => 100, 'total_cents' => 1600]);

        $this->deliver($message)->assertOk();

        $this->assertSame([PaymentState::Waiting, AttentionReason::AmountMismatch], [$order->refresh()->payment_state, $order->attention_reason]);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());
        $this->assertTrue(PaymentEvent::query()->sole()->isApplied());
        Event::assertNotDispatched(OrderPaid::class);
        Event::assertDispatchedTimes(OrderNeedsAttention::class, 1);
    }

    /**
     * Section 7: "A message is received and the application stops before
     * its effects commit".
     */
    public function test_a_message_stored_but_never_applied_is_applied_when_it_comes_again(): void
    {
        $order = $this->waitingOrder();
        $message = Control::pay($this->referenceOf($order));
        $signed = Control::signed($message);

        // Stored, and then the application stopped: exactly what the first
        // delivery leaves behind when it dies before its effects commit.
        $event = app(FakeGateway::class)->readMessage($signed['body'], $signed['signature']);
        $stored = PaymentEvent::keep('fake', $event);
        $this->assertFalse($stored->isApplied());
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);

        // Its identifier is known. It is not passed over for that.
        $this->deliver($message)->assertOk();

        $this->assertSame(1, PaymentEvent::query()->count());
        $this->assertTrue($stored->fresh()?->isApplied());
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    public function test_a_message_that_cannot_be_applied_is_kept_and_the_gateway_is_told_to_send_it_again(): void
    {
        $order = $this->waitingOrder();
        $message = Control::pay($this->referenceOf($order));
        Control::script('facts', Control::UNREACHABLE, times: 2);

        // The gateway cannot be asked what is true now: not applied on the
        // message's own word, and not answered as if it had been.
        $this->deliver($message)->assertStatus(503)->assertExactJson(['received' => false]);
        $this->deliver($message)->assertStatus(503);

        $stored = PaymentEvent::query()->sole();
        $this->assertSame([false, 2, 'The payment provider could not be asked about it.'], [$stored->isApplied(), $stored->attempts, $stored->last_error]);
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());

        $this->deliver($message)->assertOk();

        $stored->refresh();
        $this->assertSame([true, null], [$stored->isApplied(), $stored->last_error]);
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    public function test_a_failure_while_applying_says_nothing_of_the_buyer_and_leaves_nothing_half_done(): void
    {
        $order = $this->waitingOrder();
        $message = Control::pay($this->referenceOf($order));
        // The application fails in the middle of the change, after the
        // order and its hold were changed and the buyer's details written.
        Order::updated(function (Order $changed): void {
            if ($changed->email !== null) {
                throw new ProcessStopped('Stopped while writing to '.$changed->email.' at '.$changed->shipping_line1);
            }
        });

        $this->deliver($message)->assertStatus(503);

        $stored = PaymentEvent::query()->sole();
        $this->assertSame([false, 1, 'The site failed while applying it (ProcessStopped).'], [$stored->isApplied(), $stored->attempts, $stored->last_error]);
        // All of it was undone together.
        $order->refresh();
        $this->assertSame([PaymentState::Waiting, null, null], [$order->payment_state, $order->email, $order->paid_at]);
        $this->assertSame(CheckoutState::Open, $this->checkoutOf($order)->state);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());
        Event::assertNotDispatched(OrderPaid::class);
    }

    public function test_a_message_the_shop_has_no_use_for_is_noted_and_finished(): void
    {
        $body = '{"id":"fake_evt_other","kind":"customer.updated","created":'.now()->getTimestamp().',"reference":"fake_cs_whatever"}';

        $this->postMessage($body, FakeGateway::sign($body))->assertOk();
        $this->postMessage($body, FakeGateway::sign($body))->assertOk();

        $stored = PaymentEvent::query()->sole();
        $this->assertSame([GatewayEventKind::Other, true], [$stored->kind, $stored->isApplied()]);
    }

    /**
     * A page the site made and never recorded (plan section 5): its first
     * word arrives as a message about a reference no checkout has.
     */
    public function test_a_message_about_a_page_that_was_never_recorded_recovers_it_with_the_key_and_is_applied(): void
    {
        $piece = $this->pieceForSale();
        $key = (string) Str::uuid();
        Control::script('open', Control::STOP_AFTER_MAKING);
        try {
            $this->pressPay([LineRequest::original($piece->id)], $key);
        } catch (ProcessStopped) {
        }
        $order = Order::query()->where('submission_key', $key)->firstOrFail();
        $this->assertNull($this->checkoutOf($order)->gateway_reference);
        $page = (string) DB::table('fake_gateway_checkouts')->value('reference');

        $this->deliver(Control::expire($page))->assertOk();

        $this->assertSame([CheckoutState::Closed, $page], [$this->checkoutOf($order)->state, $this->referenceOf($order)]);
        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->assertTrue(PaymentEvent::query()->sole()->isApplied());
    }

    public function test_a_message_about_a_page_that_is_not_this_sites_is_finished_and_a_payment_in_an_orders_name_needs_attention(): void
    {
        $gateway = app(FakeGateway::class);
        $order = $this->waitingOrder();
        $page = fn (string $number, string $key) => $gateway->openCheckout(new CheckoutRequest(
            $key, $number, [new CheckoutLine('Something else', 5000, 1)], 0, 'USD', 'US',
            CarbonImmutable::now()->addMinutes(40), 'https://shop.example.test/a', 'https://shop.example.test/b',
        ))->reference;

        // Nothing to do with any order here.
        $this->deliver(Control::pay($page('7777-0000', 'co_someone_elses')))->assertOk();
        // Paid, in the name of an order of this site, on a page it never made.
        $this->deliver(Control::pay($page($order->number, 'co_not_this_orders_key')))->assertOk();

        $this->assertSame(0, PaymentEvent::query()->whereNull('applied_at')->count());
        $order->refresh();
        $this->assertSame([PaymentState::Waiting, AttentionReason::WrongOrder], [$order->payment_state, $order->attention_reason]);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());
        $this->assertSame(1, Order::query()->count());
        Event::assertNotDispatched(OrderPaid::class);
        Event::assertDispatchedTimes(OrderNeedsAttention::class, 1);
    }

    public function test_the_address_is_one_per_gateway_and_the_fake_gateways_does_not_exist_in_production(): void
    {
        $order = $this->waitingOrder();
        $signed = Control::signed(Control::pay($this->referenceOf($order)));

        // Stripe's does not exist where Stripe is not set up (StripeInTheShopTest
        // has it set up); no other name is an address at all.
        $this->postMessage($signed['body'], $signed['signature'], 'stripe')->assertNotFound();
        $this->postMessage($signed['body'], $signed['signature'], 'paypal')->assertNotFound();
        $this->get('/payments/fake/messages')->assertNotFound();

        $this->app->detectEnvironment(fn () => 'production');
        try {
            // Whatever the routes say, no fake gateway can be made there…
            $this->postMessage($signed['body'], $signed['signature'])->assertNotFound();
            // …and registered there, the routes do not name it.
            require base_path('routes/payments.php');
            Route::getRoutes()->refreshNameLookups();
            $this->assertSame('stripe', Route::getRoutes()->getByName('payments.messages')?->wheres['gateway']);
            $this->postMessage($signed['body'], $signed['signature'])->assertNotFound();
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }

        $this->assertSame(0, PaymentEvent::query()->count());
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
    }

    public function test_only_messages_whose_signature_fails_are_limited_and_a_true_one_is_never_kept_out(): void
    {
        config(['shop.messages.max_bytes' => 2000, 'shop.messages.refused_per_minute' => 3]);
        $long = '{"id":"fake_evt_long","kind":"other","created":'.now()->getTimestamp().',"padding":"'.str_repeat('x', 2000).'"}';

        $this->postMessage($long, FakeGateway::sign($long))->assertStatus(413);
        $this->assertSame(0, PaymentEvent::query()->count());

        $body = '{"id":"fake_evt_fine","kind":"other","created":'.now()->getTimestamp().'}';
        // Somebody floods the address with forgeries, from what looks like
        // the very address the gateway's messages come from (behind a
        // proxy, every sender looks the same).
        foreach ([400, 400, 400, 429, 429] as $status) {
            $this->postMessage('forged', 't=1,v1='.str_repeat('0', 64))->assertStatus($status);
        }
        $this->assertSame(0, PaymentEvent::query()->count());

        // The gateway's own messages still get in, however many.
        foreach (range(1, 8) as $ignored) {
            $this->postMessage($body, FakeGateway::sign($body))->assertOk();
        }
        $this->assertSame(1, PaymentEvent::query()->count());
    }

    public function test_a_forged_message_is_refused_before_the_database_or_the_cache_is_touched(): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        Cache::spy();

        $this->postMessage('{"id":"fake_evt_forged","kind":"other","created":1}', 't=1,v1='.str_repeat('0', 64))->assertStatus(400);

        $this->assertSame(0, $queries, 'The database was asked something before the signature was checked.');
        // The only use of the cache is counting the refusal, afterwards.
        Cache::shouldNotHaveReceived('get');
    }
}
