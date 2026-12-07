<?php

namespace Tests\Feature\Shop;

use App\Enums\AttentionReason;
use App\Enums\Availability;
use App\Enums\CheckoutState;
use App\Enums\OrderOrigin;
use App\Enums\PaymentState;
use App\Enums\QuoteState;
use App\Events\Shop\OrderNeedsAttention;
use App\Events\Shop\OrderNotCompleted;
use App\Events\Shop\OrderPaid;
use App\Events\Shop\OrderRefunded;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\Quote;
use App\Models\User;
use App\Payments\CheckoutFacts;
use App\Payments\CheckoutStatus;
use App\Payments\Fake\FakeGateway;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Payments\GatewayEventKind;
use App\Shop\Checkout\Applied;
use App\Shop\Checkout\ApplyPayment;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\CheckoutStart;
use App\Shop\Checkout\CheckoutSubmission;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\Closing;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\Opening;
use App\Shop\Checkout\Reconcile;
use App\Shop\Checkout\StartCheckout;
use App\Shop\Checkout\StartStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * What an independent review of the shop's first two work packages found
 * (its findings R-1 to R-6, R-10, R-12 and D-1, named in each test). None
 * was a double sale or a payment marked on wrong facts. They are about
 * things that stopped the machinery, or left a person untold. Each test
 * states what the plan or the owner's requirements promise, and failed
 * while its finding stood.
 */
class ShopKeepsGoingTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop(shippingCents: 1500);
        Event::fake([OrderPaid::class, OrderNotCompleted::class, OrderRefunded::class, OrderNeedsAttention::class]);
    }

    /**
     * FINDING R-1. `payment_events.attempts` is an unsigned SMALLINT and
     * PaymentEvent::noteFailure() adds one without limit. A message that
     * can never be applied is retried each minute; after 65,535 failures
     * (45.5 days) the UPDATE itself fails, ReceiveMessage::settle() ("never
     * throws") throws, and Reconcile::run() dies before it reaches a single
     * checkout: from then on no payment page is closed, no late payment is
     * found and no hold is ever given up, every minute, for ever.
     */
    public function test_a_message_that_has_failed_65535_times_does_not_stop_the_reconciliation_run(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));

        PaymentEvent::query()->create([
            'gateway' => 'fake',
            'event_id' => 'evt_review_poison',
            'kind' => 'checkout_completed',
            // The fake gateway cannot be asked about a page it does not know.
            'reference' => 'fake_cs_that_nobody_knows',
            'payload' => [],
            'received_at' => now()->subDays(46),
            'attempts' => 65535,
        ]);

        $this->travel(37)->minutes();
        $report = app(Reconcile::class)->run();

        $this->assertSame(1, $report->closed, 'The run did not get as far as the checkout that was due.');
        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
    }

    /**
     * FINDING R-2. Reconcile takes the least recently checked first, and
     * "never checked" before all. CloseCheckout::close() notes the check
     * (touchChecked) only after the gateway object was obtained and
     * answered; when Gateways::named() refuses, or anything throws inside
     * closeUnpaid(), the row keeps `last_checked_at = NULL` and stays at
     * the head of every run. `shop.reconcile.batch` such rows shut every
     * other checkout out for good. Shown here with a batch of one.
     */
    public function test_a_checkout_that_cannot_be_asked_about_does_not_keep_the_others_from_their_turn(): void
    {
        $stuck = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $fine = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        // A checkout whose gateway cannot be had as the site is configured now.
        DB::table('checkouts')->where('order_id', $stuck->id)->update(['gateway' => 'stripe']);

        $this->travel(37)->minutes();

        foreach (range(1, 5) as $ignored) {
            app(Reconcile::class)->run(batch: 1);
            $this->travel(1)->minutes();
        }

        $this->assertSame(PaymentState::NotCompleted, $fine->refresh()->payment_state, 'Five runs, and the checkout behind the stuck one was never looked at.');
    }

    /**
     * FINDING R-3. Order::raiseAttention() keeps the first open reason and
     * drops any later one without a word. An order already flagged "held
     * too long, the provider cannot be reached" that then turns out to have
     * been PAID with amounts that do not add up keeps the old, harmless
     * sentence ("the site keeps trying"); no second OrderNeedsAttention is
     * fired, so nothing tells the studio that money was taken. Requirement:
     * "Incorrect amounts ... " must reach a person.
     */
    public function test_a_graver_reason_for_attention_is_not_swallowed_by_an_older_open_one(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $reference = $this->referenceOf($order);
        Control::script('close', Control::UNREACHABLE, times: null);

        $this->travel(31 + 121)->minutes();
        app(Reconcile::class)->run();
        $this->assertSame(AttentionReason::HeldTooLong, $order->refresh()->attention_reason);

        // The buyer had paid in the page's last moment; the gateway took the wrong amount.
        Control::pay($reference, late: true);
        Control::misstate($reference, ['subtotal_cents' => 100, 'total_cents' => 1600]);
        Control::behave();
        $this->travel(16)->minutes();
        app(Reconcile::class)->run();

        $order->refresh();
        $this->assertSame(PaymentState::Waiting, $order->payment_state);
        $this->assertSame(AttentionReason::AmountMismatch, $order->attention_reason, 'The studio still reads: '.$order->attention_note);
        Event::assertDispatchedTimes(OrderNeedsAttention::class, 2);
    }

    /**
     * FINDING R-4 (for work package 7; the guard is in package 2's code).
     * Plan section 9: "A quote can have one order that is paid or being
     * paid. The database enforces it; a second press of the link goes to
     * the same order." The database does enforce it, but StartCheckout only
     * knows how to turn a unique violation into "the same order" for the
     * submission key: a second form (a new key) for the same quote throws
     * a raw UniqueConstraintViolationException instead.
     */
    public function test_a_second_form_for_the_same_quote_goes_to_the_same_order(): void
    {
        $quote = Quote::factory()->create();
        $press = fn (): mixed => app(StartCheckout::class)->start(new CheckoutSubmission(
            (string) Str::uuid(),
            [LineRequest::madeToOrder($quote->title, $quote->price_cents)],
            origin: OrderOrigin::Quote,
            quoteId: $quote->id,
            customerEmail: 'buyer@example.test',
        ));

        $first = $press();
        $this->assertSame(StartStatus::PayAt, $first->status);

        $second = $press();

        $this->assertSame($first->order?->id, $second->order?->id);
        $this->assertSame([StartStatus::PayAt, $first->payAt], [$second->status, $second->payAt]);
        $this->assertSame(1, Order::query()->where('quote_id', $quote->id)->count());

        // And the quote is paid in the same transaction as its order.
        $this->assertNotNull($first->order);
        $this->deliver(Control::pay($this->referenceOf($first->order)))->assertOk();
        $this->assertSame([PaymentState::Paid, QuoteState::Paid], [$first->order->refresh()->payment_state, $quote->refresh()->state]);
        $this->assertFalse($first->order->needsAttention());
    }

    public function test_a_quote_withdrawn_before_its_payment_arrived_leaves_the_payment_standing_and_asks_a_person(): void
    {
        $quote = Quote::factory()->create();
        $order = app(StartCheckout::class)->start(new CheckoutSubmission(
            (string) Str::uuid(),
            [LineRequest::madeToOrder($quote->title, $quote->price_cents)],
            origin: OrderOrigin::Quote,
            quoteId: $quote->id,
        ))->order;
        $this->assertNotNull($order);
        $this->assertTrue($quote->withdraw());

        $this->deliver(Control::pay($this->referenceOf($order)))->assertOk();

        $this->assertSame([PaymentState::Paid, AttentionReason::QuoteWithdrawn], [$order->refresh()->payment_state, $order->attention_reason]);
        $this->assertSame(QuoteState::Withdrawn, $quote->refresh()->state);
    }

    /**
     * FINDING R-5, first half. A checkout left "starting" asked the
     * gateway again with a request rebuilt from the settings of the
     * moment. A setting changed in between (the site's address here; the
     * country or the tax setting just as well) made every later asking a
     * different request for the same key, which the gateway answers
     * "unknown" for ever: the original stayed on hold with no way out.
     * The request is now stored with the checkout and repeated exactly.
     */
    public function test_a_setting_changed_while_a_checkout_was_starting_does_not_strand_it(): void
    {
        $piece = $this->pieceForSale();
        Control::script('open', Control::UNKNOWN_AFTER_MAKING);
        $order = $this->pressPay([LineRequest::original($piece->id)])->order;
        $this->assertNotNull($order);
        $checkout = $this->checkoutOf($order);
        $this->assertSame(CheckoutState::Starting, $checkout->state);
        $asked = app(StartCheckout::class)->request($order, $checkout)->fingerprint();

        // Deployed in between: the site's address, the country and the tax setting changed.
        config(['app.url' => 'https://www.shop.example.test', 'shop.checkout.country' => 'CA', 'shop.tax.strategy' => 'gateway']);

        $this->assertSame($asked, app(StartCheckout::class)->request($order, $this->checkoutOf($order))->fingerprint());
        $this->assertStringNotContainsString('@', (string) json_encode($this->checkoutOf($order)->request), 'A buyer\'s email is not stored a second time.');

        // The visitor gave up; the run recovers the page with the same request and closes it.
        $this->travel(6)->minutes();
        $report = app(Reconcile::class)->run();

        $this->assertSame([1, []], [$report->closed, $report->unsettled]);
        $this->assertSame([PaymentState::NotCompleted, CheckoutState::Closed], [$order->refresh()->payment_state, $this->checkoutOf($order)->state]);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
    }

    /**
     * FINDING R-5, second half. When the gateway never gives a usable
     * answer about a "starting" checkout (with Stripe, a server error is
     * replayed for the key's whole life), nothing a person could do ended
     * it. Its page's address was never recorded and never shown to
     * anyone, so the studio may end it by hand, with a reason, once the
     * page's own time has passed (ApplyPayment::endedByStudio() says why
     * that is safe). It can never be opened afterwards, and a payment
     * that turns up for it all the same is not passed over.
     */
    public function test_a_checkout_that_was_never_offered_to_its_buyer_can_be_ended_by_the_studio_and_never_opens_again(): void
    {
        $piece = $this->pieceForSale();
        $owner = User::factory()->owner()->create();
        // A page was made; its answer was lost, and no later asking is answered.
        Control::script('open', Control::UNKNOWN_AFTER_MAKING);
        Control::script('open', Control::NO_ANSWER, times: null);
        $order = $this->pressPay([LineRequest::original($piece->id)])->order;
        $this->assertNotNull($order);
        $close = app(CloseCheckout::class);

        // Not while a page that may exist could still be paid.
        $this->travel(20)->minutes();
        $this->assertSame(Closing::Kept, $close->endUnoffered($order, $owner, 'The provider never answered.'));
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);

        foreach (range(1, 12) as $ignored) {
            $this->travel(6)->hours();
            app(Reconcile::class)->run();
        }

        // Three days on: kept, as designed, the studio told, and its ordinary cancel can do nothing.
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);
        $this->assertSame(AttentionReason::HeldTooLong, $order->refresh()->attention_reason);
        $this->assertStringContainsString('you can also end it by hand', (string) $order->attention_note);
        $this->assertSame(Closing::Kept, $close->cancel($order, $owner));

        try {
            $close->endUnoffered($order, $owner, '  ');
            $this->fail('Ended without a reason.');
        } catch (InvalidArgumentException) {
            // A reason is required.
        }

        $this->assertSame(Closing::Closed, $close->endUnoffered($order, $owner, 'The provider never answered; the buyer wrote that she gave up.'));

        $checkout = $this->checkoutOf($order);
        $this->assertSame([CheckoutState::Ended, $owner->id, 'The provider never answered; the buyer wrote that she gave up.', null],
            [$checkout->state, $checkout->ended_by, $checkout->ended_why, $checkout->gateway_reference]);
        $this->assertSame([PaymentState::NotCompleted, $owner->id], [$order->refresh()->payment_state, $order->cancelled_by]);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        Event::assertDispatched(OrderNotCompleted::class);
        $this->assertSame(Closing::NothingToClose, $close->endUnoffered($order, $owner, 'Again.'));

        // The gateway answers again. The checkout never becomes open and no page is offered.
        Control::behave();
        $this->assertSame(Opening::Refused, app(StartCheckout::class)->open($order, $checkout));
        $this->assertFalse($checkout->markOpen('fake_cs_late', 'https://shop.example.test/late'));
        $start = app(StartCheckout::class)->advance($order);
        $this->assertSame([StartStatus::NotCompleted, null], [$start->status, $start->payAt]);
        $this->assertSame(CheckoutState::Ended, $this->checkoutOf($order)->state);

        // The page that did exist turns out paid after all: found with the
        // checkout's own key when the studio checks, and brought to a person.
        $reference = (string) DB::table('fake_gateway_checkouts')->where('order_reference', $order->number)->value('reference');
        Control::pay($reference, late: true);
        $order->resolveAttention($owner, 'Ended by hand.');
        app(Reconcile::class)->order($order);

        $order->refresh();
        $this->assertSame([PaymentState::NotCompleted, AttentionReason::PaidAfterClosed, true], [$order->payment_state, $order->attention_reason, $order->needsAttention()]);
        $this->assertSame([CheckoutState::Ended, $reference], [$this->checkoutOf($order)->state, $this->checkoutOf($order)->gateway_reference]);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
    }

    /** The same payment, learnt of from the gateway's message instead. */
    public function test_a_payment_reported_for_an_order_the_studio_ended_needs_attention_and_marks_nothing_paid(): void
    {
        $piece = $this->pieceForSale();
        Control::script('open', Control::UNKNOWN_AFTER_MAKING);
        Control::script('open', Control::NO_ANSWER, times: null);
        $order = $this->pressPay([LineRequest::original($piece->id)])->order;
        $this->assertNotNull($order);
        $this->travel(40)->minutes();
        $this->assertSame(Closing::Closed, app(CloseCheckout::class)->endUnoffered($order, User::factory()->owner()->create(), 'No answer.'));

        $reference = (string) DB::table('fake_gateway_checkouts')->where('order_reference', $order->number)->value('reference');
        $this->deliver(Control::pay($reference, late: true))->assertOk();

        $order->refresh();
        $this->assertSame([PaymentState::NotCompleted, AttentionReason::PaidAfterClosed], [$order->payment_state, $order->attention_reason]);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->assertTrue(PaymentEvent::query()->sole()->isApplied());
    }

    /**
     * FINDING R-6. Reconciliation never asks the gateway about a paid
     * order again. A refund is learnt of only from its message; if that
     * message never arrives (the address not subscribed to refund
     * messages, or switched off by the provider after days of failures),
     * the order says "Paid" for ever. Requirement: "Reconciliation of
     * uncertain or incomplete payment operations"; "Partial and full
     * refunds".
     */
    public function test_a_refund_whose_message_never_arrived_is_found_by_the_reconciliation_run(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $reference = $this->referenceOf($order);
        $this->deliver(Control::pay($reference))->assertOk();
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);

        // Refunded in the provider's dashboard; the message is lost.
        Control::refund($reference);

        foreach (range(1, 8) as $ignored) {
            $this->travel(1)->days();
            app(Reconcile::class)->run();
        }

        $this->assertSame(PaymentState::Refunded, $order->refresh()->payment_state);
    }

    /** Finding R-1, the rest: a message that keeps failing is tried less often, counted to a limit, and a person is told. */
    public function test_a_message_that_keeps_failing_is_tried_less_and_less_often_and_brought_to_the_studios_attention(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $message = Control::pay($this->referenceOf($order));
        Control::script('facts', Control::UNREACHABLE, times: null);

        $this->deliver($message)->assertStatus(503);
        $stored = PaymentEvent::query()->sole();
        $this->assertSame(1, $stored->attempts);
        $this->assertEqualsWithDelta(60, now()->diffInSeconds($stored->next_attempt_at), 2);

        // Each run of the next half hour comes by; the message is asked about only when its turn has come.
        foreach (range(1, 30) as $ignored) {
            $this->travel(1)->minutes();
            app(Reconcile::class)->run();
        }

        $stored->refresh();
        $this->assertSame(5, $stored->attempts, 'After 1, 2, 4 and 8 minutes: four more tries in half an hour, not thirty.');
        $this->assertSame(AttentionReason::MessageNotApplied, $order->refresh()->attention_reason);
        $this->assertStringContainsString('has failed to apply 5 times', (string) $order->attention_note);
        $this->assertSame(PaymentState::Waiting, $order->payment_state);

        // The gateway sending it again is always tried, whatever the schedule says; and then it applies.
        Control::behave();
        $this->deliver($message)->assertOk();
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);

        // The count stops at its limit instead of overflowing its column.
        DB::table('payment_events')->where('id', $stored->id)->update(['attempts' => PaymentEvent::MOST_ATTEMPTS, 'applied_at' => null]);
        $stored->refresh()->noteFailure('Again.');
        $this->assertSame(PaymentEvent::MOST_ATTEMPTS, $stored->attempts);
        $this->assertEqualsWithDelta(360 * 60, now()->diffInSeconds($stored->next_attempt_at), 2);
    }

    /** A run is bounded, so that a slow gateway cannot make runs pile up. */
    public function test_a_run_stops_taking_up_work_at_its_limits_and_leaves_the_rest_to_the_next(): void
    {
        $first = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $second = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $this->travel(37)->minutes();

        config(['shop.reconcile.max_seconds' => 0]);
        $report = app(Reconcile::class)->run();
        $this->assertSame([0, true], [$report->closed, $report->stoppedEarly]);
        $this->assertStringContainsString('Stopped early', $report->summary());

        config(['shop.reconcile.max_seconds' => 40, 'shop.reconcile.max_asks' => 1]);
        $report = app(Reconcile::class)->run();
        $this->assertSame([1, true], [$report->closed, $report->stoppedEarly]);

        config(['shop.reconcile.max_asks' => 150]);
        $report = app(Reconcile::class)->run();
        $this->assertSame([1, false], [$report->closed, $report->stoppedEarly]);
        $this->assertSame([PaymentState::NotCompleted, PaymentState::NotCompleted], [$first->refresh()->payment_state, $second->refresh()->payment_state]);
    }

    /** Finding R-6, the rest: a dispute is a reason for attention of its own, found from its message or without it. */
    public function test_a_dispute_needs_attention_once_whether_its_message_arrives_or_not(): void
    {
        $owner = User::factory()->owner()->create();
        $piece = $this->pieceForSale();
        $withMessage = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $without = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));

        foreach ([$withMessage, $without] as $order) {
            $this->deliver(Control::pay($this->referenceOf($order)))->assertOk();
        }

        // Its message names the payment, not the checkout: found by the reference recorded when it was paid.
        $this->assertSame(Control::paymentReferenceOf($this->referenceOf($withMessage)), $this->checkoutOf($withMessage)->payment_reference);
        $dispute = Control::dispute($this->referenceOf($withMessage));
        $this->deliver($dispute)->assertOk();
        $this->deliver($dispute)->assertOk();

        $withMessage->refresh();
        $this->assertSame([PaymentState::Paid, AttentionReason::Disputed, true], [$withMessage->payment_state, $withMessage->attention_reason, $withMessage->needsAttention()]);
        $this->assertSame([null, GatewayEventKind::PaymentDisputed], [PaymentEvent::query()->latest('id')->first()?->reference, PaymentEvent::query()->latest('id')->first()?->kind]);
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);

        // The other's message is lost; the slow look at paid orders finds it a day on.
        Control::dispute($this->referenceOf($without));
        $this->travel(25)->hours();
        $report = app(Reconcile::class)->run();
        $this->assertSame(AttentionReason::Disputed, $without->refresh()->attention_reason);
        $this->assertCount(1, $report->unsettled);

        // Dealt with by a person, it is not raised again every day the gateway goes on saying it.
        $without->resolveAttention($owner, 'Answered in the dashboard.');
        $this->travel(25)->hours();
        app(Reconcile::class)->run();
        $this->assertFalse($without->refresh()->needsAttention());
        Event::assertDispatchedTimes(OrderNeedsAttention::class, 2);
    }

    /** A refund's message names the payment too; one that was stored and never applied is found by it. */
    public function test_checking_an_order_finds_its_stored_messages_by_the_payments_reference_as_well(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $this->deliver(Control::pay($this->referenceOf($order)))->assertOk();

        $signed = Control::signed(Control::refund($this->referenceOf($order), 500));
        $stored = PaymentEvent::keep('fake', app(FakeGateway::class)->readMessage($signed['body'], $signed['signature']));
        $this->assertSame([null, $this->checkoutOf($order)->payment_reference], [$stored->reference, $stored->payment_reference]);

        $report = app(Reconcile::class)->order($order);

        $this->assertSame(1, $report->messagesApplied);
        $this->assertTrue($stored->refresh()->isApplied());
        $this->assertSame(PaymentState::PartlyRefunded, $order->refresh()->payment_state);
    }

    /** "The provider knows no such checkout" is an answer, and each caller has a rule for it. */
    public function test_a_page_the_gateway_denies_knowing_releases_nothing_needs_attention_and_finishes_its_message(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));

        // A message about it, and the gateway then says it knows no such page: finished, not sent again for ever.
        $message = Control::pay($this->referenceOf($order));
        Control::script('facts', Control::NOT_FOUND);
        $this->deliver($message)->assertOk();
        $this->assertTrue(PaymentEvent::query()->sole()->isApplied());
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);

        // Asked to close it, the gateway denies the page: nothing is given up, and a person is told at once.
        Control::script('close', Control::NOT_FOUND, times: null);
        $this->travel(37)->minutes();
        $report = app(Reconcile::class)->run();

        $this->assertSame(0, $report->closed);
        $this->assertStringContainsString('needs your attention', $report->unsettled[0]);
        $this->assertSame([PaymentState::Waiting, AttentionReason::PageNotFound], [$order->refresh()->payment_state, $order->attention_reason]);
        $this->assertSame([CheckoutState::Open, Availability::OnHold], [$this->checkoutOf($order)->state, $piece->refresh()->availability]);
        $this->assertSame(Closing::NeedsAttention, app(CloseCheckout::class)->cancel($order));
    }

    /** For Stripe: a page nobody has paid may state no shipping, tax or total. Only a payment must state everything. */
    public function test_amounts_the_gateway_does_not_state_are_not_held_against_an_unpaid_page_but_a_payment_must_state_them_all(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $facts = fn (CheckoutStatus $status, bool $paid, ?int $subtotal = null, ?int $total = null): CheckoutFacts => new CheckoutFacts(
            reference: $this->referenceOf($order), status: $status, paid: $paid,
            subtotalCents: $subtotal, shippingCents: null, taxCents: null, totalCents: $total,
            currency: 'USD', orderReference: $order->number,
        );
        $payments = app(ApplyPayment::class);

        $this->assertSame(Applied::NoChange, $payments->apply('fake', $facts(CheckoutStatus::Open, false)));
        $this->assertSame(Applied::NoChange, $payments->apply('fake', $facts(CheckoutStatus::Open, false, subtotal: $order->subtotal_cents)));
        $this->assertFalse($order->refresh()->needsAttention());

        // "Paid", without saying how much: not applied.
        $this->assertSame(Applied::NeedsAttention, $payments->apply('fake', $facts(CheckoutStatus::Complete, true, subtotal: $order->subtotal_cents, total: $order->total_cents)));
        $this->assertSame([PaymentState::Waiting, AttentionReason::AmountMismatch], [$order->refresh()->payment_state, $order->attention_reason]);
        $this->assertStringContainsString('without saying how much', (string) $order->attention_note);
        $this->assertNull(CheckoutFacts::fromArray(['reference' => 'r', 'status' => 'complete', 'paid' => true, 'currency' => 'USD', 'order_reference' => 'o', 'subtotal_cents' => 1]));
        $this->assertNotNull(CheckoutFacts::fromArray(['reference' => 'r', 'status' => 'open', 'paid' => false, 'currency' => 'USD', 'order_reference' => 'o']));

        // What is stated is still checked, paid or not; and closed unpaid needs no amounts at all.
        $other = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $this->assertSame(Applied::Closed, $payments->apply('fake', new CheckoutFacts($this->referenceOf($other), CheckoutStatus::Expired, false, null, null, null, null, 'USD', $other->number)));
    }

    /** Finding R-12: the buyer is back from the payment page before the gateway's message. */
    public function test_one_order_can_be_checked_on_demand_through_the_same_code_and_only_so_often(): void
    {
        config(['shop.reconcile.on_demand_per_minute' => 2]);
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $reconcile = app(Reconcile::class);

        // Still open and unpaid: asked, and nothing changes. Twice, then no more this minute.
        Control::script('facts', Control::UNREACHABLE, times: 10);
        foreach (range(1, 5) as $ignored) {
            $this->assertSame(PaymentState::Waiting, $reconcile->checkNow($order)->payment_state);
        }
        $this->assertSame(8, (int) DB::table('fake_gateway_scripts')->value('remaining'), 'The gateway was asked twice, not five times.');

        // She pays; the message is lost. A minute later her page asks again and finds it.
        Control::behave();
        Control::pay($this->referenceOf($order));
        $this->assertSame(PaymentState::Waiting, $reconcile->checkNow($order)->payment_state);
        $this->travel(61)->seconds();
        $this->assertSame(PaymentState::Paid, $reconcile->checkNow($order)->payment_state);
        Event::assertDispatchedTimes(OrderPaid::class, 1);

        // Settled: nothing more is asked.
        Control::script('facts', Control::UNREACHABLE);
        $reconcile->checkNow($order);
        $this->assertSame(1, (int) DB::table('fake_gateway_scripts')->value('remaining'));
    }

    /** Finding D-1: one visitor cannot hold the shop for nothing. */
    public function test_one_visitor_holds_only_so_many_unpaid_orders_at_once_and_waits_before_holding_again_what_she_let_go(): void
    {
        config(['shop.holds.max_unpaid' => 2, 'shop.holds.cooldown_minutes' => 10]);
        $press = fn (?string $source, int $pieceId): CheckoutStart => app(StartCheckout::class)->start(
            new CheckoutSubmission((string) Str::uuid(), [LineRequest::original($pieceId)], source: $source),
        );
        $pieces = collect(range(1, 4))->map(fn () => $this->pieceForSale());

        $first = $press('visitor a', $pieces[0]->id);
        $this->assertSame(StartStatus::PayAt, $first->status);
        $this->assertSame(StartStatus::PayAt, $press('visitor a', $pieces[1]->id)->status);

        // A third while two wait unpaid: refused, and nothing written or held.
        $third = $press('visitor a', $pieces[2]->id);
        $this->assertSame([StartStatus::TooManyUnpaid, null], [$third->status, $third->order]);
        $this->assertSame(Availability::Available, $pieces[2]->refresh()->availability);

        // Another visitor, and one who is not named (a quote's buyer), are not held up by her.
        $this->assertSame(StartStatus::PayAt, $press('visitor b', $pieces[2]->id)->status);
        $this->assertSame(StartStatus::PayAt, $press(null, $pieces[3]->id)->status);

        // Who she is, is not stored: only an HMAC that is the same for her each time.
        $this->assertNotNull($first->order);
        $hash = $first->order->refresh()->source_hash;
        $this->assertSame([64, StartCheckout::sourceHash('visitor a')], [strlen((string) $hash), $hash]);
        $this->assertStringNotContainsString('visitor a', (string) json_encode(DB::table('orders')->get()));

        // She lets the first one run out. She may not hold that original again at once; anyone else may.
        $this->deliver(Control::expire($this->referenceOf($first->order)))->assertOk();
        $again = $press('visitor a', $pieces[0]->id);
        $this->assertSame(StartStatus::Changed, $again->status);
        $this->assertSame([ChangeKind::HeldRecently], array_map(fn ($change) => $change->kind, $again->changes));
        $this->assertSame(Availability::Available, $pieces[0]->refresh()->availability);

        $this->travel(11)->minutes();
        $this->assertSame(StartStatus::PayAt, $press('visitor a', $pieces[0]->id)->status);

        // Zero switches a limit off.
        config(['shop.holds.max_unpaid' => 0]);
        $this->assertSame(StartStatus::PayAt, $press('visitor a', $this->pieceForSale()->id)->status);
    }
}
