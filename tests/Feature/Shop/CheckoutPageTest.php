<?php

namespace Tests\Feature\Shop;

use App\Enums\Availability;
use App\Enums\PaymentState;
use App\Enums\SettingKey;
use App\Models\Order;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Cart\Cart;
use App\Shop\Cart\CartWords;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\LineChange;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\StartCheckout;
use App\Shop\ShopAddresses;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * "Check out" on the cart page (plan section 5, "Starting"): the form's
 * submission name, what the page showed, every answer StartCheckout can
 * give and where each one leads, and how often it may be pressed.
 */
class CheckoutPageTest extends TestCase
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

    // PayAt -------------------------------------------------------------------

    public function test_check_out_writes_the_order_at_the_servers_prices_and_sends_her_to_the_payment_page(): void
    {
        $piece = $this->sellable(12000);
        $print = $this->printOf($piece, 4500);
        $this->addOriginal($piece);
        $this->addPrint($piece, $print, 2);

        $form = $this->cartPage()['checkout']['form'];
        $this->assertTrue(Str::isUuid($form['submission']));
        $this->assertSame(1500, $form['shown']['shipping']);

        $response = $this->checkOut();

        $order = Order::query()->sole();
        $payAt = $this->checkoutOf($order)->page_url;

        $response->assertRedirect($payAt);
        $this->assertStringContainsString('/fake-gateway/pay/', (string) $payAt);
        $this->assertSame([$form['submission'], 21000, 1500, 22500], [$order->submission_key, $order->subtotal_cents, $order->shipping_cents, $order->total_cents]);
        $this->assertSame(StartCheckout::sourceHash(app(Cart::class)->visitor()), $order->source_hash);
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);

        // The cart is not cleared by starting: she may come back.
        $this->assertSame(3, app(Cart::class)->count());
    }

    public function test_an_inertia_press_is_sent_to_the_payment_page_as_a_whole_new_page(): void
    {
        $this->addOriginal($this->sellable());

        $response = $this->checkOut(inertia: true);

        $response->assertStatus(409);
        $this->assertSame($this->checkoutOf(Order::query()->sole())->page_url, $response->headers->get('X-Inertia-Location'));
    }

    public function test_the_same_press_again_finds_the_same_order_and_the_same_payment_page(): void
    {
        $this->addOriginal($this->sellable());
        $form = json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);

        $first = $this->checkOut($form)->headers->get('Location');
        // A double press, a retry, or Back and "Check out" again.
        $second = $this->checkOut($form)->headers->get('Location');
        $third = $this->checkOut()->headers->get('Location');

        $this->assertSame($first, $second);
        $this->assertSame($first, $third);
        $this->assertSame(1, Order::query()->count());

        // The cart page says she has started, and how to go on.
        $page = $this->cartPage();
        $token = Order::query()->sole()->public_token;
        $this->assertSame(['href' => '/order/'.$token, 'same' => true, 'cancelHref' => '/order/'.$token.'/cancel'], $page['waiting']);
        $this->assertArrayNotHasKey('problem', $page['lines'][0], 'what her own order holds is not "being bought by someone"');
        $this->assertFalse($page['checkout']['blocked']);
        $this->assertSame($form['submission'], $page['checkout']['form']['submission']);
    }

    public function test_back_from_the_payment_page_finds_the_cart_as_it_was_and_paying_empties_it(): void
    {
        $piece = $this->sellable();
        $this->addOriginal($piece);
        $this->checkOut();
        $order = Order::query()->sole();

        // She leaves the payment page without paying.
        $this->assertCount(1, $this->cartPage()['lines']);

        // She goes on and pays.
        $this->post('/fake-gateway/pay/'.$this->referenceOf($order), ['action' => 'pay', ...$this->buyer()])
            ->assertRedirect(ShopAddresses::order($order));

        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);

        $page = $this->cartPage();
        $this->assertSame([], $page['lines'], 'the cart is cleared once the order is paid');
        $this->assertNull($page['waiting']);
        $this->assertNotContains('/cart', collect($page['site']['nav'])->pluck('href')->all(), 'an empty cart has no link in the navigation');

        // The next cart is a new form.
        $this->addOriginal($this->sellable(title: 'Another Stone'));
        $this->assertNotSame($order->submission_key, $this->cartPage()['checkout']['form']['submission']);
    }

    /**
     * Found after work package 5: an order paid a wrong amount still waits
     * (nothing is called paid) and needs a person. Her cart went on saying
     * she had "not finished" paying, kept its "Cart (1)", offered a
     * "Cancel that order" that did nothing, and, once she added another
     * piece, could not be checked out at all.
     */
    public function test_an_order_whose_payment_is_being_looked_into_leaves_her_cart_and_is_not_in_the_way_of_the_next(): void
    {
        $piece = $this->sellable();
        $this->addOriginal($piece);
        $this->checkOut();
        $order = Order::query()->sole();

        $this->post('/fake-gateway/pay/'.$this->referenceOf($order), ['action' => 'pay-wrong-amount', ...$this->buyer()])
            ->assertRedirect(ShopAddresses::order($order));
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        $this->assertTrue($order->needsAttention());

        $page = $this->cartPage();
        $this->assertSame([], $page['lines'], 'what that order holds is no longer in her cart');
        $this->assertNull($page['waiting'], 'she is not told she has not finished paying');
        $this->assertNotContains('/cart', collect($page['site']['nav'])->pluck('href')->all(), 'an empty cart has no link in the navigation');
        $this->assertSame([CartWords::BEING_LOOKED_INTO], $page['notices']);
        $this->assertSame([], $this->cartPage()['notices'], 'said once');

        // The next piece is a new form, and can be checked out.
        $this->addOriginal($this->sellable(title: 'Another Stone'));
        $page = $this->cartPage();
        $this->assertCount(1, $page['lines']);
        $this->assertFalse($page['checkout']['blocked']);
        $this->assertNotSame($order->submission_key, $page['checkout']['form']['submission']);
        $this->checkOut();
        $this->assertSame(2, Order::query()->count());
        // The first order is as it was: still held for the studio to settle.
        $this->assertTrue($order->refresh()->needsAttention());
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);
    }

    public function test_a_cart_changed_since_keeps_what_the_order_being_looked_into_does_not_hold(): void
    {
        $piece = $this->sellable();
        $other = $this->sellable(title: 'Another Stone');
        $this->addOriginal($piece);
        $this->checkOut();
        $order = Order::query()->sole();
        $this->addOriginal($other);

        $this->post('/fake-gateway/pay/'.$this->referenceOf($order), ['action' => 'pay-wrong-amount', ...$this->buyer()]);

        $page = $this->cartPage();
        $this->assertSame(['Another Stone'], array_column($page['lines'], 'title'));
        $this->assertNull($page['waiting']);
        $this->assertFalse($page['checkout']['blocked']);
        $this->assertSame([CartWords::BEING_LOOKED_INTO], $page['notices']);
    }

    // Changed -------------------------------------------------------------------

    public function test_a_price_changed_between_the_cart_and_the_press_orders_nothing_and_says_what(): void
    {
        $piece = $this->sellable(12000);
        $print = $this->printOf($piece, 4500);
        $this->addOriginal($piece);
        $this->addPrint($piece, $print);
        $form = json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);

        $piece->update(['price_cents' => 15000]);
        $print->update(['price_cents' => 5000]);
        app(SiteSettings::class)->set(SettingKey::ShippingFlatCents, 2000);

        $this->checkOut($form)->assertRedirect('/cart');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(Availability::Available, $piece->refresh()->availability);

        $page = $this->cartPage();
        $this->assertSame([
            'The price of “Heron at Dusk” has changed from $120.00 to $150.00. Your cart now shows the new price.',
            'The price of the A4 print of “Heron at Dusk” has changed from $45.00 to $50.00. Your cart now shows the new price.',
            'Shipping has changed from $15.00 to $20.00. Your cart now shows the new amount.',
        ], $page['notices']);
        $this->assertSame('$220.00', $page['totals']['total']);

        // Said once.
        $this->assertSame([], $this->notices());

        // The page as it is now can be checked out.
        $this->checkOut()->assertRedirectContains('/fake-gateway/pay/');
        $this->assertSame(22000, Order::query()->sole()->total_cents);
    }

    public function test_a_browser_cannot_set_a_price_it_can_only_be_told_the_price_changed(): void
    {
        $piece = $this->sellable(12000);
        $this->addOriginal($piece);
        $form = json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);
        $line = array_key_first($form['shown']['lines']);

        $this->checkOut([...$form, 'shown' => ['lines' => [$line => 1], 'shipping' => 0]])->assertRedirect('/cart');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame([
            'The price of “Heron at Dusk” has changed from $0.01 to $120.00. Your cart now shows the new price.',
            'Shipping has changed from $0.00 to $15.00. Your cart now shows the new amount.',
        ], $this->notices());
    }

    public function test_what_someone_else_did_meanwhile_is_explained_line_by_line(): void
    {
        $held = $this->sellable(6000, 'Held Stone');
        $sold = $this->sellable(7000, 'Sold Stone');
        $gone = $this->sellable(8000, 'Gone Stone');
        $printed = $this->sellable(5000, 'Printed Stone');
        $few = $this->printOf($printed, 4500, stock: 3, label: 'A4');
        $none = $this->printOf($printed, 3000, stock: 1, label: 'A5');

        foreach ([$held, $sold, $gone] as $piece) {
            $this->addOriginal($piece);
        }

        $this->addPrint($printed, 'A4', 3);
        $this->addPrint($printed, 'A5', 1);
        $form = json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);

        // Meanwhile, elsewhere.
        $this->orderAtThePaymentPage(LineRequest::original($held->id), LineRequest::print($few->id, 2), LineRequest::print($none->id, 1));
        $sold->update(['availability' => Availability::Sold]);
        $gone->unpublish();

        // The page she has open does not know: the press finds out.
        $this->post('/checkout', $form)->assertRedirect('/cart');
        $this->assertSame(['Something in your cart cannot be ordered as it stands. It is marked below.'], $this->notices());

        // The cart is read before anything is asked for, so this press is
        // refused at the cart with every line marked.
        $this->assertSame(1, Order::query()->count(), 'only the other buyer\'s order');
        $problems = collect($this->cartPage()['lines'])->pluck('problem')->all();

        $this->assertSame([
            CartWords::beingBought('“Held Stone”'),
            CartWords::sold('“Sold Stone”'),
            CartWords::unavailable(null),
            CartWords::fewerLeft('The A4 print of “Printed Stone”', 1),
            CartWords::soldOut('The A5 print of “Printed Stone”'),
        ], $problems);
    }

    public function test_every_kind_of_change_startcheckout_reports_has_its_sentence(): void
    {
        // The race the cart page cannot see: the other buyer's hold lands
        // between the cart being read and the order being written.
        $piece = $this->sellable(6000, 'Raced Stone');
        $this->addOriginal($piece);
        $form = json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);

        // Someone else's hold is there, and the piece's row still reads
        // "available", as a read a moment old would: the cart page sees
        // nothing wrong, and StartCheckout's own answer is what she gets.
        $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        DB::table('artworks')->where('id', $piece->id)->update(['availability' => 'available']);

        $this->checkOut($form)->assertRedirect('/cart');

        $this->assertSame(['Someone is paying for “Raced Stone” at this moment, so it cannot be ordered just now. If their payment is not completed it becomes available again, usually within the hour.'], $this->notices());
        $this->assertSame(1, Order::query()->count());

        // And each of the others, as a sentence.
        foreach (ChangeKind::cases() as $kind) {
            $sentence = CartWords::explain(new LineChange($kind, 0, wasCents: 100, nowCents: 200, left: 2), '“A Stone”');
            $this->assertNotSame('', $sentence, $kind->value);
            $this->assertStringEndsWith('.', $sentence);
            $this->assertNotSame('', CartWords::explain(new LineChange($kind), null), $kind->value.' without a name or amounts');
        }

        $this->assertSame('Paying for “A Stone” was started from your browser or your connection a short while ago and not finished. So that others have a chance to buy it, please wait about 10 minutes before checking out with it again.', CartWords::heldRecently('“A Stone”'));
    }

    public function test_a_buyer_who_let_a_piece_go_is_asked_to_wait_before_holding_it_again(): void
    {
        $piece = $this->sellable(6000, 'Let Go Stone');
        $this->addOriginal($piece);
        $this->checkOut();
        $order = Order::query()->sole();

        // Her payment page runs out unpaid.
        $this->post('/fake-gateway/pay/'.$this->referenceOf($order), ['action' => 'expire'])->assertRedirect(ShopAddresses::cart());
        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);

        // The cart is still hers, with a new form.
        $page = $this->cartPage();
        $this->assertCount(1, $page['lines']);
        $this->assertNull($page['waiting']);
        $this->assertNotSame($order->submission_key, $page['checkout']['form']['submission']);
        // She is told why her cart is back, once; and, since "Check out"
        // would now ask her to wait for the piece that was let go, the
        // same notice says so, and does not invite her to check out again
        // (design audit AU-30).
        $this->assertSame(['That payment was not completed, and nothing was charged. Your cart is still here. So that others have a chance to buy “Let Go Stone”, please wait about 10 minutes before checking out with it again.'], $page['notices']);
        $this->assertSame([CartWords::notCompletedAndWait(['“Let Go Stone”'])], $page['notices']);
        $this->assertSame([], $this->notices());

        $this->checkOut()->assertRedirect('/cart');
        $this->assertSame([CartWords::heldRecently('“Let Go Stone”')], $this->notices());
        $this->assertSame(1, Order::query()->count());

        // After the wait she can.
        $this->travel((int) config('shop.holds.cooldown_minutes') + 1)->minutes();
        $this->checkOut()->assertRedirectContains('/fake-gateway/pay/');
    }

    // TryAgain ------------------------------------------------------------------

    public function test_a_gateway_that_does_not_answer_keeps_the_same_form_and_asks_her_to_try_again(): void
    {
        $piece = $this->sellable();
        $this->addOriginal($piece);
        $form = json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);
        Control::script('open', Control::NO_ANSWER);

        $this->checkOut($form)->assertRedirect('/cart');

        $page = $this->cartPage();
        $this->assertSame([CartWords::TRY_AGAIN], $page['notices']);
        $this->assertTrue($page['checkout']['retry'], 'the button says "Try again"');
        $this->assertSame($form['submission'], $page['checkout']['form']['submission'], 'the same submission name');
        $this->assertFalse($page['checkout']['blocked']);
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability, 'what she chose is kept for her');

        // "Try again" is said once, with the button; then the page is as usual.
        $this->get('/cart')->assertInertia(fn ($page) => $page->where('checkout.retry', false));

        $this->checkOut()->assertRedirectContains('/fake-gateway/pay/');
        $this->assertSame(1, Order::query()->count());
    }

    // NotCompleted, SeeOrder ------------------------------------------------------

    public function test_an_order_the_gateway_refused_is_not_completed_and_the_next_press_is_a_new_form(): void
    {
        $piece = $this->sellable();
        $this->addOriginal($piece);
        $form = json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);
        Control::script('open', Control::REFUSE);

        $this->checkOut($form)->assertRedirect('/cart');

        $refused = Order::query()->sole();
        $this->assertSame(PaymentState::NotCompleted, $refused->payment_state);

        $page = $this->cartPage();
        $this->assertSame([CartWords::NOT_COMPLETED], $page['notices']);
        $this->assertCount(1, $page['lines']);
        $this->assertNotSame($form['submission'], $page['checkout']['form']['submission']);
        $this->assertNull($page['waiting']);

        // The old page's form is no longer this cart's.
        $this->checkOut($form)->assertRedirect('/cart');
        $this->assertSame([CartWords::CART_CHANGED], $this->notices());

        $this->checkOut()->assertRedirectContains('/fake-gateway/pay/');
        $this->assertSame(2, Order::query()->count());
    }

    public function test_an_order_whose_payment_page_has_had_its_time_is_shown_on_its_own_page(): void
    {
        $this->addOriginal($this->sellable());
        $this->checkOut();
        $order = Order::query()->sole();

        $this->travel((int) config('shop.checkout.page_minutes') + 1)->minutes();

        $this->checkOut()->assertRedirect('/order/'.$order->public_token);
    }

    // TooManyUnpaid, CannotTakePayment ---------------------------------------------

    public function test_a_visitor_with_too_many_unpaid_orders_is_told_and_nothing_more_is_held(): void
    {
        config(['shop.holds.max_unpaid' => 2]);

        foreach (['One', 'Two', 'Three'] as $index => $title) {
            $piece = $this->sellable(title: $title);
            $this->addOriginal($piece);

            // Each is a new cart: the one before is taken out again.
            foreach (array_slice($this->cartPage()['lines'], 0, -1) as $old) {
                $this->delete($old['removeHref']);
            }

            $response = $this->checkOut();

            if ($index < 2) {
                $response->assertRedirectContains('/fake-gateway/pay/');
            } else {
                $response->assertRedirect('/cart');
                $this->assertSame([CartWords::TOO_MANY_UNPAID], $this->notices());
                $this->assertSame(Availability::Available, $piece->refresh()->availability);
            }
        }

        $this->assertSame(2, Order::query()->count());
    }

    public function test_a_site_that_cannot_take_payment_says_so(): void
    {
        $piece = $this->sellable();
        $this->addOriginal($piece);
        $form = json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);
        config(['shop.gateway' => 'stripe', 'shop.stripe.secret' => null]);

        $this->checkOut($form)->assertRedirect('/cart');

        $this->assertSame([CartWords::CANNOT_TAKE_PAYMENT], $this->notices());
        $this->assertSame(0, Order::query()->count());
    }

    // What is refused before anything is asked for ----------------------------------

    public function test_a_press_that_is_not_this_carts_form_orders_nothing(): void
    {
        $piece = $this->sellable();

        // Nothing in the cart.
        $this->post('/checkout', ['submission' => app(Cart::class)->submissionKey(), 'shown' => ['lines' => [], 'shipping' => 1500]])->assertRedirect('/cart');
        $this->assertSame([CartWords::EMPTY_CART], $this->notices());

        $this->addOriginal($piece);
        $form = json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);

        $wrong = [
            'no submission name' => ['shown' => $form['shown']],
            'another name' => [...$form, 'submission' => (string) Str::uuid()],
            'not a name at all' => [...$form, 'submission' => ['x']],
            'no shown lines' => ['submission' => $form['submission'], 'shown' => ['shipping' => 1500]],
            'a line it did not show' => ['submission' => $form['submission'], 'shown' => ['lines' => ['zzzzzzzzzzzz' => 12000], 'shipping' => 1500]],
            'a price that is no number' => ['submission' => $form['submission'], 'shown' => ['lines' => [array_key_first($form['shown']['lines']) => 'free'], 'shipping' => 1500]],
            'a negative price' => ['submission' => $form['submission'], 'shown' => ['lines' => [array_key_first($form['shown']['lines']) => -5], 'shipping' => 1500]],
            'no shipping' => ['submission' => $form['submission'], 'shown' => ['lines' => $form['shown']['lines']]],
        ];

        foreach ($wrong as $what => $sent) {
            $this->post('/checkout', $sent)->assertRedirect('/cart');
            $this->assertSame([CartWords::CART_CHANGED], $this->notices(), $what);
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(Availability::Available, $piece->refresh()->availability);

        // Nothing is shown at /checkout itself.
        $this->get('/checkout')->assertRedirect('/cart');
    }

    public function test_a_cart_changed_after_checkout_started_is_a_new_form_and_her_old_order_keeps_what_it_holds(): void
    {
        $piece = $this->sellable(title: 'First Stone');
        $this->addOriginal($piece);
        $this->checkOut();
        $first = Order::query()->sole();

        // Back at the cart, she adds something.
        $this->addOriginal($this->sellable(title: 'Second Stone'));

        $page = $this->cartPage();
        $this->assertSame(['href' => '/order/'.$first->public_token, 'same' => false, 'cancelHref' => '/order/'.$first->public_token.'/cancel'], $page['waiting']);
        $this->assertNotSame($first->submission_key, $page['checkout']['form']['submission']);
        $this->assertSame(CartWords::inYourUnpaidOrder('“First Stone”'), $page['lines'][0]['problem']);
        $this->assertTrue($page['checkout']['blocked']);

        $this->checkOut()->assertRedirect('/cart');
        $this->assertSame(['Something in your cart cannot be ordered as it stands. It is marked below.'], $this->notices());

        // Without the held piece, the rest can be ordered as a second order.
        $this->delete($page['lines'][0]['removeHref']);
        $this->checkOut()->assertRedirectContains('/fake-gateway/pay/');
        $this->assertSame(2, Order::query()->count());

        // The first order, paid after all, does not empty a cart that is no longer it.
        $this->post('/fake-gateway/pay/'.$this->referenceOf($first), ['action' => 'pay', ...$this->buyer()]);
        $this->assertSame(PaymentState::Paid, $first->refresh()->payment_state);
        $this->assertCount(1, $this->cartPage()['lines']);
    }

    // How often ---------------------------------------------------------------------

    public function test_starting_checkouts_is_limited_for_a_visitor_and_for_a_network_address(): void
    {
        config(['shop.starts.per_visitor_per_hour' => 2, 'shop.starts.per_address_per_hour' => 3, 'shop.holds.max_unpaid' => 0, 'shop.holds.cooldown_minutes' => 0]);

        $start = function (string $title): TestResponse {
            foreach ($this->cartPage()['lines'] as $old) {
                $this->delete($old['removeHref']);
            }

            $this->addOriginal($this->sellable(title: $title));

            return $this->checkOut();
        };

        $start('One')->assertRedirectContains('/fake-gateway/pay/');
        // Going back to an order that exists is never counted.
        $this->checkOut()->assertRedirectContains('/fake-gateway/pay/');
        $this->checkOut()->assertRedirectContains('/fake-gateway/pay/');
        $start('Two')->assertRedirectContains('/fake-gateway/pay/');

        $start('Three')->assertRedirect('/cart');
        $this->assertSame([CartWords::TOO_MANY_TRIES], $this->notices());
        $this->assertSame(2, Order::query()->count());

        // Another visitor (another session) at the same address: one more, then the address's limit.
        $this->flushSession();
        $start('Four')->assertRedirectContains('/fake-gateway/pay/');
        $this->flushSession();
        $start('Five')->assertRedirect('/cart');
        $this->assertSame([CartWords::TOO_MANY_TRIES], $this->notices());
        $this->assertSame(3, Order::query()->count());

        // From another address, a new visitor may.
        $this->flushSession();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $start('Six')->assertRedirectContains('/fake-gateway/pay/');

        // And after the hour, the first address again.
        $this->travel(61)->minutes();
        $this->flushSession();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $start('Seven')->assertRedirectContains('/fake-gateway/pay/');
    }

    public function test_the_visitors_name_is_random_stays_for_the_session_and_is_never_sent(): void
    {
        $this->addOriginal($this->sellable());
        $visitor = app(Cart::class)->visitor();

        $this->assertSame(40, strlen($visitor));
        $this->assertSame($visitor, app(Cart::class)->visitor());

        $response = $this->get('/cart');
        $this->assertStringNotContainsString($visitor, (string) $response->getContent());
        $this->assertStringNotContainsString((string) StartCheckout::sourceHash($visitor), (string) $response->getContent());

        $this->flushSession();
        $this->assertNotSame($visitor, app(Cart::class)->visitor());
    }

    public function test_the_shop_turned_off_stops_new_checkouts_and_honours_one_that_has_started(): void
    {
        $this->addOriginal($this->sellable());
        $form = json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);
        $this->checkOut($form);
        $payAt = $this->checkoutOf(Order::query()->sole())->page_url;

        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);

        // The order that exists is honoured: back to its payment page.
        $this->checkOut($form)->assertRedirect($payAt);

        // A new cart cannot be: there is no shop.
        $this->flushSession();
        $this->post('/checkout', $form)->assertNotFound();
        $this->get('/cart')->assertNotFound();
    }

    /**
     * @return array<string, string>
     */
    private function buyer(): array
    {
        return ['name' => 'Ada Example', 'email' => 'ada.example@example.com', 'line1' => '1 Example Street', 'line2' => '', 'city' => 'Exampleville', 'state' => 'IL', 'postal_code' => '00000'];
    }
}
