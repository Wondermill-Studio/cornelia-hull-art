<?php

namespace Tests\Feature\Shop;

use App\Enums\ActivityAction;
use App\Enums\AttentionReason;
use App\Enums\Availability;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Models\ActivityLogEntry;
use App\Models\Order;
use App\Models\PrintOption;
use App\Models\User;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\Reconcile;
use App\Shop\Orders\PieceInTheShop;
use App\Shop\Orders\RemoveBuyerDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Shop\MakesOrders;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * The smaller parts of work package 5: removing a buyer's details from an
 * order (a service, not a screen), what a piece's editor says about the
 * shop, and the way out for an order that was paid a wrong amount and
 * given its money back at the payment provider.
 */
class OrderCareTest extends TestCase
{
    use MakesOrders;
    use RefreshDatabase;
    use RunsTheShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop(shippingCents: 1500);
        Notification::fake();
    }

    // Removing a buyer's details ------------------------------------------------

    public function test_removing_a_buyers_details_also_takes_the_email_out_of_the_stored_payment_request(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        $stored = (array) json_decode((string) DB::table('checkouts')->where('order_id', $order->id)->value('request'), true);
        $this->assertArrayHasKey('customer_email', $stored, 'the request is stored with the email it was made with');
        DB::table('checkouts')->where('order_id', $order->id)->update(['request' => json_encode([...$stored, 'customer_email' => 'kept@example.test'])]);

        $this->assertTrue(app(RemoveBuyerDetails::class)->from($order, $this->administrator()));

        $after = (array) json_decode((string) DB::table('checkouts')->where('order_id', $order->id)->value('request'), true);
        $this->assertNull($after['customer_email']);
        $this->assertSame($stored['lines'], $after['lines']);
    }

    public function test_a_buyers_details_can_be_removed_from_an_order_that_is_kept(): void
    {
        $order = $this->paidOrder();
        $by = User::factory()->owner()->create();

        $this->assertTrue(app(RemoveBuyerDetails::class)->from($order, $by));

        $stored = (array) DB::table('orders')->where('id', $order->id)->first();

        foreach (Order::BUYER_DETAILS as $column) {
            $this->assertNull($stored[$column], $column);
        }

        $this->assertNotNull($stored['buyer_details_removed_at']);
        $this->assertStringNotContainsStringIgnoringCase('quillfeather', json_encode($stored) ?: '');
        $this->assertSame([PaymentState::Paid, 22500, 2], [$order->refresh()->payment_state, $order->total_cents, $order->items()->count()], 'the order itself is kept');

        // Once.
        $this->assertFalse(app(RemoveBuyerDetails::class)->from($order, $by));
        $entry = ActivityLogEntry::query()->where('action', ActivityAction::OrderBuyerDetailsRemoved)->sole();
        $this->assertSame('Order '.$order->number, $entry->summary);

        // The studio says so, and a later word from the provider does not write them back.
        $page = $this->studioOrder($order);
        $this->assertTrue($page['buyer']['removed']);
        $this->assertNull($page['buyer']['name']);
        $this->assertNull($page['buyer']['address']);
        app(Reconcile::class)->order($order);
        $this->assertNull($order->refresh()->email);

        // Her own page shows no address either.
        $buyers = $this->get('/order/'.$order->public_token)->assertOk()->viewData('page')['props']['order'];
        $this->assertArrayNotHasKey('email', $buyers);
    }

    // The piece's editor --------------------------------------------------------

    public function test_a_pieces_editor_says_when_the_shop_holds_or_has_sold_it_and_links_the_order_only_for_those_who_may_see_orders(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        $piece = $this->boughtPiece;
        $this->assertNotNull($piece);
        $editor = User::factory()->editor()->create();
        $admin = $this->administrator();

        $held = PieceInTheShop::of($piece, $admin)['original'];
        $this->assertSame('held', $held['state'] ?? null);
        $this->assertStringStartsWith('A buyer is paying for this piece right now', $held['text'] ?? '');
        $this->assertSame(['number' => $order->number, 'url' => route('studio.orders.show', $order->id)], $held['order'] ?? null);

        $forEditor = PieceInTheShop::of($piece, $editor)['original'];
        $this->assertSame($held['text'], $forEditor['text'] ?? null);
        $this->assertNull($forEditor['order'] ?? null, 'an editor is told it is held, and nothing about the order');

        $this->payFor($order);
        $sold = PieceInTheShop::of($piece, $admin)['original'];
        $this->assertSame(['sold', 'This piece was sold through the shop, so it stays Sold.'], [$sold['state'] ?? null, $sold['text'] ?? null]);

        // Through the editor's own page, for each of them.
        $shop = fn (User $user): array => $this->actingAs($user)->get('/studio/artwork/'.$piece->id.'/edit')->assertOk()->viewData('page')['props']['piece']['shop'];
        $this->assertSame($order->number, $shop($admin)['original']['order']['number']);
        $asEditor = $this->actingAs($editor)->get('/studio/artwork/'.$piece->id.'/edit')->assertOk();
        $this->assertNull($asEditor->viewData('page')['props']['piece']['shop']['original']['order']);
        $this->assertStringNotContainsString($order->number, (string) $asEditor->getContent());
        $this->assertStringNotContainsStringIgnoringCase('quillfeather', (string) $asEditor->getContent());

        // A piece the shop has nothing to do with says nothing.
        $this->assertNull(PieceInTheShop::of($this->pieceForSale(), $admin)['original']);
    }

    public function test_a_print_size_says_how_many_were_sold_are_being_paid_for_and_are_left(): void
    {
        $piece = $this->pieceForSale();
        $limited = $this->printOf($piece, 4500, 10, 'A4');
        $open = $this->printOf($piece, 2500, null, 'A5');
        $this->payFor($this->orderAtThePaymentPage(LineRequest::print($limited->id, 3)));
        $this->orderAtThePaymentPage(LineRequest::print($limited->id, 1), LineRequest::print($open->id, 2));

        $shop = PieceInTheShop::of($piece, $this->administrator());

        $this->assertSame(['A4' => '3 sold, 1 being paid for, 6 left.', 'A5' => '0 sold, 2 being paid for, no limit.'], collect($shop['prints'])->pluck('text', 'label')->all());
        $this->assertSame([], $shop['retired']);

        // A size taken off sale that an order names is still accounted for.
        PrintOption::query()->whereKey($limited->id)->update(['is_active' => false]);
        $shop = PieceInTheShop::of($piece, $this->administrator());
        $this->assertSame(['A5'], array_column($shop['prints'], 'label'));
        $this->assertSame([['A4', 3, 1]], array_map(fn (array $size): array => [$size['label'], $size['sold'], $size['held']], $shop['retired']));
    }

    // A wrong amount, given back ------------------------------------------------

    public function test_an_order_paid_a_wrong_amount_and_refunded_in_full_at_the_provider_closes_and_frees_what_it_held(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        $piece = $this->boughtPiece;
        $reference = $this->referenceOf($order);
        Control::misstate($reference, ['total_cents' => 100]);
        $this->deliver(Control::pay($reference, $this->markedBuyer()));

        $order->refresh();
        $this->assertSame(PaymentState::Waiting, $order->payment_state, 'a payment that does not add up is not taken');
        $this->assertSame(AttentionReason::AmountMismatch, $order->attention_reason);
        $this->assertSame(Availability::OnHold, $piece?->refresh()->availability, 'and nothing is let go on those facts');

        // She follows the steps: the whole payment is refunded at the provider.
        Control::refund($reference);
        app(Reconcile::class)->order($order);

        $order->refresh();
        $this->assertSame(PaymentState::NotCompleted, $order->payment_state);
        $this->assertSame(CheckoutState::Closed, $this->checkoutOf($order)->state);
        $this->assertSame(Availability::Available, $piece?->refresh()->availability);
        $this->assertTrue($order->needsAttention(), 'it stays on her list until she has looked and settled it');

        $page = $this->studioOrder($order);
        $this->assertSame('Never paid: the payment page closed without a payment.', $page['payment']);
        $this->assertFalse($page['can']['cancel']);

        $order->resolveAttention($this->administrator(), 'Refunded in full at the provider; wrote to the buyer.');
        $this->assertSame('Not completed', $this->studioOrder($order->refresh())['status']['label']);
    }

    /**
     * The review of Phase 5, M4(b). The order closed on the provider's
     * word that everything was given back. If the provider later says the
     * refund did not go through after all, the buyer's money is with the
     * studio and nothing on the site said so: such a checkout was never
     * asked about again.
     */
    public function test_a_refund_that_fails_after_the_order_closed_on_it_is_brought_back_to_her(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        $piece = $this->boughtPiece;
        $reference = $this->referenceOf($order);
        Control::misstate($reference, ['total_cents' => 100]);
        $this->deliver(Control::pay($reference, $this->markedBuyer()));
        Control::refund($reference);
        app(Reconcile::class)->order($order);
        $order->refresh();
        $this->assertSame(PaymentState::NotCompleted, $order->payment_state);

        // The refund is in the order's history, though the order was never paid.
        $told = implode("\n", array_column($this->studioOrder($order)['history'], 'text'));
        $this->assertStringContainsString('The payment provider confirmed a refund of', $told);
        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state, 'recording it changes nothing else');

        $order->resolveAttention($this->administrator(), 'Refunded in full at the provider.');
        $this->assertFalse($order->refresh()->needsAttention());

        // A day later the run asks again: nothing new, so nothing is said again.
        $this->travel(25)->hours();
        app(Reconcile::class)->run();
        $this->assertFalse($order->refresh()->needsAttention(), 'a matter she settled is not raised again by the daily check');

        // Then the provider takes the refund back.
        DB::table('fake_gateway_refunds')->update(['status' => RefundState::Failed->value]);
        $this->travel(25)->hours();
        app(Reconcile::class)->run();

        $order->refresh();
        $this->assertTrue($order->needsAttention(), 'the refund failed after the order closed on it');
        $this->assertSame(AttentionReason::RefundNotGivenBack, $order->attention_reason);
        $this->assertSame(PaymentState::NotCompleted, $order->payment_state, 'nothing is held again and nothing is marked paid');
        $this->assertSame(Availability::Available, $piece?->refresh()->availability);
        $guide = $this->studioOrder($order)['attention'];
        $this->assertStringContainsString('did not go through', $guide['happened']);
        $this->assertStringContainsString('did not go through', implode("\n", array_column($this->studioOrder($order)['history'], 'text')));

        // Said once.
        $order->resolveAttention($this->administrator(), 'Refunded again at the provider.');
        $this->travel(25)->hours();
        app(Reconcile::class)->run();
        $this->assertFalse($order->refresh()->needsAttention());
    }

    public function test_a_closed_checkout_with_a_payment_is_asked_about_for_as_long_as_a_paid_one(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        $reference = $this->referenceOf($order);
        Control::misstate($reference, ['total_cents' => 100]);
        $this->deliver(Control::pay($reference, $this->markedBuyer()));
        Control::refund($reference);
        app(Reconcile::class)->order($order);
        $checked = $this->checkoutOf($order)->last_checked_at;

        $this->travel(25)->hours();
        app(Reconcile::class)->run();
        $this->assertTrue($this->checkoutOf($order)->last_checked_at?->greaterThan($checked), 'asked again within the window');

        $this->travel((int) config('shop.reconcile.refund_window_days') + 1)->days();
        $then = $this->checkoutOf($order)->last_checked_at;
        app(Reconcile::class)->run();
        $this->assertEquals($then, $this->checkoutOf($order)->last_checked_at, 'and no longer after it');
    }

    public function test_a_wrong_amount_that_is_only_partly_refunded_stays_held_and_on_her_list(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        $reference = $this->referenceOf($order);
        Control::misstate($reference, ['total_cents' => 100]);
        $this->deliver(Control::pay($reference, $this->markedBuyer()));
        Control::refund($reference, 50);

        app(Reconcile::class)->order($order);

        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        $this->assertTrue($order->needsAttention());
        $this->assertSame(Availability::OnHold, $this->boughtPiece?->refresh()->availability);
    }
}
