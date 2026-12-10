<?php

namespace Tests\Feature\Shop;

use App\Enums\AttentionReason;
use App\Enums\PaymentState;
use App\Enums\SendingState;
use App\Enums\SettingKey;
use App\Http\Controllers\Shop\OrderController;
use App\Models\Order;
use App\Models\Page;
use App\Models\Shipment;
use App\Payments\CustomerFacts;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Cart\Cart;
use App\Shop\Checkout\LineRequest;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * The buyer's own page for her order (plan sections 5 and 11): each state
 * it shows, that it never decides "paid" itself, what of the buyer it
 * shows, and how its address is guarded. Every buyer here is made up.
 */
class OrderPageTest extends TestCase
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
    }

    private function buyer(): CustomerFacts
    {
        return new CustomerFacts(
            email: 'grace.sample@example.com', name: 'Grace Sample', shippingName: 'Grace Sample',
            line1: '22 Sample Avenue', line2: 'Apartment 3', city: 'Sampleton', state: 'OR', postalCode: '00001', country: 'US',
        );
    }

    /** An order at the payment page, for an original and two prints. */
    private function waitingOrder(): Order
    {
        $piece = $this->sellable(12000);
        $print = $this->printOf($piece, 4500);

        return $this->orderAtThePaymentPage(LineRequest::original($piece->id), LineRequest::print($print->id, 2));
    }

    private function paidOrder(): Order
    {
        $order = $this->waitingOrder();
        $this->deliver(Control::pay($this->referenceOf($order), $this->buyer()))->assertOk();

        return $order->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function page(Order $order): array
    {
        return $this->get('/order/'.$order->public_token)->assertOk()->viewData('page')['props'];
    }

    public function test_an_order_waiting_for_its_payment_says_it_is_being_confirmed_and_shows_nothing_of_a_buyer(): void
    {
        $order = $this->waitingOrder();
        $page = $this->page($order);

        $this->assertSame('confirming', $page['order']['state']);
        $this->assertSame($order->number, $page['order']['number']);
        $this->assertSame('/order/'.$order->public_token.'/check', $page['checkHref']);
        $this->assertSame('/order/'.$order->public_token.'/pay', $page['payHref'], 'the payment page is still open');
        $this->assertSame('/cart', $page['cartHref']);
        $this->assertArrayNotHasKey('sendTo', $page['order']);
        $this->assertArrayNotHasKey('email', $page['order']);
        $this->assertSame(['subtotal' => '$210.00', 'shipping' => '$15.00', 'total' => '$225.00'], $page['order']['totals']);
        $this->assertSame([['Original', 1, '$120.00'], ['Print, A4', 2, '$90.00']], array_map(fn (array $line) => [$line['detail'], $line['quantity'], $line['total']], $page['order']['lines']));
    }

    public function test_the_page_never_calls_an_order_paid_before_the_shop_has_recorded_it(): void
    {
        $order = $this->waitingOrder();

        // She paid, and the gateway's message has not arrived (it is lost).
        Control::pay($this->referenceOf($order), $this->buyer());

        $this->assertSame('confirming', $this->page($order)['order']['state'], 'looking at the page changes nothing');
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);

        // The page asks the shop to check, and the shop asks the gateway.
        $this->post('/order/'.$order->public_token.'/check')->assertRedirect('/order/'.$order->public_token)->assertStatus(303);

        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        $page = $this->page($order);
        $this->assertSame('paid', $page['order']['state']);
        $this->assertNull($page['checkHref']);
        $this->assertNull($page['payHref']);
    }

    public function test_checking_is_limited_for_one_order_and_then_answers_as_the_site_has_it(): void
    {
        config(['shop.reconcile.on_demand_per_minute' => 2]);
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);

        $this->post('/order/'.$order->public_token.'/check')->assertStatus(303);
        $this->post('/order/'.$order->public_token.'/check')->assertStatus(303);

        // Paid now, but the minute's checks are used up.
        Control::pay($reference, $this->buyer());
        $this->post('/order/'.$order->public_token.'/check')->assertStatus(303);
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        $this->assertSame('confirming', $this->page($order)['order']['state']);

        $this->travel(61)->seconds();
        $this->post('/order/'.$order->public_token.'/check')->assertStatus(303);
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
    }

    public function test_a_paid_order_shows_its_lines_totals_and_the_address_as_she_typed_it(): void
    {
        $order = $this->paidOrder();
        $page = $this->page($order);

        $this->assertSame('paid', $page['order']['state']);
        $this->assertSame(['name' => 'Grace Sample', 'lines' => ['22 Sample Avenue', 'Apartment 3', 'Sampleton, OR 00001', 'US']], $page['order']['sendTo']);
        $this->assertSame('grace.sample@example.com', $page['order']['email']);
        $this->assertSame('$225.00', $page['order']['totals']['total']);
        $this->assertSame([], $page['order']['shipments']);
        $this->assertArrayHasKey('image', $page['order']['lines'][0]);
        $this->assertSame($order->created_at?->format('F j, Y'), $page['order']['placed']);

        // Nothing of the payment, of the studio, or of any record's number.
        $sent = json_encode($page);

        foreach (['fake_cs_', 'fake_pi_', $order->submission_key, $this->referenceOf($order), 'studio_note', 'attention', 'payment_reference', 'gateway'] as $private) {
            $this->assertStringNotContainsString($private, $sent, $private);
        }
    }

    public function test_an_order_that_has_been_sent_shows_its_tracking(): void
    {
        $order = $this->paidOrder();
        DB::table('order_items')->where('order_id', $order->id)->update(['sending_state' => SendingState::Sent->value, 'sent_at' => now()]);
        Shipment::factory()->create(['order_id' => $order->id, 'carrier' => 'USPS', 'tracking_number' => '9400 1000 0000 0000 0000 00', 'sent_at' => now()]);

        $page = $this->page($order);

        $this->assertSame('sent', $page['order']['state']);
        $this->assertSame([['carrier' => 'USPS', 'tracking' => '9400 1000 0000 0000 0000 00', 'sent' => now()->format('F j, Y')]], $page['order']['shipments']);
    }

    public function test_an_order_that_was_not_paid_offers_the_way_back_to_the_cart(): void
    {
        $order = $this->waitingOrder();
        $this->deliver(Control::expire($this->referenceOf($order)))->assertOk();

        $page = $this->page($order);

        $this->assertSame('not-completed', $page['order']['state']);
        $this->assertSame('/cart', $page['cartHref']);
        $this->assertNull($page['checkHref']);
        $this->assertNull($page['payHref']);
        $this->assertArrayNotHasKey('sendTo', $page['order']);
    }

    public function test_cancelled_refunded_and_partly_refunded_orders_say_so(): void
    {
        $cancelled = $this->waitingOrder();
        $this->deliver(Control::expire($this->referenceOf($cancelled)))->assertOk();
        DB::table('orders')->where('id', $cancelled->id)->update(['cancelled_at' => now()]);
        $this->assertSame('cancelled', $this->page($cancelled)['order']['state']);

        $refunded = $this->paidOrder();
        $this->deliver(Control::refund($this->referenceOf($refunded)))->assertOk();
        $page = $this->page($refunded->refresh());
        $this->assertSame(PaymentState::Refunded, $refunded->payment_state);
        $this->assertSame('refunded', $page['order']['state']);
        $this->assertSame('$225.00', $page['order']['totals']['refunded']);

        $partly = $this->paidOrder();
        $this->deliver(Control::refund($this->referenceOf($partly), 4500))->assertOk();
        $page = $this->page($partly->refresh());
        $this->assertSame(PaymentState::PartlyRefunded, $partly->payment_state);
        $this->assertSame('paid', $page['order']['state'], 'an order refunded in part is still an order');
        $this->assertSame('$45.00', $page['order']['totals']['refunded']);
    }

    public function test_an_order_that_needs_attention_says_only_that_someone_will_be_in_touch(): void
    {
        $order = $this->waitingOrder();
        $reference = $this->referenceOf($order);

        // The gateway states a total that is not the order's.
        Control::misstate($reference, ['total_cents' => 99]);
        $this->deliver(Control::pay($reference, $this->buyer()));

        $order->refresh();
        $this->assertTrue($order->needsAttention());
        $this->assertSame(AttentionReason::AmountMismatch, $order->attention_reason);

        $page = $this->page($order);

        $this->assertSame('attention', $page['order']['state']);
        $this->assertNull($page['checkHref'], 'nothing for the page to ask');
        $this->assertNull($page['payHref']);
        $this->assertStringNotContainsString((string) $order->attention_note, json_encode($page));
        $this->assertStringNotContainsString('mismatch', strtolower((string) json_encode($page)));
    }

    public function test_the_state_is_decided_in_one_place_with_trouble_first(): void
    {
        $order = $this->paidOrder();
        $this->assertSame('paid', OrderController::state($order));

        $order->raiseAttention(AttentionReason::PaidAfterClosed, 'A note for the studio.');
        $this->assertSame('attention', OrderController::state($order->refresh()));

        $order->resolveAttention(null, 'Looked at.');
        $this->assertSame('paid', OrderController::state($order->refresh()));
    }

    public function test_go_to_the_payment_page_leads_back_to_the_one_page_while_it_is_open(): void
    {
        $order = $this->waitingOrder();
        $payAt = $this->checkoutOf($order)->page_url;

        $this->post('/order/'.$order->public_token.'/pay')->assertRedirect($payAt);
        $this->withHeaders(['X-Inertia' => 'true'])->post('/order/'.$order->public_token.'/pay')->assertStatus(409)->assertHeader('X-Inertia-Location', $payAt);
        $this->flushHeaders();

        // Once its time has come it is not offered again.
        $this->travel((int) config('shop.checkout.page_minutes') + 1)->minutes();
        $this->assertNull($this->page($order)['payHref']);
        $this->post('/order/'.$order->public_token.'/pay')->assertRedirect('/order/'.$order->public_token);

        // Nor of an order that is paid.
        $paid = $this->paidOrder();
        $this->post('/order/'.$paid->public_token.'/pay')->assertRedirect('/order/'.$paid->public_token);
    }

    public function test_a_wrong_address_is_the_sites_plain_not_found(): void
    {
        $order = $this->paidOrder();
        $missing = $this->get('/no-such-page')->assertNotFound();
        $wrong = [
            'one letter changed' => substr($order->public_token, 0, 63).($order->public_token[63] === 'a' ? 'b' : 'a'),
            'another case' => strtolower($order->public_token) === $order->public_token ? strtoupper($order->public_token) : strtolower($order->public_token),
            'too short' => substr($order->public_token, 0, 40),
            'too long' => $order->public_token.'a',
            'the order number' => $order->number,
            'the record number' => (string) $order->id,
            'not a token' => str_repeat('%27', 20),
        ];

        foreach ($wrong as $what => $token) {
            $response = $this->get('/order/'.$token);

            $response->assertNotFound();
            $this->assertSame($missing->viewData('page')['component'], $response->viewData('page')['component'], $what);
            $this->assertSame(array_keys($missing->viewData('page')['props']), array_keys($response->viewData('page')['props']), $what);
            $this->assertStringNotContainsString('Grace', (string) $response->getContent(), $what);

            foreach (['check', 'pay'] as $action) {
                $this->assertContains($this->post('/order/'.$token.'/'.$action)->getStatusCode(), [404, 405], $what);
            }
        }

        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
    }

    public function test_the_page_is_not_listed_not_cached_and_its_address_is_not_passed_on_or_remembered(): void
    {
        config(['site.allow_indexing' => true]);
        $order = $this->paidOrder();
        $address = '/order/'.$order->public_token;

        $response = $this->get($address)->assertOk();

        $response->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $response->assertInertia(fn ($page) => $page->where('meta.robots', 'noindex, nofollow')->missing('meta.canonical')->missing('meta.image')->where('auth.user', null));
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow"', (string) $response->getContent());

        // Not what "back" means to the session afterwards.
        $this->assertStringNotContainsString($order->public_token, json_encode(session()->all()));

        $checked = $this->post($address.'/check');
        $checked->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('no-store', (string) $checked->headers->get('Cache-Control'));

        // In no sitemap, and crawlers are told to keep out.
        $this->assertStringNotContainsString('/order', $this->get('/sitemap.xml')->streamedContent());
        $this->assertStringNotContainsString('/cart', $this->get('/sitemap.xml')->streamedContent());
        $robots = (string) $this->get('/robots.txt')->getContent();

        foreach (['/cart', '/checkout', '/order', '/fake-gateway'] as $path) {
            $this->assertStringContainsString("Disallow: {$path}\n", $robots);
        }
    }

    public function test_nothing_of_the_buyer_is_written_to_the_log_by_these_pages(): void
    {
        Log::spy();
        $order = $this->waitingOrder();

        $this->post('/fake-gateway/pay/'.$this->referenceOf($order), [
            'action' => 'pay', 'name' => 'Grace Sample', 'email' => 'grace.sample@example.com', 'line1' => '22 Sample Avenue',
            'line2' => '', 'city' => 'Sampleton', 'state' => 'OR', 'postal_code' => '00001',
        ])->assertRedirect();
        $this->get('/order/'.$order->public_token)->assertOk();
        $this->post('/order/'.$order->public_token.'/check');

        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical'] as $level) {
            Log::shouldNotHaveReceived($level, fn (...$arguments) => (bool) preg_match('/Grace|Sample|22 Sample|00001|'.preg_quote($order->public_token, '/').'/', json_encode($arguments)));
        }
    }

    public function test_an_orders_page_is_honoured_with_the_shop_off_and_then_offers_no_cart(): void
    {
        $order = $this->paidOrder();
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);

        $page = $this->page($order);

        $this->assertSame('paid', $page['order']['state']);
        $this->assertNull($page['cartHref']);
        $this->assertNotContains('Cart', collect($page['site']['nav'])->pluck('label')->all());
    }

    public function test_only_pieces_still_on_the_site_are_linked_and_pictured_and_policies_are_linked_when_set(): void
    {
        $order = $this->paidOrder();
        $piece = $order->items()->firstOrFail()->artwork()->firstOrFail();
        $policy = Page::factory()->published()->create(['title' => 'Returns']);
        app(SiteSettings::class)->set(SettingKey::ReturnsPolicyPage, $policy->id);

        $page = $this->page($order);
        $this->assertSame('/artwork/'.$piece->slug, $page['order']['lines'][0]['href']);
        $this->assertSame([['label' => 'Returns', 'href' => '/'.$policy->slug]], $page['policies']);

        $piece->unpublish();

        $line = $this->page($order)['order']['lines'][0];
        $this->assertArrayNotHasKey('href', $line);
        $this->assertArrayNotHasKey('image', $line);
        $this->assertSame('Heron at Dusk', $line['title'], 'the order keeps its own copy of what was bought');
    }

    public function test_seeing_the_paid_order_empties_the_cart_it_came_from(): void
    {
        $this->addOriginal($this->sellable(title: 'Carted Stone'));
        $this->checkOut();
        $order = Order::query()->sole();
        $this->deliver(Control::pay($this->referenceOf($order), $this->buyer()))->assertOk();

        $page = $this->page($order);

        $this->assertNotContains('/cart', collect($page['site']['nav'])->pluck('href')->all(), 'an empty cart has no link in the navigation');
        $this->assertTrue(app(Cart::class)->isEmpty());
    }
}
