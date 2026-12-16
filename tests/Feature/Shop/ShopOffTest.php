<?php

namespace Tests\Feature\Shop;

use App\Enums\SettingKey;
use App\Models\Page;
use App\Models\PrintOption;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * The shop is off until it is turned on, and while it is off the public
 * site is exactly what it was before there was a shop: the same pages
 * with the same props, no price, no cart, and "not found" at every one of
 * the shop's addresses. Turning it on changes only what the shop adds.
 */
class ShopOffTest extends TestCase
{
    use MakesPublicPieces;
    use RefreshDatabase;
    use RunsTheShop;
    use UsesTheCart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        Page::query()->where('slug', 'about')->firstOrFail()->forceFill(['body' => '<p>About.</p>'])->save();
        Page::query()->where('slug', 'about')->firstOrFail()->publish();
        Page::query()->where('slug', 'contact')->firstOrFail()->publish();
    }

    /**
     * @return array<string, mixed>
     */
    private function props(string $address): array
    {
        return $this->get($address)->viewData('page')['props'];
    }

    public function test_the_shop_is_off_by_default(): void
    {
        $this->assertFalse(app(SiteSettings::class)->shopEnabled());
    }

    public function test_with_the_shop_off_every_public_page_is_given_exactly_what_it_was_before_the_shop(): void
    {
        $piece = $this->sellable(12050);
        $this->printOf($piece, 4500, stock: 5);

        // The non-shop keys each public page carries, written out.
        $shared = ['errors', 'name', 'auth', 'theme', 'siteThemes', 'mailToListedOnly'];
        $this->assertSame([...$shared, 'piece', 'openAt', 'breadcrumbs', 'related', 'askHref', 'site', 'meta'], array_keys($this->props('/artwork/'.$piece->slug)));

        $detail = $this->props('/artwork/'.$piece->slug)['piece'];
        $this->assertSame([], array_values(array_diff(array_keys($detail), ['slug', 'title', 'views', 'original', 'summary', 'description', 'collection', 'subjects', 'year', 'medium', 'support', 'dimensions', 'prints'])));
        $this->assertSame([['label' => 'A4']], $detail['prints']);
        // That the original is for sale is said; its price is not, and nothing of prints to buy.
        $this->assertSame(['state' => 'available'], $detail['original']);

        $card = $this->props('/gallery')['pieces'][0];
        $this->assertSame(['state' => 'available'], $card['original']);
        $this->assertSame([], array_values(array_diff(array_keys($card), ['slug', 'href', 'title', 'image', 'medium', 'year', 'original', 'summary'])));

        // The header and footer: no cart.
        $this->assertSame(['Home', 'Gallery', 'About', 'Contact'], array_column($this->props('/')['site']['nav'], 'label'));
        $this->assertSame(['Gallery', 'About', 'Contact'], array_column($this->props('/')['site']['footer'], 'label'));

        // No price anywhere, in any form.
        foreach (['/', '/gallery', '/artwork/'.$piece->slug, '/about', '/contact', '/contact?piece='.$piece->slug] as $address) {
            $sent = json_encode($this->props($address));

            foreach (['120.50', '45.00', '$', 'canBuy', 'cart', 'Cart', 'price', 'quantityMax', 'checkout'] as $word) {
                $this->assertStringNotContainsString($word, $sent, "{$address} sends {$word}");
            }
        }
    }

    public function test_with_the_shop_off_its_addresses_are_the_sites_plain_not_found(): void
    {
        $piece = $this->sellable();
        $missing = $this->get('/no-such-page')->assertNotFound();

        // (The made-to-order list is not among them: it is not the shop's,
        // and with no series on the site it is answered and says so, D-234.
        // A series that is not there is not found, as ever.)
        foreach (['/cart', '/checkout', '/cart/items', '/made-to-order/no-such-series', '/commissions', '/quote', '/order/'.str_repeat('a', 64)] as $address) {
            $response = $this->get($address);

            $response->assertNotFound();
            $this->assertSame($missing->viewData('page')['component'], $response->viewData('page')['component'], $address);
            $this->assertEquals(
                [...$missing->viewData('page')['props'], 'meta' => null],
                [...$response->viewData('page')['props'], 'meta' => null],
                "{$address} answers as any address that does not exist",
            );
            $this->assertSame($missing->viewData('page')['props']['meta'], $response->viewData('page')['props']['meta'], $address);
            $this->assertSame($missing->headers->get('Cache-Control'), $response->headers->get('Cache-Control'), $address);
        }

        $this->post('/cart/items', ['piece' => $piece->slug])->assertNotFound();
        $this->patch('/cart/items/abcdefabcdef', ['quantity' => 2])->assertNotFound();
        $this->delete('/cart/items/abcdefabcdef')->assertNotFound();
        $this->post('/checkout', ['submission' => '0d6f8a5c-1111-4b4b-9c9c-5e1ec7ab1e42'])->assertNotFound();

        $this->assertNull(session('shop.cart'), 'nothing was kept');

        $this->assertSame([], $this->get('/made-to-order')->assertOk()->viewData('page')['props']['series']);
    }

    public function test_turning_the_shop_on_adds_prices_and_add_to_cart_and_nothing_else(): void
    {
        $piece = $this->sellable(12050);
        $this->printOf($piece, 4500, stock: 5);
        $soldOut = $this->printOf($piece, 3000, stock: 0, label: 'A5');
        $before = $this->props('/artwork/'.$piece->slug);

        // (Not openTheShop(): it also moves the site's address, which is in every page's head.)
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, true);
        $after = $this->props('/artwork/'.$piece->slug);

        $this->assertSame(['state' => 'available', 'price' => '$120.50'], $after['piece']['original']);
        $this->assertSame(['price' => '$45'], $after['piece']['printFlag'], 'the size that is sold out is not counted');
        $this->assertTrue($after['piece']['canBuy']);
        $this->assertSame(['href' => '/cart/items', 'quantityMax' => 20], $after['piece']['cart']);
        $this->assertSame([
            ['label' => 'A4', 'price' => '$45', 'canBuy' => true],
            ['label' => 'A5', 'price' => '$30', 'soldOut' => true],
        ], $after['piece']['prints']);
        $this->assertNull($after['added']);
        // The cart's link is there only once something is in the cart.
        $this->assertSame(['Home', 'Gallery', 'About', 'Contact'], array_column($after['site']['nav'], 'label'));
        $card = $this->props('/gallery')['pieces'][0];
        $this->assertSame(['state' => 'available', 'price' => '$120.50'], $card['original']);
        $this->assertSame(['price' => '$45'], $card['print']);

        // Everything else is as it was.
        unset($after['piece']['original']['price'], $after['piece']['printFlag'], $after['piece']['canBuy'], $after['piece']['cart'], $after['added']);
        $after['piece']['prints'] = $before['piece']['prints'];
        $this->assertEquals($before, [...$after, 'piece' => [...$after['piece'], 'prints' => [['label' => 'A4'], ['label' => 'A5', 'soldOut' => true]]]]);
        $this->assertNotNull($soldOut);

        // And off again takes it all back.
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);
        $this->assertEquals($before, $this->props('/artwork/'.$piece->slug));
    }

    public function test_what_the_artwork_page_offers_follows_how_the_piece_is_sold(): void
    {
        $this->openTheShop();

        $states = [
            'available and priced' => [['availability' => 'available'], '$987.65', true, 'available'],
            'on hold' => [['availability' => 'on_hold'], '$987.65', null, 'on-hold'],
            'sold' => [['availability' => 'sold'], null, null, 'sold'],
            'not for sale' => [['availability' => 'not_for_sale'], null, null, null],
            'shown only, though marked available and priced' => [['availability' => 'available', 'sales_method' => 'display_only'], null, null, null],
            'shown only, though marked sold' => [['availability' => 'sold', 'sales_method' => 'display_only'], null, null, null],
            'available with no price recorded' => [['availability' => 'available', 'price_cents' => null], null, null, null],
        ];

        foreach ($states as $what => [$attributes, $price, $canBuy, $status]) {
            $piece = $this->sellable(98765, 'Stone '.$what, $attributes);
            $detail = $this->props('/artwork/'.$piece->slug)['piece'];

            $this->assertSame($price, $detail['original']['price'] ?? null, "price: {$what}");
            $this->assertSame($canBuy, $detail['canBuy'] ?? null, "button: {$what}");
            $this->assertSame($status, $detail['original']['state'] ?? null, "what is said of the original: {$what}");
            $this->assertSame($detail['original'] ?? null, collect($this->props('/gallery')['pieces'])->firstWhere('slug', $piece->slug)['original'] ?? null, "the gallery says the same: {$what}");
            $this->assertSame($canBuy === true, array_key_exists('cart', $detail), "somewhere to add it to, only if it can be: {$what}");

            if ($price === null) {
                $this->assertStringNotContainsString('987.65', json_encode($detail), "no price leaks: {$what}");
                $this->assertStringNotContainsString('$', json_encode($detail), "no price leaks: {$what}");
            }

            foreach (['sales_method', 'salesMethod', 'display_only', 'fixed_price', 'Shown only', 'set price'] as $word) {
                $this->assertStringNotContainsString($word, json_encode($detail), "how it is sold is not said: {$what}");
            }
        }

        // A sold piece's prints can still be bought, and their stock is never said.
        $sold = $this->sellable(12000, 'Sold with prints', ['availability' => 'sold']);
        PrintOption::factory()->for($sold)->create(['label' => 'A4', 'price_cents' => 4500, 'stock' => 7919]);
        $detail = $this->props('/artwork/'.$sold->slug)['piece'];

        $this->assertSame([['label' => 'A4', 'price' => '$45', 'canBuy' => true]], $detail['prints']);
        $this->assertSame(['href' => '/cart/items', 'quantityMax' => 20], $detail['cart']);
        $this->assertStringNotContainsString('7919', json_encode($detail));
    }
}
