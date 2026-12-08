<?php

namespace Tests\Feature\Shop;

use App\Enums\ActivityAction;
use App\Enums\Availability;
use App\Enums\PaymentState;
use App\Enums\SettingKey;
use App\Http\Controllers\Shop\OrderController;
use App\Models\ActivityLogEntry;
use App\Models\Order;
use App\Models\User;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * A buyer cancels her own unpaid order (work package 5, part B): from her
 * order's page and from the notice in her cart. The payment page is
 * closed at the provider first; she is told plainly when that could not
 * be done; and having cancelled, she may check out again for the same
 * piece without the wait that follows a page left to run out (D-183).
 */
class BuyerCancelsHerOrderTest extends TestCase
{
    use MakesPublicPieces;
    use RefreshDatabase;
    use RunsTheShop;
    use UsesTheCart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        $this->openTheShop(shippingCents: 1500);
        config(['shop.holds.cooldown_minutes' => 10]);
        Notification::fake();
    }

    /** She puts an original in her cart and presses "Check out". */
    private function startPaying(string $title = 'Heron at Dusk'): Order
    {
        $piece = $this->sellable(12000, $title);
        $this->addOriginal($piece);
        $this->checkOut();

        return Order::query()->orderByDesc('id')->firstOrFail();
    }

    public function test_her_orders_page_offers_to_cancel_only_while_it_waits(): void
    {
        $order = $this->startPaying();
        $page = $this->get('/order/'.$order->public_token)->assertOk()->viewData('page')['props'];

        $this->assertSame('/order/'.$order->public_token.'/cancel', $page['cancelHref']);
        $this->assertNull($page['notice']);

        $this->deliver(Control::pay($this->referenceOf($order)))->assertOk();
        $this->assertNull($this->get('/order/'.$order->public_token)->viewData('page')['props']['cancelHref']);
    }

    public function test_cancelling_from_her_orders_page_closes_the_page_frees_the_piece_and_keeps_her_cart(): void
    {
        $order = $this->startPaying();
        $piece = $order->items->firstOrFail()->artwork;
        $this->assertSame(Availability::OnHold, $piece?->refresh()->availability);

        $this->post('/order/'.$order->public_token.'/cancel')->assertRedirect('/order/'.$order->public_token);

        $order->refresh();
        $this->assertSame(PaymentState::NotCompleted, $order->payment_state);
        $this->assertNotNull($order->cancelled_at);
        $this->assertNull($order->cancelled_by, 'by her, not by anyone in the studio');
        $this->assertSame(Availability::Available, $piece?->refresh()->availability);

        $page = $this->get('/order/'.$order->public_token)->assertOk()->viewData('page')['props'];
        $this->assertSame('cancelled', $page['order']['state']);
        $this->assertNull($page['cancelHref']);

        $entry = ActivityLogEntry::query()->where('action', ActivityAction::OrderCancelled)->sole();
        $this->assertSame('Order '.$order->number.': cancelled by its buyer before it was paid', $entry->summary);
        $this->assertNull($entry->user_id);

        // Her cart is as she left it, with nothing said about a payment that lapsed.
        $cart = $this->cartPage();
        $this->assertCount(1, $cart['lines']);
        $this->assertNull($cart['waiting']);
        $this->assertSame([], $cart['notices']);
    }

    public function test_someone_signed_in_to_the_studio_on_the_same_browser_is_not_named_as_the_canceller(): void
    {
        $order = $this->startPaying();

        $this->actingAs(User::factory()->owner()->create())->post('/order/'.$order->public_token.'/cancel');

        $this->assertNull($order->refresh()->cancelled_by);
        $this->assertNull(ActivityLogEntry::query()->where('action', ActivityAction::OrderCancelled)->sole()->user_id);
    }

    public function test_cancelling_from_the_cart_says_so_there_and_she_can_check_out_again_at_once(): void
    {
        $order = $this->startPaying();
        $cart = $this->cartPage();
        $this->assertSame('/order/'.$order->public_token.'/cancel', $cart['waiting']['cancelHref']);

        $this->post($cart['waiting']['cancelHref'], ['from' => 'cart'])->assertRedirect('/cart');

        $cart = $this->cartPage();
        $this->assertSame([OrderController::CANCELLED_IN_CART], $cart['notices']);
        $this->assertNull($cart['waiting']);
        $this->assertCount(1, $cart['lines']);
        $this->assertNotNull($order->refresh()->cancelled_at);

        // The wait that follows a page left to run out does not apply to
        // the order she cancelled herself: a new order, for the same piece.
        $this->checkOut();
        $again = Order::query()->orderByDesc('id')->firstOrFail();
        $this->assertNotSame($order->id, $again->id);
        $this->assertSame(PaymentState::Waiting, $again->payment_state);
        $this->assertSame([], array_values(array_filter($this->cartPage()['notices'])));

        // Once: cancelling and holding again and again is held to the wait.
        $this->post('/order/'.$again->public_token.'/cancel', ['from' => 'cart']);
        $this->assertNotNull($again->refresh()->cancelled_at);
        $this->checkOut();
        $this->assertSame($again->id, Order::query()->max('id'), 'no third order inside the wait');

        $this->travel((int) config('shop.holds.cooldown_minutes') + 1)->minutes();
        $this->checkOut();
        $this->assertGreaterThan($again->id, (int) Order::query()->max('id'));
    }

    public function test_a_page_left_to_run_out_still_means_the_wait(): void
    {
        $order = $this->startPaying();
        $this->deliver(Control::expire($this->referenceOf($order)))->assertOk();
        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        $this->cartPage();

        $this->checkOut();

        $this->assertSame($order->id, Order::query()->max('id'), 'D-183 stands for an order that was not cancelled');
    }

    public function test_the_most_unpaid_orders_one_visitor_may_have_still_applies_after_a_cancel(): void
    {
        config(['shop.holds.max_unpaid' => 1]);
        $first = $this->startPaying('Heron at Dusk');
        $this->post('/order/'.$first->public_token.'/cancel');

        // One waiting again, for the same cart.
        $this->checkOut();
        $second = Order::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(PaymentState::Waiting, $second->payment_state);

        // Another cart on top of it is refused as before.
        $other = $this->sellable(8000, 'Otter at Dawn');
        $this->addOriginal($other);
        $this->checkOut();

        $this->assertSame($second->id, Order::query()->max('id'));
        $this->assertSame(Availability::Available, $other->refresh()->availability);
    }

    public function test_when_the_page_cannot_be_closed_everything_is_kept_and_she_is_told(): void
    {
        $order = $this->startPaying();
        Control::script('close', Control::UNREACHABLE, times: null);

        $this->post('/order/'.$order->public_token.'/cancel')->assertRedirect('/order/'.$order->public_token);

        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        $this->assertNull($order->cancelled_at);
        $page = $this->get('/order/'.$order->public_token)->assertOk()->viewData('page')['props'];
        $this->assertSame(OrderController::KEPT, $page['notice']);
        $this->assertSame('confirming', $page['order']['state']);
        $this->assertNotNull($page['cancelHref'], 'she can try again');
        $this->assertNull($this->get('/order/'.$order->public_token)->viewData('page')['props']['notice'], 'said once');

        // From the cart, the same words, there.
        $this->post('/order/'.$order->public_token.'/cancel', ['from' => 'cart'])->assertRedirect('/cart');
        $this->assertSame([OrderController::KEPT], $this->cartPage()['notices']);
        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::OrderCancelled)->count());
    }

    public function test_an_order_paid_a_moment_before_is_not_cancelled(): void
    {
        $order = $this->startPaying();
        Control::pay($this->referenceOf($order));

        $this->post('/order/'.$order->public_token.'/cancel');

        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        $this->assertNull($order->cancelled_at);
        $this->assertSame('paid', $this->get('/order/'.$order->public_token)->viewData('page')['props']['order']['state']);
    }

    public function test_an_order_that_is_not_waiting_is_left_as_it_is(): void
    {
        $paid = $this->startPaying();
        $this->deliver(Control::pay($this->referenceOf($paid)))->assertOk();
        $this->post('/order/'.$paid->public_token.'/cancel')->assertRedirect('/order/'.$paid->public_token);
        $this->assertSame(PaymentState::Paid, $paid->refresh()->payment_state);

        // Her cart sees that the first order is paid, and is empty again.
        $this->cartPage();
        $lapsed = $this->startPaying('Otter at Dawn');
        $this->deliver(Control::expire($this->referenceOf($lapsed)))->assertOk();
        $this->post('/order/'.$lapsed->public_token.'/cancel');
        $this->assertNull($lapsed->refresh()->cancelled_at, 'not relabelled as cancelled');
        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::OrderCancelled)->count());
    }

    public function test_the_address_is_guarded_like_the_rest_of_her_page(): void
    {
        $order = $this->startPaying();

        $this->post('/order/'.str_repeat('a', 64).'/cancel')->assertNotFound();
        $this->post('/order/short/cancel')->assertNotFound();
        $this->assertContains($this->get('/order/'.$order->public_token.'/cancel')->getStatusCode(), [404, 405]);
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
    }

    /** The review of Phase 5, L6: each press may ask the payment provider for a page. */
    public function test_going_back_to_the_payment_page_is_limited_for_one_order_and_one_network_address(): void
    {
        config(['shop.checkout.pay_per_minute' => 3]);
        $order = $this->startPaying();

        foreach (range(1, 3) as $ignored) {
            $this->assertNotSame(429, $this->post('/order/'.$order->public_token.'/pay')->getStatusCode());
        }

        $this->post('/order/'.$order->public_token.'/pay')->assertStatus(429);

        // From another address the same order is still limited; a minute later it is not.
        $this->call('POST', '/order/'.$order->public_token.'/pay', [], [], [], ['REMOTE_ADDR' => '203.0.113.77'])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->assertNotSame(429, $this->post('/order/'.$order->public_token.'/pay')->getStatusCode());
    }

    /**
     * The review of Phase 5, L6: the studio's limits written as
     * `throttle:N,1` all counted in one counter for each person, so
     * presses of one button used up another's.
     */
    public function test_one_studio_buttons_presses_do_not_use_up_anothers_limit(): void
    {
        $owner = User::factory()->owner()->create();
        $order = $this->startPaying();

        foreach (range(1, 7) as $ignored) {
            $this->assertNotSame(429, $this->actingAs($owner)->post('/studio/orders/'.$order->id.'/check')->getStatusCode());
        }

        // Six a minute is the limit of changing a password: none of them used.
        $this->assertNotSame(429, $this->actingAs($owner)->put(route('user-password.update'), [])->getStatusCode());

        // And its own limit still holds.
        foreach (range(1, 14) as $ignored) {
            $last = $this->actingAs($owner)->post('/studio/orders/'.$order->id.'/check')->getStatusCode();
        }
        $this->assertSame(429, $last, 'twenty a minute for one person and one button');
    }

    public function test_cancelling_is_limited_for_one_order_and_one_network_address(): void
    {
        $order = $this->startPaying();
        Control::script('close', Control::UNREACHABLE, times: null);

        foreach (range(1, 4) as $ignored) {
            $this->post('/order/'.$order->public_token.'/cancel')->assertRedirect();
        }

        $this->post('/order/'.$order->public_token.'/cancel')->assertStatus(429);
    }

    public function test_with_the_shop_off_an_order_started_before_can_still_be_cancelled(): void
    {
        $order = $this->startPaying();
        app(SiteSettings::class)->setMany([SettingKey::ShopEnabled->value => false]);

        $this->post('/order/'.$order->public_token.'/cancel')->assertRedirect('/order/'.$order->public_token);

        $this->assertNotNull($order->refresh()->cancelled_at);
    }
}
