<?php

namespace Tests\Feature\Shop;

use App\Enums\Availability;
use App\Enums\PaymentState;
use App\Models\Order;
use App\Shop\Checkout\LineRequest;
use App\Shop\ShopAddresses;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * FAKE. The fake gateway's payment page: what each of its buttons does,
 * and that it does not exist in production or beside a real gateway.
 * Every buyer here is made up.
 */
class FakeGatewayPageTest extends TestCase
{
    use MakesPublicPieces;
    use RefreshDatabase;
    use RunsTheShop;
    use UsesTheCart;

    private Order $order;

    private string $address;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        $this->openTheShop(shippingCents: 1500);

        $piece = $this->sellable(12000);
        $this->order = $this->orderAtThePaymentPage(LineRequest::original($piece->id), LineRequest::print($this->printOf($piece, 4500)->id, 2));
        $this->address = '/fake-gateway/pay/'.$this->referenceOf($this->order);
    }

    /**
     * @param  array<string, string>  $changes
     * @return array<string, string>
     */
    private function press(string $action, array $changes = []): array
    {
        return ['action' => $action, 'name' => 'Grace Sample', 'email' => 'grace.sample@example.com', 'line1' => '22 Sample Avenue', 'line2' => 'Apartment 3', 'city' => 'Sampleton', 'state' => 'OR', 'postal_code' => '00001', ...$changes];
    }

    public function test_the_page_says_plainly_that_it_is_a_test_and_shows_what_is_to_be_paid(): void
    {
        $this->assertSame(config('app.url').$this->address, $this->checkoutOf($this->order)->page_url);

        $response = $this->get($this->address)->assertOk();

        $response->assertInertia(fn ($page) => $page
            ->component('site/fake-gateway')
            ->where('checkout.order', $this->order->number)
            ->where('checkout.open', true)
            ->where('checkout.total', '$225.00')
            ->where('checkout.lines.0.amount', '$120.00')
            ->where('checkout.lines.1.quantity', 2)
            ->where('buyer.name', 'Ada Example')
            ->where('action', $this->address)
            ->where('orderHref', ShopAddresses::order($this->order))
            ->where('cartHref', ShopAddresses::cart())
            ->where('meta.robots', 'noindex, nofollow')
            ->where('auth.user', null)
        );
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_pay_delivers_the_signed_message_and_sends_the_buyer_to_her_order(): void
    {
        $this->post($this->address, $this->press('pay'))->assertRedirect(ShopAddresses::order($this->order));

        $order = $this->order->refresh();
        $this->assertSame(PaymentState::Paid, $order->payment_state);
        $this->assertSame(['Grace Sample', 'grace.sample@example.com', '22 Sample Avenue', 'Apartment 3', 'Sampleton', 'OR', '00001', 'US'], [$order->shipping_name, $order->email, $order->shipping_line1, $order->shipping_line2, $order->shipping_city, $order->shipping_state, $order->shipping_postal_code, $order->shipping_country]);
        $this->assertSame(Availability::Sold, $order->items()->firstOrFail()->artwork()->firstOrFail()->availability);

        // The page is then closed, and a second press pays nothing twice.
        $this->get($this->address)->assertInertia(fn ($page) => $page->where('checkout.open', false)->where('checkout.paid', true));
        $this->post($this->address, $this->press('pay'))->assertRedirect($this->address)->assertSessionHasErrors(['action' => 'That payment page was already paid.']);
    }

    public function test_an_inertia_press_leaves_for_the_next_page_as_a_whole_new_page(): void
    {
        $this->withHeaders(['X-Inertia' => 'true'])->post($this->address, $this->press('pay'))
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', ShopAddresses::order($this->order));
    }

    public function test_pay_and_lose_the_message_leaves_the_order_waiting_until_its_page_asks(): void
    {
        $this->post($this->address, $this->press('pay-lose-message'))->assertRedirect(ShopAddresses::order($this->order));

        $this->assertSame(PaymentState::Waiting, $this->order->refresh()->payment_state);
        $this->get('/order/'.$this->order->public_token)->assertInertia(fn ($page) => $page->where('order.state', 'confirming'));

        $this->post('/order/'.$this->order->public_token.'/check');

        $this->assertSame(PaymentState::Paid, $this->order->refresh()->payment_state);
        $this->get('/order/'.$this->order->public_token)->assertInertia(fn ($page) => $page->where('order.state', 'paid')->where('order.sendTo.name', 'Grace Sample'));
    }

    public function test_a_wrong_amount_is_never_called_paid(): void
    {
        $this->post($this->address, $this->press('pay-wrong-amount'))->assertRedirect(ShopAddresses::order($this->order));

        $order = $this->order->refresh();
        $this->assertNotSame(PaymentState::Paid, $order->payment_state);
        $this->assertTrue($order->needsAttention());
        $this->get('/order/'.$order->public_token)->assertInertia(fn ($page) => $page->where('order.state', 'attention'));
    }

    public function test_a_payment_in_the_last_moment_is_a_payment(): void
    {
        $this->travel((int) config('shop.checkout.page_minutes') + 1)->minutes();

        $this->post($this->address, $this->press('pay'))->assertRedirect($this->address)->assertSessionHasErrors(['action']);
        $this->assertSame(PaymentState::Waiting, $this->order->refresh()->payment_state);

        $this->post($this->address, $this->press('pay-late'))->assertRedirect(ShopAddresses::order($this->order));
        $this->assertTrue($this->order->refresh()->payment_state->wasPaid() || $this->order->needsAttention(), 'a late payment is applied as a payment, never dropped');
    }

    public function test_letting_the_page_run_out_gives_back_what_was_held_and_leaving_changes_nothing(): void
    {
        $piece = $this->order->items()->firstOrFail()->artwork()->firstOrFail();

        // Leaving: back to the cart, and the page stays open.
        $this->post($this->address, ['action' => 'leave'])->assertRedirect(ShopAddresses::cart());
        $this->assertSame(PaymentState::Waiting, $this->order->refresh()->payment_state);
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);
        $this->get($this->address)->assertInertia(fn ($page) => $page->where('checkout.open', true));

        $this->post($this->address, ['action' => 'expire'])->assertRedirect(ShopAddresses::cart());
        $this->assertSame(PaymentState::NotCompleted, $this->order->refresh()->payment_state);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->get($this->address)->assertInertia(fn ($page) => $page->where('checkout.open', false)->where('checkout.paid', false));
    }

    public function test_the_made_up_buyer_is_validated_and_only_the_known_buttons_exist(): void
    {
        $this->post($this->address, $this->press('pay', ['name' => '', 'email' => 'not-an-address', 'postal_code' => str_repeat('9', 30)]))
            ->assertRedirect($this->address)
            ->assertSessionHasErrors(['name' => 'Fill this in (a made-up one will do).', 'email' => 'That does not look like an email address.', 'postal_code' => 'That is too long.']);

        $this->post($this->address, $this->press('refund-everything'))->assertNotFound();
        $this->post($this->address, [])->assertNotFound();
        $this->assertSame(PaymentState::Waiting, $this->order->refresh()->payment_state);
    }

    public function test_an_unknown_reference_is_not_found(): void
    {
        $this->get('/fake-gateway/pay/fake_cs_nosuchpage')->assertNotFound();
        $this->post('/fake-gateway/pay/fake_cs_nosuchpage', $this->press('pay'))->assertNotFound();
        $this->get('/fake-gateway')->assertNotFound();
        $this->get('/fake-gateway/pay')->assertNotFound();
    }

    public function test_the_page_does_not_exist_beside_a_real_gateway(): void
    {
        config(['shop.gateway' => 'stripe', 'shop.stripe.secret' => 'sk_test_made_up_for_this_test']);

        $this->get($this->address)->assertNotFound();
        $this->post($this->address, $this->press('pay'))->assertNotFound();
        $this->assertSame(PaymentState::Waiting, $this->order->refresh()->payment_state);
    }

    public function test_the_page_does_not_exist_in_production(): void
    {
        // Asked of an application that runs as production: refused, whatever the gateway setting says.
        $this->app->detectEnvironment(fn () => 'production');

        try {
            $this->get($this->address)->assertNotFound();
            // (In production a form is asked for its token; that is not what is tested here.)
            $this->withoutMiddleware(PreventRequestForgery::class)->post($this->address, $this->press('pay'))->assertNotFound();
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }

        $this->assertSame(PaymentState::Waiting, $this->order->refresh()->payment_state);

        // And an application started as production does not register the routes at all.
        $this->app->detectEnvironment(fn () => 'production');

        try {
            $router = new Router($this->app['events'], $this->app);
            $previous = Route::getFacadeRoot();
            Route::swap($router);

            try {
                $router->middleware('web')->group(base_path('routes/web.php'));
                $router->getRoutes()->refreshNameLookups();
                $names = array_keys($router->getRoutes()->getRoutesByName());
            } finally {
                Route::swap($previous);
            }
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }

        $this->assertContains('cart', $names);
        $this->assertContains('order.show', $names);
        $this->assertNotContains('fake-gateway.pay', $names);
        $this->assertNotContains('fake-gateway.act', $names);
    }
}
