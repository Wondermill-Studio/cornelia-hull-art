<?php

namespace Tests\Feature\Shop;

use App\Enums\AttentionReason;
use App\Enums\Availability;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Enums\ReservationState;
use App\Enums\SendingState;
use App\Events\Shop\OrderNeedsAttention;
use App\Events\Shop\OrderNotCompleted;
use App\Events\Shop\OrderPaid;
use App\Events\Shop\OrderRefunded;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\Refund;
use App\Models\Reservation;
use App\Payments\CheckoutFacts;
use App\Payments\CheckoutStatus;
use App\Payments\CustomerFacts;
use App\Payments\Fake\FakeGateway;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Payments\GatewayEvent;
use App\Payments\GatewayEventKind;
use App\Payments\RefundFact;
use App\Payments\RefusalCode;
use App\Shop\Checkout\Applied;
use App\Shop\Checkout\ApplyPayment;
use App\Shop\Checkout\LineRequest;
use App\Shop\PrintStock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * The one way an order's payment state changes (plan section 6), given the
 * gateway's facts directly: what a webhook message and the reconciliation
 * run both end in. The rows of section 7 about amounts, currencies,
 * statuses and orders that do not match, pages that expire, messages in
 * either order, and refunds.
 */
class ApplyPaymentTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop(shippingCents: 1500);
        Event::fake([OrderPaid::class, OrderNotCompleted::class, OrderRefunded::class, OrderNeedsAttention::class]);
    }

    /** What the gateway says now. */
    private function facts(Order $order): CheckoutFacts
    {
        return app(FakeGateway::class)->facts($this->referenceOf($order));
    }

    private function apply(Order $order, ?CheckoutFacts $facts = null): Applied
    {
        return app(ApplyPayment::class)->apply('fake', $facts ?? $this->facts($order));
    }

    /**
     * Facts as a gateway might state them, for an order's page.
     *
     * @param  array<string, mixed>  $stated
     */
    private function stated(Order $order, array $stated): CheckoutFacts
    {
        $facts = CheckoutFacts::fromArray([
            'reference' => $this->referenceOf($order),
            'status' => 'complete',
            'paid' => true,
            'subtotal_cents' => $order->subtotal_cents,
            'shipping_cents' => $order->shipping_cents,
            'tax_cents' => 0,
            'total_cents' => $order->subtotal_cents + $order->shipping_cents,
            'currency' => 'USD',
            'order_reference' => $order->number,
            'refunds' => [],
            ...$stated,
        ]);
        $this->assertNotNull($facts);

        return $facts;
    }

    public function test_a_payment_marks_the_order_paid_takes_what_it_held_and_records_the_buyer(): void
    {
        $piece = $this->pieceForSale(12000);
        $size = $this->printOf($this->pieceForSale(), 4500, stock: 3);
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id), LineRequest::print($size->id, 2));
        Control::pay($this->referenceOf($order));

        $this->assertSame(Applied::Paid, $this->apply($order));

        $order->refresh();
        $this->assertSame(PaymentState::Paid, $order->payment_state);
        $this->assertNotNull($order->paid_at);
        $this->assertSame(CheckoutState::Paid, $this->checkoutOf($order)->state);
        $this->assertSame([ReservationState::Taken, ReservationState::Taken], $order->reservations()->pluck('state')->all());
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);
        // The print size's stock number is not counted down: two of three are taken.
        $this->assertSame(3, $size->refresh()->stock);
        $this->assertSame(2, PrintStock::reserved($size->id));
        // Sending is each item's own, and now waits.
        $this->assertSame(SendingState::ToSend, $order->sendingState());
        // The buyer, from the gateway's page and nowhere else.
        $this->assertSame(['Ada Example', 'ada.example@example.com', '1 Example Street', 'Exampleville', 'IL', '00000', 'US'], [
            $order->name, $order->email, $order->shipping_line1, $order->shipping_city, $order->shipping_state, $order->shipping_postal_code, $order->shipping_country,
        ]);
        $this->assertSame([0, 22500], [$order->tax_cents, $order->total_cents]);
        $this->assertFalse($order->needsAttention());
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        Event::assertDispatched(OrderPaid::class, fn (OrderPaid $event) => $event->orderId === $order->id);

        // The same facts again, any number of times: nothing more.
        $this->assertSame(Applied::NoChange, $this->apply($order));
        $this->assertSame(Applied::NoChange, $this->apply($order));
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        $this->assertSame(2, Reservation::query()->count());
    }

    public function test_the_tax_the_gateway_charged_is_recorded_and_the_amount_before_tax_is_what_is_checked(): void
    {
        config(['shop.tax.strategy' => 'gateway']);
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale(12000)->id));
        Control::pay($this->referenceOf($order), taxCents: 844);

        $this->assertSame(Applied::Paid, $this->apply($order));

        $this->assertSame([12000, 1500, 844, 14344], [
            ($order = $order->refresh())->subtotal_cents, $order->shipping_cents, $order->tax_cents, $order->total_cents,
        ]);
    }

    /**
     * @return array<string, array{array<string, mixed>, AttentionReason}>
     */
    public static function factsThatDoNotAddUp(): array
    {
        return [
            'a lower amount' => [['subtotal_cents' => 100, 'total_cents' => 1600], AttentionReason::AmountMismatch],
            'a higher amount' => [['subtotal_cents' => 99900, 'total_cents' => 101400], AttentionReason::AmountMismatch],
            'another shipping amount' => [['shipping_cents' => 0, 'total_cents' => 12000], AttentionReason::AmountMismatch],
            'a total that is not the sum of its parts' => [['total_cents' => 100], AttentionReason::AmountMismatch],
            'another currency' => [['currency' => 'EUR'], AttentionReason::CurrencyMismatch],
            'another order' => [['order_reference' => '1000-0001'], AttentionReason::WrongOrder],
            'paid, on a page not completed' => [['status' => 'open'], AttentionReason::PaymentIncomplete],
            'paid, on a page that expired' => [['status' => 'expired'], AttentionReason::PaymentIncomplete],
            'completed, and the money not taken' => [['paid' => false], AttentionReason::PaymentIncomplete],
        ];
    }

    /**
     * Section 7: "The amount, currency, payment status or order does not
     * match".
     *
     * @param  array<string, mixed>  $wrong
     */
    #[DataProvider('factsThatDoNotAddUp')]
    public function test_facts_that_do_not_add_up_need_attention_and_neither_pay_nor_release(array $wrong, AttentionReason $reason): void
    {
        $piece = $this->pieceForSale(12000);
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $facts = $this->stated($order, $wrong);

        $this->assertSame(Applied::NeedsAttention, $this->apply($order, $facts));

        $order->refresh();
        $this->assertTrue($order->needsAttention());
        $this->assertSame($reason, $order->attention_reason);
        $this->assertNotSame('', (string) $order->attention_note);
        // Not paid; nothing released; nothing about a buyer written.
        $this->assertSame(PaymentState::Waiting, $order->payment_state);
        $this->assertSame(CheckoutState::Open, $this->checkoutOf($order)->state);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);
        $this->assertNull($order->email);
        Event::assertNotDispatched(OrderPaid::class);
        Event::assertNotDispatched(OrderNotCompleted::class);
        Event::assertDispatchedTimes(OrderNeedsAttention::class, 1);

        // Said again, it is raised once.
        $this->assertSame(Applied::NeedsAttention, $this->apply($order, $facts));
        Event::assertDispatchedTimes(OrderNeedsAttention::class, 1);
    }

    public function test_an_unpaid_page_stated_wrongly_is_not_closed_on_those_facts_either(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));

        foreach ([['order_reference' => '1000-0001'], ['currency' => 'EUR'], ['subtotal_cents' => 1]] as $wrong) {
            $facts = $this->stated($order, ['status' => 'expired', 'paid' => false, ...$wrong]);
            $this->assertSame(Applied::NeedsAttention, $this->apply($order, $facts));
        }

        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());
    }

    /** Section 7: "The page expires unpaid". */
    public function test_a_page_that_expired_unpaid_closes_the_checkout_and_only_then_gives_up_what_was_held(): void
    {
        $piece = $this->pieceForSale();
        $size = $this->printOf($this->pieceForSale(), stock: 1);
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id), LineRequest::print($size->id));

        // Still open: nothing to do, however often it is asked.
        $this->assertSame(Applied::NoChange, $this->apply($order));
        $this->assertSame([ReservationState::Held, ReservationState::Held], $order->reservations()->pluck('state')->all());

        Control::expire($this->referenceOf($order));
        $this->assertSame(Applied::Closed, $this->apply($order));

        $order->refresh();
        $this->assertSame(PaymentState::NotCompleted, $order->payment_state);
        $this->assertNotNull($order->not_completed_at);
        $this->assertNull($order->cancelled_at);
        $this->assertSame(CheckoutState::Closed, $this->checkoutOf($order)->state);
        $this->assertSame([ReservationState::Released, ReservationState::Released], $order->reservations()->pluck('state')->all());
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->assertSame(0, PrintStock::reserved($size->id));
        Event::assertDispatchedTimes(OrderNotCompleted::class, 1);

        $this->assertSame(Applied::NoChange, $this->apply($order));
        Event::assertDispatchedTimes(OrderNotCompleted::class, 1);
    }

    public function test_giving_a_piece_back_leaves_alone_an_availability_that_is_no_longer_on_hold(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        // Not something the studio's form allows; if it happened all the same.
        $piece->refresh()->update(['availability' => Availability::NotForSale]);

        Control::expire($this->referenceOf($order));
        $this->assertSame(Applied::Closed, $this->apply($order));

        $this->assertSame(Availability::NotForSale, $piece->refresh()->availability);
    }

    /** Section 7: "Messages arrive out of order ('expired' after 'paid', or the reverse)". */
    public function test_paid_is_never_undone_by_expired_and_a_payment_for_a_closed_order_is_not_applied(): void
    {
        // Paid, then "expired".
        $bought = $this->pieceForSale();
        $paid = $this->orderAtThePaymentPage(LineRequest::original($bought->id));
        Control::pay($this->referenceOf($paid));
        $this->assertSame(Applied::Paid, $this->apply($paid));

        $this->assertSame(Applied::NoChange, $this->apply($paid, $this->stated($paid, ['status' => 'expired', 'paid' => false])));

        $this->assertSame(PaymentState::Paid, $paid->refresh()->payment_state);
        $this->assertSame(CheckoutState::Paid, $this->checkoutOf($paid)->state);
        $this->assertSame([ReservationState::Taken], $paid->reservations()->pluck('state')->all());
        $this->assertSame(Availability::Sold, $bought->refresh()->availability);
        Event::assertNotDispatched(OrderNotCompleted::class);

        // Closed unpaid, then "paid": what it held may be someone else's by now.
        $piece = $this->pieceForSale();
        $closed = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        Control::expire($this->referenceOf($closed));
        $this->assertSame(Applied::Closed, $this->apply($closed));
        $someoneElse = $this->orderAtThePaymentPage(LineRequest::original($piece->id));

        $this->assertSame(Applied::NeedsAttention, $this->apply($closed, $this->stated($closed, [])));

        $closed->refresh();
        $this->assertSame([PaymentState::NotCompleted, AttentionReason::PaidAfterClosed], [$closed->payment_state, $closed->attention_reason]);
        $this->assertSame(CheckoutState::Closed, $this->checkoutOf($closed)->state);
        $this->assertSame([ReservationState::Released], $closed->reservations()->pluck('state')->all());
        // The other buyer's hold is untouched.
        $this->assertSame([ReservationState::Held], $someoneElse->reservations()->pluck('state')->all());
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    /** Section 7: "A full or partial refund". */
    public function test_a_partial_and_then_a_full_refund_are_recorded_and_give_nothing_back(): void
    {
        $piece = $this->pieceForSale(12000);
        $size = $this->printOf($this->pieceForSale(), 4500, stock: 2);
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id), LineRequest::print($size->id));
        $reference = $this->referenceOf($order);
        Control::pay($reference);
        $this->apply($order);

        Control::refund($reference, 4500);
        $this->assertSame(Applied::Refunded, $this->apply($order));

        $order->refresh();
        $this->assertSame([PaymentState::PartlyRefunded, 4500], [$order->payment_state, $order->refundedCents()]);
        $refund = Refund::query()->where('order_id', $order->id)->sole();
        $this->assertSame([4500, 'USD', 'fake', RefundState::Succeeded, null], [
            $refund->amount_cents, $refund->currency, $refund->gateway, $refund->state, $refund->order_item_id,
        ]);
        $this->assertNotNull($refund->refunded_at);
        Event::assertDispatched(OrderRefunded::class, fn (OrderRefunded $event) => $event->orderId === $order->id && ! $event->inFull);

        // The same facts again: the same one refund.
        $this->assertSame(Applied::NoChange, $this->apply($order));
        $this->assertSame(1, Refund::query()->count());
        Event::assertDispatchedTimes(OrderRefunded::class, 1);

        // The rest.
        Control::refund($reference);
        $this->assertSame(Applied::Refunded, $this->apply($order));

        $order->refresh();
        $this->assertSame([PaymentState::Refunded, 18000, 2], [$order->payment_state, $order->refundedCents(), Refund::query()->count()]);
        Event::assertDispatched(OrderRefunded::class, fn (OrderRefunded $event) => $event->inFull);
        Event::assertDispatchedTimes(OrderRefunded::class, 2);

        // A refund never makes a sold original available again, and never
        // gives print stock back.
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);
        $this->assertSame([ReservationState::Taken, ReservationState::Taken], $order->reservations()->pluck('state')->all());
        $this->assertSame(1, PrintStock::reserved($size->id));
        $this->assertSame(CheckoutState::Paid, $this->checkoutOf($order)->state);
        $this->assertNotNull($order->paid_at);
    }

    public function test_a_refund_only_counts_once_it_went_through_and_its_state_only_moves_on(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale(12000)->id));
        Control::pay($this->referenceOf($order));
        $pending = fn (RefundState $state): CheckoutFacts => $this->stated($order, [
            'refunds' => [(new RefundFact('re_made_up_1', 5000, $state))->toArray()],
        ]);

        $this->assertSame(Applied::Paid, $this->apply($order, $pending(RefundState::Pending)));
        $this->assertSame([PaymentState::Paid, 0], [$order->refresh()->payment_state, $order->refundedCents()]);
        Event::assertNotDispatched(OrderRefunded::class);

        $this->assertSame(Applied::Refunded, $this->apply($order, $pending(RefundState::Succeeded)));
        $this->assertSame([PaymentState::PartlyRefunded, 5000], [$order->refresh()->payment_state, $order->refundedCents()]);

        // Facts fetched before that, applied after it, put nothing back.
        $this->assertSame(Applied::NoChange, $this->apply($order, $pending(RefundState::Pending)));
        $this->assertSame(Applied::NoChange, $this->apply($order, $this->stated($order, [])));
        $this->assertSame([PaymentState::PartlyRefunded, RefundState::Succeeded], [$order->refresh()->payment_state, Refund::query()->sole()->state]);
        Event::assertDispatchedTimes(OrderRefunded::class, 1);
    }

    public function test_facts_that_state_a_payment_and_its_refund_together_apply_both(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale(12000)->id));
        $reference = $this->referenceOf($order);
        Control::pay($reference);
        Control::refund($reference);

        // Neither was heard of until now.
        $this->assertSame(Applied::Paid, $this->apply($order));

        $this->assertSame([PaymentState::Refunded, 13500], [$order->refresh()->payment_state, $order->refundedCents()]);
        $this->assertNotNull($order->paid_at);
        $this->assertSame([ReservationState::Taken], $order->reservations()->pluck('state')->all());
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        Event::assertDispatchedTimes(OrderRefunded::class, 1);
    }

    public function test_facts_about_a_page_that_is_not_this_sites_change_nothing(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $facts = $this->stated($order, []);
        $elsewhere = CheckoutFacts::fromArray([...$facts->toStoredArray(), 'reference' => 'fake_cs_nobody_knows']);
        $this->assertNotNull($elsewhere);

        $this->assertSame(Applied::UnknownCheckout, app(ApplyPayment::class)->apply('fake', $elsewhere));
        // The same reference, stated by another gateway than the checkout's.
        $this->assertSame(Applied::UnknownCheckout, app(ApplyPayment::class)->apply('stripe', $facts));

        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        $this->assertFalse($order->needsAttention());
        Event::assertNothingDispatched();
    }

    public function test_a_message_given_with_the_facts_is_marked_applied_with_their_effects_or_not_at_all(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        Control::pay($this->referenceOf($order));
        $facts = $this->facts($order);
        $message = fn (string $id): PaymentEvent => PaymentEvent::keep('fake', new GatewayEvent(
            $id, GatewayEventKind::CheckoutCompleted, $facts->reference, $facts, CarbonImmutable::now(),
        ));

        // Its effects cannot be made (here: the order cannot be found), so
        // it stays unapplied.
        $lost = $message('fake_evt_lost');
        $unknown = CheckoutFacts::fromArray([...$facts->toStoredArray(), 'reference' => 'fake_cs_nobody_knows']);
        $this->assertNotNull($unknown);
        app(ApplyPayment::class)->apply('fake', $unknown, $lost);
        $this->assertFalse($lost->fresh()?->isApplied());

        $kept = $message('fake_evt_kept');
        $this->assertSame(Applied::Paid, app(ApplyPayment::class)->apply('fake', $facts, $kept));
        $this->assertTrue($kept->fresh()?->isApplied());
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
    }

    public function test_the_gateways_other_words_close_only_a_checkout_that_is_where_they_say(): void
    {
        $payments = app(ApplyPayment::class);
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $checkout = $this->checkoutOf($order);

        // "Refused to make a page" is not believed of a page that was made.
        $this->assertSame(Applied::NoChange, $payments->refusedAtGateway($checkout, RefusalCode::Other));
        $this->assertSame(CheckoutState::Open, $checkout->fresh()?->state);

        // "Closed, as asked": released, once.
        $this->assertSame(Applied::Closed, $payments->closedAtGateway($checkout));
        $this->assertSame(Applied::NoChange, $payments->closedAtGateway($checkout));
        $this->assertSame([PaymentState::NotCompleted, CheckoutState::Closed], [$order->refresh()->payment_state, $checkout->fresh()?->state]);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);

        // And never of a paid one.
        $paid = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        Control::pay($this->referenceOf($paid));
        $this->apply($paid);
        $this->assertSame(Applied::NoChange, $payments->closedAtGateway($this->checkoutOf($paid)));
        $this->assertSame(PaymentState::Paid, $paid->refresh()->payment_state);
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);
        Event::assertDispatchedTimes(OrderNotCompleted::class, 1);
    }

    public function test_a_buyers_details_are_cut_to_fit_and_not_written_again_once_removed(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        Control::pay($this->referenceOf($order), new CustomerFacts(
            email: 'ada.example@example.com', name: str_repeat('A', 300), shippingName: 'Ada Example',
            line1: '1 Example Street', city: 'Exampleville', state: 'IL', postalCode: '00000', country: 'us',
        ));
        $this->apply($order);

        $order->refresh();
        $this->assertSame([100, 'US'], [mb_strlen((string) $order->name), $order->shipping_country]);

        // Removed from the order (D-168); the gateway's facts still hold them.
        $order->forceFill([...array_fill_keys(Order::BUYER_DETAILS, null), 'buyer_details_removed_at' => now()])->save();
        $this->assertSame(Applied::NoChange, $this->apply($order));

        $this->assertNull($order->refresh()->email);
        $this->assertNull($order->shipping_line1);
        $this->assertSame(1, Checkout::query()->count());
    }

    public function test_complete_alone_is_not_paid(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        Control::misstate($this->referenceOf($order), ['status' => CheckoutStatus::Complete->value]);

        $this->assertSame(Applied::NeedsAttention, $this->apply($order));
        $this->assertSame([PaymentState::Waiting, AttentionReason::PaymentIncomplete], [$order->refresh()->payment_state, $order->attention_reason]);
    }
}
