<?php

namespace Tests\Feature\Shop;

use App\Enums\AttentionReason;
use App\Enums\Availability;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Enums\ReservationState;
use App\Events\Shop\OrderNeedsAttention;
use App\Events\Shop\OrderNotCompleted;
use App\Events\Shop\OrderPaid;
use App\Events\Shop\OrderRefunded;
use App\Models\Order;
use App\Models\Refund;
use App\Payments\CheckoutFacts;
use App\Payments\CheckoutStatus;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Payments\RefundFact;
use App\Shop\Checkout\Applied;
use App\Shop\Checkout\ApplyPayment;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\Closing;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\Reconcile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * Protections that an independent review's mutation checks could remove
 * without any other test noticing (its M20, M27, M28). Each test here
 * fails when its protection is taken out.
 */
class PaymentProtectionsTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop(shippingCents: 1500);
        Event::fake([OrderPaid::class, OrderNotCompleted::class, OrderRefunded::class, OrderNeedsAttention::class]);
    }

    private function factsFor(Order $order, CheckoutStatus $status, bool $paid, array $refunds = []): CheckoutFacts
    {
        return new CheckoutFacts(
            reference: $this->referenceOf($order),
            status: $status,
            paid: $paid,
            subtotalCents: $order->subtotal_cents,
            shippingCents: $order->shipping_cents,
            taxCents: 0,
            totalCents: $order->subtotal_cents + $order->shipping_cents,
            currency: 'USD',
            orderReference: $order->number,
            refunds: $refunds,
        );
    }

    /**
     * Mutation M20: releasing in CloseCheckout::close()'s catch block. The
     * gateway says "already paid" to the request to close, and then cannot
     * be reached for the facts: the order was PAID and must keep its hold.
     */
    public function test_a_page_found_paid_on_closing_keeps_its_hold_when_the_facts_cannot_then_be_fetched(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        Control::pay($this->referenceOf($order));
        Control::script('facts', Control::UNREACHABLE);

        $this->assertSame(Closing::Kept, app(CloseCheckout::class)->close($order));

        $this->assertSame([PaymentState::Waiting, CheckoutState::Open], [$order->refresh()->payment_state, $this->checkoutOf($order)->state]);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);

        // And the next run finds the payment.
        $this->travel(41)->minutes();
        $this->assertSame(1, app(Reconcile::class)->run()->paid);
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);
    }

    /** Mutation M27: refunds stated for an order that was never paid are not recorded. */
    public function test_refunds_stated_for_an_order_that_was_never_paid_are_not_recorded(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $facts = $this->factsFor($order, CheckoutStatus::Open, paid: false, refunds: [new RefundFact('re_review_1', 500, RefundState::Succeeded)]);

        $this->assertSame(Applied::NoChange, app(ApplyPayment::class)->apply('fake', $facts));

        $this->assertSame(0, Refund::query()->count());
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        Event::assertNotDispatched(OrderRefunded::class);
    }

    /** Mutation M28: a refund the site recorded for one order, stated by the gateway for another. */
    public function test_a_refund_recorded_for_one_order_and_stated_for_another_changes_neither_and_needs_attention(): void
    {
        $first = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $second = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));

        foreach ([$first, $second] as $order) {
            $this->deliver(Control::pay($this->referenceOf($order)))->assertOk();
        }

        $refund = new RefundFact('re_review_shared', 700, RefundState::Succeeded);
        $this->assertSame(Applied::Refunded, app(ApplyPayment::class)->apply('fake', $this->factsFor($first, CheckoutStatus::Complete, paid: true, refunds: [$refund])));
        $this->assertSame(PaymentState::PartlyRefunded, $first->refresh()->payment_state);

        $applied = app(ApplyPayment::class)->apply('fake', $this->factsFor($second, CheckoutStatus::Complete, paid: true, refunds: [$refund]));

        $this->assertSame(Applied::NeedsAttention, $applied);
        $this->assertSame([PaymentState::Paid, AttentionReason::WrongOrder], [$second->refresh()->payment_state, $second->attention_reason]);
        $this->assertSame($first->id, Refund::query()->sole()->order_id);
        $this->assertSame(700, $first->refresh()->refundedCents());
    }
}
