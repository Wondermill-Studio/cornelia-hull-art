<?php

namespace Tests\Feature\Shop;

use App\Enums\Availability;
use App\Enums\SalesMethod;
use App\Enums\SettingKey;
use App\Http\Controllers\Shop\CartController;
use App\Models\Order;
use App\Models\Page;
use App\Models\PrintOption;
use App\Shop\Cart\Cart;
use App\Shop\Cart\CartLine;
use App\Shop\Cart\CartWords;
use App\Shop\Checkout\LineRequest;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * The cart (plan section 4): what may be put in it, that it holds
 * references and never prices, that its page reads everything again each
 * time it is shown, and that nothing in it is held.
 */
class CartPageTest extends TestCase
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

    public function test_an_empty_cart_says_so_and_offers_no_checkout(): void
    {
        $page = $this->cartPage();

        $this->assertSame([], $page['lines']);
        $this->assertNull($page['totals']);
        $this->assertNull($page['checkout']);
        $this->assertNotContains('/cart', collect($page['site']['nav'])->pluck('href')->all(), 'an empty cart has no link in the navigation');
    }

    public function test_an_original_goes_in_once_with_the_servers_price_and_holds_nothing(): void
    {
        $piece = $this->sellable(12050);

        $this->addOriginal($piece)->assertRedirect('/artwork/'.$piece->slug)->assertSessionHas('shop.added', '“Heron at Dusk” is in your cart.');
        // Again: still once.
        $this->addOriginal($piece)->assertRedirect('/artwork/'.$piece->slug);

        $page = $this->cartPage();

        $this->assertCount(1, $page['lines']);
        $line = $page['lines'][0];
        $this->assertSame(['original', 'Heron at Dusk', 1, 'Original', '$120.50', '$120.50'], [$line['kind'], $line['title'], $line['quantity'], $line['detail'], $line['unitPrice'], $line['total']]);
        $this->assertSame('/artwork/'.$piece->slug, $line['href']);
        $this->assertArrayHasKey('image', $line);
        $this->assertArrayNotHasKey('updateHref', $line, 'an original has no quantity to change');
        $this->assertArrayNotHasKey('problem', $line);
        $this->assertSame(['subtotal' => '$120.50', 'shipping' => '$15.00', 'total' => '$135.50'], $page['totals']);
        $this->assertFalse($page['checkout']['blocked']);
        $this->assertSame('Cart (1)', collect($page['site']['nav'])->last()['label']);

        // Nothing is held by a cart.
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_session_holds_references_and_quantities_and_never_a_price(): void
    {
        $piece = $this->sellable(12050);
        $print = $this->printOf($piece, 4500);

        $this->addOriginal($piece);
        $this->addPrint($piece, $print, 2);

        $stored = session('shop.cart.lines');

        $this->assertCount(2, $stored);
        $this->assertSame(['ref', 'kind', 'quantity', 'artwork'], array_keys($stored[0]));
        $this->assertSame(['ref', 'kind', 'quantity', 'print'], array_keys($stored[1]));
        $this->assertStringNotContainsString('12050', json_encode(session()->all()));
        $this->assertStringNotContainsString('4500', json_encode(session()->all()));
        $this->assertStringNotContainsString('Heron', json_encode(session('shop.cart')));
    }

    public function test_a_price_sent_by_the_browser_is_ignored(): void
    {
        $piece = $this->sellable(12050);

        $this->post('/cart/items', ['piece' => $piece->slug, 'price' => 1, 'price_cents' => 1, 'unitPrice' => '$0.01'])->assertRedirect();

        $this->assertSame('$120.50', $this->cartPage()['lines'][0]['unitPrice']);
    }

    public function test_prints_are_added_by_their_size_with_a_quantity_that_adds_up(): void
    {
        $piece = $this->sellable();
        $print = $this->printOf($piece, 4500, label: 'A4');

        $this->addPrint($piece, 'A4', 2)->assertSessionHas('shop.added', '2 of the A4 print of “Heron at Dusk” are in your cart.');
        $this->addPrint($piece, 'A4', 1)->assertSessionHas('shop.added', 'The A4 print of “Heron at Dusk” is in your cart.');

        $page = $this->cartPage();
        $line = $page['lines'][0];

        $this->assertCount(1, $page['lines']);
        $this->assertSame(['print', 3, 'Print, A4', '$45.00', '$135.00', Cart::maxQuantity()], [$line['kind'], $line['quantity'], $line['detail'], $line['unitPrice'], $line['total'], $line['quantityMax']]);
        $this->assertSame('Cart (3)', collect($page['site']['nav'])->last()['label']);

        // Changed and removed from the cart page, by the line's own name.
        $this->patch($line['updateHref'], ['quantity' => 5])->assertRedirect('/cart');
        $this->assertSame(5, $this->cartPage()['lines'][0]['quantity']);
        $this->assertSame(5, app(Cart::class)->quantityOfPrint($print->id));

        $this->delete($line['removeHref'])->assertRedirect('/cart');
        $this->assertSame([], $this->cartPage()['lines']);
    }

    public function test_quantities_are_validated_on_the_server(): void
    {
        $piece = $this->sellable();
        $this->printOf($piece, 4500, label: 'A4');
        $most = Cart::maxQuantity();

        foreach ([0, -1, 'two', '1.5', $most + 1] as $bad) {
            $this->addPrint($piece, 'A4', $bad)->assertRedirect('/artwork/'.$piece->slug)->assertSessionHasErrors(['quantity' => 'Choose how many, from 1 to '.$most.'.']);
        }

        $this->assertTrue(app(Cart::class)->isEmpty());

        $this->addPrint($piece, 'A4', $most)->assertSessionHasNoErrors();
        $this->addPrint($piece, 'A4', 1)->assertSessionHasErrors(['quantity' => 'A cart can hold up to '.$most.' of one print. Yours has '.$most.' of this one already.']);

        $line = $this->cartPage()['lines'][0];

        foreach ([0, 'many', $most + 1] as $bad) {
            $this->patch($line['updateHref'], ['quantity' => $bad])->assertRedirect('/cart')->assertSessionHasErrors(['quantity.'.$line['line']]);
        }

        $this->assertSame($most, $this->cartPage()['lines'][0]['quantity']);
    }

    /**
     * The number in the box is always a number the shop could send
     * (design audit AU-28): the field's ceiling is what is left of a print
     * when that is fewer than a line may hold, a number above it is
     * refused with that reason and the cart keeps what it had, and a
     * print with none left offers only "Remove".
     */
    public function test_how_many_of_a_print_is_limited_by_what_is_left_and_the_refusal_says_so(): void
    {
        $piece = $this->sellable(5000, 'Printed Stone');
        $print = $this->printOf($piece, 4500, stock: 3, label: 'A4');
        $this->printOf($piece, 9000, label: 'A3');
        $this->addPrint($piece, 'A4', 1);
        $this->addPrint($piece, 'A3', 1);

        $lines = collect($this->cartPage()['lines'])->keyBy('detail');
        $line = $lines['Print, A4'];
        $this->assertSame(3, $line['quantityMax'], 'what is left, not the limit for a line');
        $this->assertSame(Cart::maxQuantity(), $lines['Print, A3']['quantityMax'], 'a print with no count of stock has the limit for a line');

        // More than are left, and more than a line may hold: both are
        // more than are left, and say so.
        foreach ([4, Cart::maxQuantity() + 1] as $tooMany) {
            $this->patch($line['updateHref'], ['quantity' => $tooMany])->assertRedirect('/cart')
                ->assertSessionHasErrors(['quantity.'.$line['line'] => 'Only 3 of the A4 print of “Printed Stone” are left. Please change how many you would like.']);
        }

        // Without stock to count, only the limit for a line.
        $this->patch($lines['Print, A3']['updateHref'], ['quantity' => Cart::maxQuantity() + 1])
            ->assertSessionHasErrors(['quantity.'.$lines['Print, A3']['line'] => 'Choose how many, from 1 to '.Cart::maxQuantity().'.']);

        $page = $this->cartPage();
        $this->assertSame([1, 1], array_column($page['lines'], 'quantity'), 'a refused number changes nothing');
        $this->assertFalse($page['checkout']['blocked']);

        $this->patch($line['updateHref'], ['quantity' => 3])->assertSessionHasNoErrors();
        $line = collect($this->cartPage()['lines'])->firstWhere('detail', 'Print, A4');
        $this->assertSame(3, $line['quantity']);
        $this->assertArrayNotHasKey('problem', $line);

        // Someone else is paying for two: fewer are left than her cart
        // holds. Said at the field, whose ceiling follows.
        $this->orderAtThePaymentPage(LineRequest::print($print->id, 2));
        $line = collect($this->cartPage()['lines'])->firstWhere('detail', 'Print, A4');
        $this->assertSame(CartWords::fewerLeft('The A4 print of “Printed Stone”', 1), $line['problem']);
        $this->assertTrue($line['problemAtQuantity']);
        $this->assertSame(1, $line['quantityMax']);

        $this->patch($line['updateHref'], ['quantity' => 2])
            ->assertSessionHasErrors(['quantity.'.$line['line'] => 'Only 1 of the A4 print of “Printed Stone” is left. Please change how many you would like.']);
        $this->patch($line['updateHref'], ['quantity' => 1])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('problem', collect($this->cartPage()['lines'])->firstWhere('detail', 'Print, A4'));

        // And the last one: nothing to choose, only to remove.
        $this->orderAtThePaymentPage(LineRequest::print($print->id, 1));
        $line = collect($this->cartPage()['lines'])->firstWhere('detail', 'Print, A4');
        $this->assertSame(CartWords::soldOut('The A4 print of “Printed Stone”'), $line['problem']);
        $this->assertArrayNotHasKey('problemAtQuantity', $line);
        $this->assertArrayNotHasKey('quantityMax', $line);
        $this->assertArrayNotHasKey('updateHref', $line);
        $this->assertArrayHasKey('removeHref', $line);
    }

    /**
     * Conditional on the tax decision (design audit AU-53, D-168): with
     * the default strategy the cart's total is the amount charged and says
     * nothing of tax; only if the payment provider is to work tax out is
     * the cart told that its total is before tax.
     */
    public function test_the_cart_says_its_total_is_before_tax_only_when_the_payment_page_adds_tax(): void
    {
        $this->addOriginal($this->sellable());

        $this->assertArrayNotHasKey('taxAtPayment', $this->cartPage()['totals']);

        config(['shop.tax.strategy' => 'gateway']);
        $this->assertTrue($this->cartPage()['totals']['taxAtPayment']);
    }

    public function test_only_what_the_site_offers_now_can_be_put_in_a_cart(): void
    {
        $sold = $this->sellable(title: 'Sold Stone', attributes: ['availability' => 'sold']);
        $shown = $this->sellable(title: 'Shown Stone', attributes: ['sales_method' => SalesMethod::DisplayOnly]);
        $notForSale = $this->sellable(title: 'Kept Stone', attributes: ['availability' => 'not_for_sale']);
        $draft = $this->sellable(title: 'Draft Stone');
        $draft->unpublish();
        $withPrints = $this->sellable(title: 'Printed Stone');
        $this->printOf($withPrints, 4500, stock: 0, label: 'Gone');
        $this->printOf($withPrints, 4500, stock: 2, label: 'Two left');
        PrintOption::factory()->for($withPrints)->create(['label' => 'Withdrawn', 'price_cents' => 4500, 'is_active' => false]);

        foreach ([$sold, $shown, $notForSale] as $piece) {
            $this->addOriginal($piece)->assertRedirect('/artwork/'.$piece->slug)->assertSessionHasErrors(['cart' => 'This piece cannot be added to a cart at the moment.']);
        }

        // A piece that is not on the site, and one that never was: not found.
        $this->addOriginal($draft)->assertNotFound();
        $this->post('/cart/items', ['piece' => 'no-such-piece'])->assertNotFound();
        $this->post('/cart/items', ['piece' => ['x']])->assertNotFound();
        $this->post('/cart/items', [])->assertNotFound();

        $this->addPrint($withPrints, 'Gone')->assertSessionHasErrors(['cart' => 'That print has sold out.']);
        $this->addPrint($withPrints, 'Withdrawn')->assertSessionHasErrors(['cart' => 'That print cannot be added to a cart at the moment.']);
        $this->addPrint($withPrints, 'No such size')->assertSessionHasErrors(['cart']);
        $this->addPrint($withPrints, 'Two left', 3)->assertSessionHasErrors(['quantity' => 'Only 2 of that print are left.']);
        $this->addPrint($withPrints, 'Two left', 2)->assertSessionHasNoErrors();
        $this->addPrint($withPrints, 'Two left', 1)->assertSessionHasErrors(['quantity' => 'Only 2 of that print are left, counting what is in your cart already.']);

        // A print of a piece whose original is sold can still be bought.
        $this->printOf($sold, 3000, label: 'A5');
        $this->addPrint($sold, 'A5')->assertSessionHasNoErrors();

        $this->assertSame(3, app(Cart::class)->count());
    }

    public function test_the_cart_is_read_again_every_time_it_is_shown(): void
    {
        $piece = $this->sellable(12000);
        $gone = $this->sellable(9000, 'Withdrawn Stone');
        $bought = $this->sellable(7000, 'Bought Stone');
        $held = $this->sellable(6000, 'Held Stone');
        $printed = $this->sellable(5000, 'Printed Stone');
        $print = $this->printOf($printed, 4500, stock: 3, label: 'A4');

        foreach ([$piece, $gone, $bought, $held] as $original) {
            $this->addOriginal($original);
        }

        $this->addPrint($printed, 'A4', 3);

        // Since then: a price changed, a piece left the site, one was sold,
        // someone else is paying for one, and a print has fewer left.
        $piece->update(['price_cents' => 15000]);
        $gone->unpublish();
        $bought->update(['availability' => Availability::Sold]);
        $this->orderAtThePaymentPage(LineRequest::original($held->id), LineRequest::print($print->id, 2));

        $page = $this->cartPage();
        $lines = collect($page['lines'])->keyBy('title');

        $this->assertSame('$150.00', $lines['Heron at Dusk']['unitPrice'], 'the price is the one in the database now');
        $this->assertArrayNotHasKey('problem', $lines['Heron at Dusk']);

        // Nothing of a piece that is no longer on the site, not even its name.
        $withdrawn = $lines[CartWords::NOT_NAMED];
        $this->assertSame(CartWords::unavailable(null), $withdrawn['problem']);
        $this->assertArrayNotHasKey('href', $withdrawn);
        $this->assertArrayNotHasKey('image', $withdrawn);
        $this->assertArrayNotHasKey('unitPrice', $withdrawn);
        $this->assertStringNotContainsString('Withdrawn Stone', json_encode($page));

        $this->assertSame(CartWords::sold('“Bought Stone”'), $lines['Bought Stone']['problem']);
        $this->assertSame(CartWords::beingBought('“Held Stone”'), $lines['Held Stone']['problem']);
        $this->assertSame(CartWords::fewerLeft('The A4 print of “Printed Stone”', 1), $lines['Printed Stone']['problem']);
        $this->assertSame('Only 1 of the A4 print of “Printed Stone” is left. Please change how many you would like.', $lines['Printed Stone']['problem']);

        $this->assertTrue($page['checkout']['blocked']);
        // The total counts only what can be ordered at a known price.
        $this->assertSame('$285.00', $page['totals']['subtotal']);

        // A piece that became "shown only" shows no price.
        $piece->update(['sales_method' => SalesMethod::DisplayOnly]);
        $shownOnly = collect($this->cartPage()['lines'])->firstWhere('title', 'Heron at Dusk');
        $this->assertSame(CartWords::unavailable('“Heron at Dusk”'), $shownOnly['problem']);
        $this->assertArrayNotHasKey('unitPrice', $shownOnly);
    }

    public function test_the_cart_has_room_for_only_so_much(): void
    {
        config(['shop.cart.max_lines' => 2]);

        $a = $this->sellable(title: 'One');
        $b = $this->sellable(title: 'Two');
        $c = $this->sellable(title: 'Three');

        $this->addOriginal($a);
        $this->addOriginal($b);
        $this->addOriginal($c)->assertSessionHasErrors(['cart' => CartWords::CART_FULL]);

        $this->assertCount(2, $this->cartPage()['lines']);
    }

    public function test_a_line_made_to_order_keeps_its_references_and_its_note_and_cannot_be_ordered_without_its_series(): void
    {
        $cart = app(Cart::class);

        $this->assertTrue($cart->add(CartLine::madeToOrder(seriesId: 7, seriesStyleId: 3, optionIds: [9, 4, 9], note: "  For my mother.\r\nBlue, please.\x07  ")));
        $this->assertTrue($cart->add(CartLine::madeToOrder(seriesId: 7, note: str_repeat('é', CartLine::NOTE_MAX + 50))), 'two things to make are two lines');

        [$first, $second] = $cart->lines();

        $this->assertSame([7, 3, [4, 9], "For my mother.\nBlue, please."], [$first->seriesId, $first->seriesStyleId, $first->optionIds, $first->note]);
        $this->assertSame(CartLine::NOTE_MAX, mb_strlen((string) $second->note));
        $this->assertSame(['ref', 'kind', 'quantity', 'series', 'style', 'options', 'note'], array_keys(session('shop.cart.lines')[0]));

        $this->assertTrue($cart->setNote($first->ref, '<b>Green</b> instead'));

        $page = $this->cartPage();

        $this->assertSame('<b>Green</b> instead', $page['lines'][0]['note'], 'kept as plain text; the page escapes it');
        $this->assertSame(CartWords::unavailable(null), $page['lines'][0]['problem'], 'no such series is on the site');
        $this->assertTrue($page['checkout']['blocked']);
        $this->get('/cart')->assertDontSee('<b>Green</b>', false);
    }

    public function test_a_session_that_is_not_a_cart_loses_only_what_is_wrong(): void
    {
        $piece = $this->sellable();
        $this->addOriginal($piece);
        $good = session('shop.cart.lines')[0];

        session(['shop.cart.lines' => [
            $good,
            'nonsense',
            ['ref' => 'abcdefabcdef', 'kind' => 'original', 'quantity' => 1, 'artwork' => 'DROP TABLE'],
            ['ref' => 'abcdefabcde2', 'kind' => 'original', 'quantity' => 4, 'artwork' => $piece->id],
            ['ref' => 'short', 'kind' => 'print', 'quantity' => 1, 'print' => 1],
            ['ref' => 'abcdefabcde3', 'kind' => 'print', 'quantity' => 100000, 'print' => 1],
            ['ref' => 'abcdefabcde4', 'kind' => 'gift', 'quantity' => 1],
        ]]);

        $this->assertCount(1, $this->cartPage()['lines']);
    }

    public function test_the_policy_pages_are_linked_only_while_they_are_set_and_on_the_site(): void
    {
        $this->addOriginal($this->sellable());
        $this->assertSame([], $this->cartPage()['policies']);

        $shipping = Page::factory()->published()->create(['title' => 'Sending your order']);
        $returns = Page::factory()->create(['title' => 'Returns (a draft)']);
        $privacy = Page::factory()->published()->create(['title' => 'Your privacy']);

        app(SiteSettings::class)->setMany([
            SettingKey::ShippingPolicyPage->value => $shipping->id,
            SettingKey::ReturnsPolicyPage->value => $returns->id,
            SettingKey::PrivacyPolicyPage->value => $privacy->id,
        ]);

        $this->assertSame([
            ['label' => 'Sending your order', 'href' => '/'.$shipping->slug],
            ['label' => 'Your privacy', 'href' => '/'.$privacy->slug],
        ], $this->cartPage()['policies']);
        $this->assertStringNotContainsString('a draft', json_encode($this->cartPage()));

        // Taken off the site: no longer linked, and nothing says it existed.
        $shipping->refresh()->unpublish();
        $this->assertSame([['label' => 'Your privacy', 'href' => '/'.$privacy->slug]], $this->cartPage()['policies']);

        // They are pages of hers, so the footer lists them as it lists any.
        $this->assertContains('Your privacy', collect($this->cartPage()['site']['footer'])->pluck('label')->all());
    }

    public function test_the_cart_page_is_not_for_search_engines(): void
    {
        config(['site.allow_indexing' => true]);

        $this->get('/cart')->assertInertia(fn ($page) => $page
            ->where('meta.robots', 'noindex, nofollow')
            ->missing('meta.canonical')
            ->where('auth.user', null)
        );
    }

    public function test_she_is_sent_back_to_the_page_as_she_had_it_open_and_nowhere_else(): void
    {
        $piece = $this->sellable(6000, 'Returning Stone');
        $page = '/artwork/'.$piece->slug;

        // With the query she had, when she came from that very page on this site.
        $this->from(url($page).'?theme=blue-hour')->post('/cart/items', ['piece' => $piece->slug])->assertRedirect($page.'?theme=blue-hour');
        $line = $this->cartPage()['lines'][0];
        $this->from(url('/cart').'?theme=blue-hour')->delete($line['removeHref'])->assertRedirect('/cart?theme=blue-hour');

        // From anywhere else, or with a query that is not plain: the page itself, and only ever the page.
        foreach ([
            'https://elsewhere.example.test'.$page.'?theme=blue-hour',
            url('/gallery').'?theme=blue-hour',
            url($page).'?next=//elsewhere.example.test/<script>',
            url($page).'/../../studio?x=1',
            'not an address',
        ] as $from) {
            $this->from($from)->post('/cart/items', ['piece' => $piece->slug])->assertRedirect($page);
        }

        $this->post('/cart/items', ['piece' => $piece->slug])->assertRedirect($page);
    }

    /**
     * The review of Phase 5: "Add to cart" pressed twice in one moment
     * added a print twice. Each press now carries its own name, and a
     * press that arrives a second time is answered as the first was and
     * adds nothing.
     */
    public function test_one_press_of_add_to_cart_that_arrives_twice_adds_once(): void
    {
        $piece = $this->sellable();
        $print = $this->printOf($piece, 4500, 10, 'A4');
        $press = ['piece' => $piece->slug, 'print' => 'A4', 'quantity' => 2, 'press' => '0b8f6c0e-52a4-4a2b-9a57-0d7f0c3e9a11'];

        $first = $this->post('/cart/items', $press)->assertRedirect();
        $said = session(CartController::ADDED);
        $second = $this->post('/cart/items', $press)->assertRedirect($first->headers->get('Location'));

        $this->assertNotNull($said);
        $this->assertSame($said, session(CartController::ADDED), 'answered as the first was');
        $this->assertSame([2], array_column($this->cartPage()['lines'], 'quantity'), 'and nothing was added again');

        // Another press is another press.
        $this->post('/cart/items', [...$press, 'press' => '7d1f2a3b-0000-4000-8000-000000000001'])->assertRedirect();
        $this->assertSame([4], array_column($this->cartPage()['lines'], 'quantity'));

        // A press without a name behaves as before; a name that is not one is ignored.
        $this->post('/cart/items', [...$press, 'press' => ['x']])->assertRedirect();
        $this->addPrint($piece, $print, 1)->assertRedirect();
        $this->assertSame([7], array_column($this->cartPage()['lines'], 'quantity'));
    }
}
