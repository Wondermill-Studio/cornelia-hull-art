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
use App\Models\User;
use App\Payments\Fake\FakeGateway;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Payments\Fake\ProcessStopped;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\Closing;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\Reconcile;
use App\Shop\Checkout\ReconcileReport;
use App\Shop\Checkout\StartStatus;
use App\Shop\PrintStock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * Closing a checkout, and the reconciliation run (plan section 5,
 * "Closing"; section 6, "Reconciliation"; the rows of section 7 about a
 * hold whose time has passed).
 *
 * The rule under test throughout: what an order holds is given up only on
 * the gateway's word that its page is closed, never because time passed.
 */
class ReconcilePaymentsTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop(shippingCents: 1500);
        Event::fake([OrderPaid::class, OrderNotCompleted::class, OrderRefunded::class, OrderNeedsAttention::class]);
    }

    private function reconcile(?int $batch = null): ReconcileReport
    {
        return app(Reconcile::class)->run($batch);
    }

    /** Section 7: "The page expires unpaid" (reconciliation's own question). */
    public function test_an_open_checkout_is_left_alone_until_its_time_and_margin_have_passed_and_then_closed_at_the_gateway(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));

        // 35 minutes of page, 5 of margin.
        $this->travel(39)->minutes();
        $report = $this->reconcile();
        $this->assertSame([0, 0, true], [$report->closed, $report->paid, $report->isClean()]);
        $this->assertSame(CheckoutState::Open, $this->checkoutOf($order)->state);
        $this->assertSame('open', DB::table('fake_gateway_checkouts')->value('status'));

        $this->travel(2)->minutes();
        $report = $this->reconcile();

        $this->assertSame([1, 0, true], [$report->closed, $report->paid, $report->isClean()]);
        // Closed at the gateway, which can no longer take the payment…
        $this->assertSame('expired', DB::table('fake_gateway_checkouts')->value('status'));
        // …and only then here.
        $this->assertSame([CheckoutState::Closed, PaymentState::NotCompleted], [$this->checkoutOf($order)->state, $order->refresh()->payment_state]);
        $this->assertNotNull($this->checkoutOf($order)->last_checked_at);
        $this->assertSame([ReservationState::Released], $order->reservations()->pluck('state')->all());
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        Event::assertDispatchedTimes(OrderNotCompleted::class, 1);

        // A second run, and the gateway's own "expired" message arriving
        // afterwards, change nothing more.
        $this->assertSame(0, $this->reconcile()->closed);
        $this->deliver(Control::messages($this->referenceOf($order))[0]['id'])->assertOk();
        Event::assertDispatchedTimes(OrderNotCompleted::class, 1);
    }

    /** Section 7: "Payment is confirmed late, after the hold's time has passed". */
    public function test_a_payment_confirmed_late_is_still_the_buyers_because_time_alone_released_nothing(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));

        // The hold's time passes. The buyer paid in the page's last moment
        // and the gateway's word has not arrived; nor can it be asked yet.
        $this->travel(44)->minutes();
        Control::pay($this->referenceOf($order), late: true);
        Control::script('close', Control::UNREACHABLE);
        $this->assertFalse($this->reconcile()->isClean());
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());
        // Nobody else could take the piece meanwhile.
        $this->assertSame(StartStatus::Changed, $this->pressPay([LineRequest::original($piece->id)])->status);

        // The site asks to close the page; the gateway says it was paid.
        $report = $this->reconcile();

        $this->assertSame([1, 0, true], [$report->paid, $report->closed, $report->isClean()]);
        $this->assertSame([PaymentState::Paid, 'Ada Example'], [$order->refresh()->payment_state, $order->name]);
        $this->assertSame([ReservationState::Taken], $order->reservations()->pluck('state')->all());
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        Event::assertNotDispatched(OrderNotCompleted::class);

        // Its message, later still: nothing more.
        $this->deliver(Control::messages($this->referenceOf($order))[0]['id'])->assertOk();
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    /** Section 7: "The gateway cannot be reached when a hold's time has passed". */
    public function test_when_the_gateway_cannot_be_reached_the_hold_is_kept_retried_and_brought_to_attention_after_a_set_time(): void
    {
        $piece = $this->pieceForSale();
        $size = $this->printOf($this->pieceForSale(), stock: 1);
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id), LineRequest::print($size->id));
        Control::script('close', Control::UNREACHABLE, times: null);

        $this->travel(41)->minutes();
        $report = $this->reconcile();

        $this->assertSame(['Order '.$order->number.': the payment provider could not be asked to close its payment page; what it holds is kept.'], $report->unsettled);
        $this->assertSame([0, 0], [$report->closed, $report->paid]);
        $kept = function () use ($order, $piece, $size): void {
            $this->assertSame([PaymentState::Waiting, CheckoutState::Open], [$order->refresh()->payment_state, $this->checkoutOf($order)->state]);
            $this->assertSame([ReservationState::Held, ReservationState::Held], $order->reservations()->pluck('state')->all());
            $this->assertSame(Availability::OnHold, $piece->refresh()->availability);
            $this->assertSame(1, PrintStock::reserved($size->id));
        };
        $kept();
        $this->assertFalse($order->needsAttention());

        // Retried on every run, for as long as it takes; never released.
        $this->travel(60)->minutes();
        $this->assertCount(1, $this->reconcile()->unsettled);
        $kept();
        $this->assertFalse($order->needsAttention());
        Event::assertNotDispatched(OrderNeedsAttention::class);

        // Two hours past its closing time: a person is told, once.
        $this->travel(60)->minutes();
        $this->reconcile();
        $kept();
        $this->assertSame([true, AttentionReason::HeldTooLong], [$order->needsAttention(), $order->attention_reason]);
        $this->travel(20)->minutes();
        $this->reconcile();
        $kept();
        Event::assertDispatchedTimes(OrderNeedsAttention::class, 1);

        // From then on it is asked about less often, not each minute…
        $asked = $this->checkoutOf($order)->last_checked_at;
        $this->travel(5)->minutes();
        $this->assertTrue($this->reconcile()->isClean());
        $this->assertTrue($asked?->equalTo($this->checkoutOf($order)->last_checked_at));

        // …and when the gateway answers again, it is settled as usual.
        Control::behave();
        $this->travel(15)->minutes();
        $this->assertSame(1, $this->reconcile()->closed);
        $this->assertSame([PaymentState::NotCompleted, Availability::Available], [$order->refresh()->payment_state, $piece->refresh()->availability]);
        $this->assertSame(0, PrintStock::reserved($size->id));
        // What happened stays on the order, for her to read.
        $this->assertSame(AttentionReason::HeldTooLong, $order->attention_reason);
    }

    /**
     * Section 5: "The visitor has given up, and a 'starting' checkout is
     * still unsettled".
     */
    public function test_a_starting_checkout_whose_visitor_gave_up_is_recovered_with_its_key_and_closed_at_the_gateway(): void
    {
        $piece = $this->pieceForSale();
        Control::script('open', Control::UNKNOWN_AFTER_MAKING);
        $order = $this->pressPay([LineRequest::original($piece->id)])->order;
        $this->assertNotNull($order);

        // For the first minutes it is hers to retry.
        $this->travel(4)->minutes();
        $this->assertTrue($this->reconcile()->isClean());
        $this->assertSame(CheckoutState::Starting, $this->checkoutOf($order)->state);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());

        $this->travel(2)->minutes();
        $report = $this->reconcile();

        $this->assertSame([1, true], [$report->closed, $report->isClean()]);
        $page = DB::table('fake_gateway_checkouts')->sole();
        $this->assertSame('expired', $page->status);
        $this->assertSame([CheckoutState::Closed, $page->reference], [$this->checkoutOf($order)->state, $this->referenceOf($order)]);
        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
    }

    public function test_a_starting_checkout_for_which_no_page_was_ever_made_is_settled_by_the_gateways_refusal(): void
    {
        $piece = $this->pieceForSale();
        Control::script('open', Control::NO_ANSWER);
        $order = $this->pressPay([LineRequest::original($piece->id)])->order;
        $this->assertNotNull($order);

        // Asked again later with the same request, the gateway will not
        // make a page that is to close so soon: none exists, none ever will.
        $this->travel(6)->minutes();
        $this->assertSame(1, $this->reconcile()->closed);

        $this->assertSame(0, DB::table('fake_gateway_checkouts')->count());
        $this->assertSame([CheckoutState::Failed, PaymentState::NotCompleted], [$this->checkoutOf($order)->state, $order->refresh()->payment_state]);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
    }

    public function test_a_starting_checkout_is_kept_for_as_long_as_the_gateway_does_not_answer(): void
    {
        $piece = $this->pieceForSale();
        Control::script('open', Control::NO_ANSWER, times: null);
        $order = $this->pressPay([LineRequest::original($piece->id)])->order;
        $this->assertNotNull($order);

        $this->travel(50)->minutes();
        $this->assertCount(1, $this->reconcile()->unsettled);
        $this->assertSame([CheckoutState::Starting, PaymentState::Waiting], [$this->checkoutOf($order)->state, $order->refresh()->payment_state]);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());
        $this->assertFalse($order->needsAttention());

        $this->travel(2)->hours();
        $this->reconcile();
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());
        $this->assertSame(AttentionReason::HeldTooLong, $order->refresh()->attention_reason);
    }

    /**
     * Section 7: "A message is received and the application stops before
     * its effects commit" (reconciliation's part).
     */
    public function test_stored_messages_that_were_never_applied_are_applied_by_the_run(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $signed = Control::signed(Control::pay($this->referenceOf($order)));
        $stored = PaymentEvent::keep('fake', app(FakeGateway::class)->readMessage($signed['body'], $signed['signature']));

        // One this young belongs to the request that is applying it.
        $this->assertSame(0, $this->reconcile()->messagesApplied);
        $this->assertFalse($stored->fresh()?->isApplied());

        $this->travel(31)->seconds();
        Control::script('facts', Control::UNREACHABLE);
        $report = $this->reconcile();
        $this->assertSame(0, $report->messagesApplied);
        $this->assertStringContainsString('is not applied yet: The payment provider could not be asked about it.', $report->unsettled[0]);

        // Its next turn is a minute on, not at once.
        $this->assertSame(0, $this->reconcile()->messagesApplied);
        $this->travel(61)->seconds();
        $report = $this->reconcile();

        $this->assertSame([1, true], [$report->messagesApplied, $report->isClean()]);
        $this->assertTrue($stored->fresh()?->isApplied());
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        $this->assertSame(0, $this->reconcile()->messagesApplied);
    }

    public function test_a_run_takes_up_a_limited_number_least_recently_checked_first_and_one_failure_does_not_stop_it(): void
    {
        $orders = [];
        foreach (range(1, 3) as $ignored) {
            $orders[] = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        }
        $this->travel(41)->minutes();
        Control::script('close', Control::UNREACHABLE, times: 1);

        // Two of three; the first cannot be closed and is reported.
        $report = $this->reconcile(batch: 2);
        $this->assertSame([1, 1], [$report->closed, count($report->unsettled)]);
        $this->assertSame(
            [PaymentState::Waiting, PaymentState::NotCompleted, PaymentState::Waiting],
            array_map(fn (Order $order) => $order->refresh()->payment_state, $orders),
        );

        // The next run starts with the one never asked about.
        $report = $this->reconcile(batch: 1);
        $this->assertSame(1, $report->closed);
        $this->assertSame(PaymentState::NotCompleted, $orders[2]->refresh()->payment_state);

        $this->assertSame(1, $this->reconcile()->closed);
        $this->assertSame(PaymentState::NotCompleted, $orders[0]->refresh()->payment_state);
        Event::assertDispatchedTimes(OrderNotCompleted::class, 3);
    }

    public function test_one_orders_payment_can_be_checked_again_by_hand(): void
    {
        $reconcile = app(Reconcile::class);
        $piece = $this->pieceForSale(12000);
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $untouched = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));

        // Still open, and its time not come: asked, and left open.
        $report = $reconcile->order($order);
        $this->assertSame([0, 0, true], [$report->paid, $report->closed, $report->isClean()]);
        $this->assertSame('open', DB::table('fake_gateway_checkouts')->where('reference', $this->referenceOf($order))->value('status'));

        // Paid at the gateway; the message never came.
        Control::pay($this->referenceOf($order));
        Control::pay($this->referenceOf($untouched));
        $this->assertSame(1, $reconcile->order($order)->paid);
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        $this->assertSame(PaymentState::Waiting, $untouched->refresh()->payment_state);

        // Refunded in the provider's dashboard; that message never came either.
        Control::refund($this->referenceOf($order), 1000);
        $this->assertTrue($reconcile->order($order)->isClean());
        $this->assertSame([PaymentState::PartlyRefunded, 1000], [$order->refresh()->payment_state, $order->refundedCents()]);
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);

        // A page that was never recorded is recovered, not closed.
        Control::script('open', Control::STOP_AFTER_MAKING);
        $key = (string) Str::uuid();
        try {
            $this->pressPay([LineRequest::original($this->pieceForSale()->id)], $key);
        } catch (ProcessStopped) {
        }
        $lost = Order::query()->where('submission_key', $key)->firstOrFail();
        $this->assertSame(1, $reconcile->order($lost)->recovered);
        $this->assertSame(CheckoutState::Open, $this->checkoutOf($lost)->state);

        // The gateway cannot be asked: said, and nothing changed.
        Control::script('facts', Control::UNREACHABLE);
        $this->assertSame(['Order '.$untouched->number.': the payment provider could not be asked about it.'], $reconcile->order($untouched)->unsettled);
        $this->assertSame(PaymentState::Waiting, $untouched->refresh()->payment_state);
    }

    public function test_the_studio_cancelling_an_unpaid_order_closes_it_at_the_gateway_first(): void
    {
        $close = app(CloseCheckout::class);
        $editor = User::factory()->create();
        $piece = $this->pieceForSale();

        // The gateway cannot be reached: not cancelled, nothing given up.
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        Control::script('close', Control::UNREACHABLE);
        $this->assertSame(Closing::Kept, $close->cancel($order, $editor));
        $this->assertNull($order->refresh()->cancelled_at);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());

        // Closed there, then here, and marked cancelled, by whom.
        $this->assertSame(Closing::Closed, $close->cancel($order, $editor));
        $order->refresh();
        $this->assertSame([PaymentState::NotCompleted, $editor->id], [$order->payment_state, $order->cancelled_by]);
        $this->assertNotNull($order->cancelled_at);
        $this->assertSame('expired', DB::table('fake_gateway_checkouts')->where('reference', $this->referenceOf($order))->value('status'));
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->assertSame(Closing::NothingToClose, $close->cancel($order, $editor));

        // It turns out to have been paid a moment before: the payment
        // stands, and nothing is cancelled.
        $paid = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        Control::pay($this->referenceOf($paid));
        $this->assertSame(Closing::Paid, $close->cancel($paid, $editor));
        $paid->refresh();
        $this->assertSame([PaymentState::Paid, null], [$paid->payment_state, $paid->cancelled_at]);
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);
        $this->assertSame(Closing::NothingToClose, $close->close($paid));

        // Paid, but not what the order says: neither cancelled nor paid.
        $wrong = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        Control::pay($this->referenceOf($wrong));
        Control::misstate($this->referenceOf($wrong), ['currency' => 'EUR']);
        $this->assertSame(Closing::NeedsAttention, $close->cancel($wrong, $editor));
        $this->assertSame([PaymentState::Waiting, null, AttentionReason::CurrencyMismatch], [
            $wrong->refresh()->payment_state, $wrong->cancelled_at, $wrong->attention_reason,
        ]);
        $this->assertSame([ReservationState::Held], $wrong->reservations()->pluck('state')->all());
    }

    public function test_the_command_runs_each_minute_and_says_what_it_did_without_a_word_about_a_buyer(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'shop:reconcile'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);

        $paid = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $stuck = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $this->travel(41)->minutes();
        Control::pay($this->referenceOf($paid), late: true);
        Control::script('close', Control::UNREACHABLE);
        // Asked in the order of their rows: the first cannot be asked
        // about, the second is closed.
        $this->assertSame(1, Artisan::call('shop:reconcile'));
        $output = Artisan::output();

        $this->assertStringContainsString('Payments checked: 0 stored message(s) applied, 0 payment page(s) recovered, 0 order(s) found paid, 1 closed unpaid, 1 not settled.', $output);
        $this->assertStringContainsString('Order '.$paid->number.': the payment provider could not be asked to close its payment page', $output);
        $this->assertSame(PaymentState::NotCompleted, $stuck->refresh()->payment_state);

        $this->assertSame(0, Artisan::call('shop:reconcile'));
        $output .= Artisan::output();
        $this->assertStringContainsString('1 order(s) found paid, 0 closed unpaid, 0 not settled.', $output);
        $this->assertSame('Ada Example', $paid->refresh()->name);
        foreach (['Ada', 'example.com', 'Example Street', 'Exampleville'] as $hers) {
            $this->assertStringNotContainsString($hers, $output);
        }

        $this->assertSame(0, Artisan::call('shop:reconcile', ['--order' => $stuck->number]));
        $this->assertSame(1, Artisan::call('shop:reconcile', ['--order' => '0000-0000']));
        $this->assertStringContainsString('There is no order with that number.', Artisan::output());
        $this->assertSame(PaymentState::Paid, $paid->refresh()->payment_state);
    }
}
