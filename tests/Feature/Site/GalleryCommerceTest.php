<?php

namespace Tests\Feature\Site;

use App\Enums\SettingKey;
use App\Models\Artwork;
use App\Models\PrintOption;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * What the lists say about buying a piece (the original's flag and the
 * print flag), the gallery's purchasing filter, and the cart's link in the
 * navigation. The rules themselves are the shop's (Artwork::isOriginalOnOffer(),
 * PrintOption::isOnOffer(), PrintStock); these tests hold the public pages
 * to them.
 */
class GalleryCommerceTest extends TestCase
{
    use MakesPublicPieces;
    use RefreshDatabase;
    use RunsTheShop;
    use UsesTheCart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        $this->openTheShop();
    }

    /**
     * @return array<string, mixed>
     */
    private function props(string $address): array
    {
        return $this->get($address)->assertOk()->viewData('page')['props'];
    }

    /**
     * The card of a piece as the gallery sends it.
     *
     * @return array<string, mixed>
     */
    private function card(Artwork $piece, string $address = '/gallery'): array
    {
        $card = collect($this->props($address)['pieces'])->firstWhere('slug', $piece->slug);
        $this->assertNotNull($card, "{$piece->title} is not in {$address}");

        return $card;
    }

    /**
     * @return list<string>
     */
    private function titles(string $address): array
    {
        $titles = array_column($this->props($address)['pieces'], 'title');
        sort($titles);

        return $titles;
    }

    // The original's flag ---------------------------------------------------

    public function test_the_originals_flag_follows_how_the_piece_is_sold(): void
    {
        $states = [
            'available' => [['availability' => 'available'], ['state' => 'available', 'price' => '$85']],
            'on hold' => [['availability' => 'on_hold'], ['state' => 'on-hold', 'price' => '$85']],
            'sold' => [['availability' => 'sold'], ['state' => 'sold']],
            'not for sale' => [['availability' => 'not_for_sale'], null],
            'shown only, though marked available' => [['availability' => 'available', 'sales_method' => 'display_only'], null],
            'shown only, though marked sold' => [['availability' => 'sold', 'sales_method' => 'display_only'], null],
            'available with no price' => [['availability' => 'available', 'price_cents' => null], null],
        ];

        foreach ($states as $what => [$attributes, $flag]) {
            $piece = $this->sellable(8500, 'Stone '.$what, $attributes);

            $this->assertSame($flag, $this->card($piece)['original'] ?? null, "gallery: {$what}");
            $this->assertSame($flag, $this->props('/artwork/'.$piece->slug)['piece']['original'] ?? null, "artwork page: {$what}");
            $this->assertArrayNotHasKey('print', $this->card($piece), "no print flag without prints: {$what}");
        }

        // The old badge and separate price are gone from the card.
        $card = $this->card(Artwork::query()->where('title', 'Stone available')->firstOrFail());
        $this->assertArrayNotHasKey('status', $card);
        $this->assertArrayNotHasKey('price', $card);
    }

    public function test_with_the_shop_off_the_flag_says_the_state_only_and_there_is_no_print_flag(): void
    {
        $piece = $this->sellable(8500);
        $this->printOf($piece, 1500);
        $sold = $this->sellable(8500, 'Sold stone', ['availability' => 'sold']);
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);

        $this->assertSame(['state' => 'available'], $this->card($piece)['original']);
        $this->assertSame(['state' => 'sold'], $this->card($sold)['original']);
        $this->assertArrayNotHasKey('print', $this->card($piece));
        $this->assertArrayNotHasKey('printFlag', $this->props('/artwork/'.$piece->slug)['piece']);
        $this->assertStringNotContainsString('$', (string) json_encode($this->props('/gallery')['pieces']));
    }

    // The print flag --------------------------------------------------------

    public function test_the_print_flag_is_the_lowest_price_on_offer_and_says_from_when_prices_differ(): void
    {
        $one = $this->sellable(8500, 'One size');
        $this->printOf($one, 1500);

        $same = $this->sellable(8500, 'Two sizes one price');
        $this->printOf($same, 2000, label: 'A5');
        $this->printOf($same, 2000, label: 'A4');

        $several = $this->sellable(8500, 'Several prices', ['availability' => 'sold']);
        $this->printOf($several, 4500, label: 'A3');
        $this->printOf($several, 1550, label: 'A5');
        $this->printOf($several, 3000, label: 'A4');

        $this->assertSame(['price' => '$15'], $this->card($one)['print']);
        $this->assertSame(['price' => '$20'], $this->card($same)['print']);
        $this->assertSame(['price' => '$15.50', 'from' => true], $this->card($several)['print']);
        $this->assertSame(['state' => 'sold'], $this->card($several)['original'], 'the two flags are independent');
        $this->assertSame(['price' => '$15.50', 'from' => true], $this->props('/artwork/'.$several->slug)['piece']['printFlag']);

        // The home page's and the related pieces' cards are the same cards.
        $this->assertSame(['price' => '$15.50', 'from' => true], collect($this->props('/')['featured']['pieces'])->firstWhere('slug', $several->slug)['print']);
        $this->assertSame(['price' => '$15.50', 'from' => true], collect($this->props('/artwork/'.$one->slug)['related']['pieces'])->firstWhere('slug', $several->slug)['print']);
    }

    public function test_only_sizes_that_can_be_bought_count_towards_the_print_flag(): void
    {
        $piece = $this->sellable(8500, 'Mixed sizes');
        $this->printOf($piece, 500, label: 'Hidden')->forceFill(['is_active' => false])->save();
        $this->printOf($piece, 700, stock: 0, label: 'Gone');
        $this->printOf($piece, 900, label: 'Free')->forceFill(['price_cents' => 0])->save();
        $this->printOf($piece, 2500, stock: 3, label: 'A4');

        // Only A4 can be bought: its price, and no "from".
        $this->assertSame(['price' => '$25'], $this->card($piece)['print']);

        $none = $this->sellable(8500, 'Nothing to buy');
        $this->printOf($none, 500, label: 'Hidden')->forceFill(['is_active' => false])->save();
        $this->printOf($none, 700, stock: 0, label: 'Gone');

        $this->assertArrayNotHasKey('print', $this->card($none));
        $this->assertArrayNotHasKey('printFlag', $this->props('/artwork/'.$none->slug)['piece']);
    }

    public function test_a_print_whose_last_copy_a_buyer_holds_is_not_flagged_or_filtered_in(): void
    {
        $piece = $this->sellable(8500, 'Last copy', ['availability' => 'not_for_sale']);
        $this->printOf($piece, 2500, stock: 1);

        $this->assertSame(['price' => '$25'], $this->card($piece)['print']);
        $this->assertSame(['Last copy'], $this->titles('/gallery?purchase=prints'));

        // A buyer takes it to the payment page: the one copy is held.
        $this->addPrint($piece, 'A4');
        $this->checkOut();

        $this->assertArrayNotHasKey('print', $this->card($piece));
        $this->get('/gallery?purchase=prints')->assertOk()->assertInertia(fn ($page) => $page
            ->has('pieces', 0)
            ->where('pagination.total', 0)
        );
    }

    // The purchasing filter -------------------------------------------------

    /**
     * Five pieces: two whose original is for sale (one of them held by a
     * buyer), two with prints on offer (one sold, one shown only), and one
     * that cannot be bought in any way.
     */
    private function plantPieces(): void
    {
        $this->sellable(8500, 'For sale stone')->subjects()->sync([$this->subject('wildlife')->id]);
        $this->sellable(8500, 'Held stone', ['availability' => 'on_hold']);

        $sold = $this->sellable(8500, 'Sold stone with prints', ['availability' => 'sold']);
        $sold->subjects()->sync([$this->subject('wildlife')->id]);
        $this->printOf($sold, 1500);

        $shown = $this->publicPiece(['title' => 'Shown painting with prints', 'sales_method' => 'display_only'], 'paintings-and-drawings', ['landscapes']);
        $this->printOf($shown, 2000);

        $this->sellable(8500, 'Keepsake', ['availability' => 'not_for_sale']);
    }

    public function test_the_purchasing_filter_narrows_the_gallery_by_the_shops_own_rules(): void
    {
        $this->plantPieces();

        $this->assertCount(5, $this->titles('/gallery'));
        $this->assertSame(['For sale stone', 'Held stone'], $this->titles('/gallery?purchase=for-sale'));
        $this->assertSame(['Shown painting with prints', 'Sold stone with prints'], $this->titles('/gallery?purchase=prints'));

        // A piece can be both.
        $both = $this->sellable(8500, 'Both');
        $this->printOf($both, 1500);

        $this->assertContains('Both', $this->titles('/gallery?purchase=for-sale'));
        $this->assertContains('Both', $this->titles('/gallery?purchase=prints'));
    }

    public function test_the_purchasing_filter_combines_with_collection_and_subject_and_the_counts_are_faceted(): void
    {
        $this->plantPieces();

        $this->get('/gallery?collection=stones&subject=wildlife&purchase=prints')->assertOk()->assertInertia(fn ($page) => $page
            ->has('pieces', 1)
            ->where('pieces.0.title', 'Sold stone with prints')
            ->where('filters.collection', 'stones')
            ->where('filters.subject', 'wildlife')
            ->where('filters.purchase', 'prints')
            ->where('filters.chosen', ['Stones', 'Wildlife', 'Has prints'])
            ->where('filters.clearHref', '/gallery')
            // Each filter's choices are counted within the other two, and keep them.
            ->where('filters.collections', [
                ['value' => 'all', 'label' => 'All', 'count' => 1, 'href' => '/gallery?subject=wildlife&purchase=prints'],
                ['value' => 'stones', 'label' => 'Stones', 'count' => 1, 'href' => '/gallery?collection=stones&subject=wildlife&purchase=prints'],
            ])
            ->where('filters.subjects', [
                ['value' => 'all', 'label' => 'All', 'count' => 1, 'href' => '/gallery?collection=stones&purchase=prints'],
                ['value' => 'wildlife', 'label' => 'Wildlife', 'count' => 1, 'href' => '/gallery?collection=stones&subject=wildlife&purchase=prints'],
            ])
            ->where('filters.purchases', [
                ['value' => 'all', 'label' => 'All', 'count' => 2, 'href' => '/gallery?collection=stones&subject=wildlife'],
                ['value' => 'for-sale', 'label' => 'For sale', 'count' => 1, 'href' => '/gallery?collection=stones&subject=wildlife&purchase=for-sale'],
                ['value' => 'prints', 'label' => 'Has prints', 'count' => 1, 'href' => '/gallery?collection=stones&subject=wildlife&purchase=prints'],
            ])
            ->where('meta.title', 'Stones · Wildlife · Has prints · Gallery · Cornelia Hull')
            ->where('meta.canonical', 'https://shop.example.test/gallery?collection=stones&subject=wildlife&purchase=prints')
        );

        $this->get('/gallery')->assertOk()->assertInertia(fn ($page) => $page
            ->where('filters.purchase', null)
            ->where('filters.clearHref', null)
            ->where('filters.purchases', [
                ['value' => 'all', 'label' => 'All', 'count' => 5, 'href' => '/gallery'],
                ['value' => 'for-sale', 'label' => 'For sale', 'count' => 2, 'href' => '/gallery?purchase=for-sale'],
                ['value' => 'prints', 'label' => 'Has prints', 'count' => 2, 'href' => '/gallery?purchase=prints'],
            ])
        );

        // A choice nothing matches within the other filters is left out, unless it is the one chosen.
        $this->get('/gallery?collection=paintings-and-drawings')->assertOk()->assertInertia(fn ($page) => $page
            ->where('filters.purchases', [
                ['value' => 'all', 'label' => 'All', 'count' => 1, 'href' => '/gallery?collection=paintings-and-drawings'],
                ['value' => 'prints', 'label' => 'Has prints', 'count' => 1, 'href' => '/gallery?collection=paintings-and-drawings&purchase=prints'],
            ])
        );
        $this->get('/gallery?collection=paintings-and-drawings&purchase=for-sale')->assertOk()->assertInertia(fn ($page) => $page
            ->has('pieces', 0)
            ->where('filters.chosen', ['Paintings and drawings', 'For sale'])
            ->where('filters.clearHref', '/gallery')
            ->where('filters.purchases.1', ['value' => 'for-sale', 'label' => 'For sale', 'count' => 0, 'href' => '/gallery?collection=paintings-and-drawings&purchase=for-sale'])
        );
    }

    public function test_the_purchasing_filter_is_kept_from_page_to_page(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            fake()->unique(true);
            $this->sellable(8500, sprintf('Stone %02d', $i));
        }

        $this->get('/gallery?purchase=for-sale')->assertOk()->assertInertia(fn ($page) => $page
            ->where('pagination.total', 30)
            ->where('pagination.nextHref', '/gallery?purchase=for-sale&page=2')
        );
        $this->get('/gallery?purchase=for-sale&page=2')->assertOk()->assertInertia(fn ($page) => $page
            ->where('pagination.previousHref', '/gallery?purchase=for-sale')
            ->where('meta.canonical', 'https://shop.example.test/gallery?purchase=for-sale&page=2')
        );
    }

    public function test_an_unknown_purchasing_filter_is_not_found(): void
    {
        $this->plantPieces();

        foreach (['/gallery?purchase=nope', '/gallery?purchase=all', '/gallery?purchase=auction', '/gallery?purchase[]=prints', '/gallery?purchase=For-Sale'] as $address) {
            $this->get($address)->assertNotFound()->assertInertia(fn ($page) => $page->component('site/not-found'));
        }
    }

    public function test_with_the_shop_off_there_is_no_purchasing_filter_and_its_addresses_are_not_found(): void
    {
        $this->plantPieces();
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);

        $this->get('/gallery')->assertOk()->assertInertia(fn ($page) => $page
            ->has('pieces', 5)
            ->where('filters.purchases', [])
            ->where('filters.purchase', null)
        );

        $missing = $this->get('/no-such-page')->assertNotFound();

        foreach (['/gallery?purchase=for-sale', '/gallery?purchase=prints'] as $address) {
            $response = $this->get($address)->assertNotFound();
            $this->assertSame($missing->viewData('page')['component'], $response->viewData('page')['component'], $address);
        }
    }

    public function test_the_purchasing_filter_is_not_offered_when_nothing_can_be_bought(): void
    {
        $this->sellable(8500, 'Keepsake', ['availability' => 'not_for_sale']);
        $this->sellable(8500, 'Shown', ['sales_method' => 'display_only']);

        $this->get('/gallery')->assertOk()->assertInertia(fn ($page) => $page
            ->has('pieces', 2)
            ->where('filters.purchases', [])
        );
    }

    // The cart's link -------------------------------------------------------

    public function test_the_cart_link_is_in_the_navigation_only_while_something_is_in_the_cart(): void
    {
        $piece = $this->sellable(8500);
        $print = $this->printOf($piece, 1500);
        $cartLinks = fn (string $address): array => array_values(array_filter(
            $this->props($address)['site']['nav'],
            fn (array $link): bool => $link['href'] === '/cart',
        ));

        // Nothing in the cart: no link, on any page, but the page is there.
        foreach (['/', '/gallery', '/artwork/'.$piece->slug, '/cart'] as $address) {
            $this->assertSame([], $cartLinks($address), $address);
        }

        // It appears with the first thing added, in the answer to that very request.
        $this->followingRedirects()->post('/cart/items', ['piece' => $piece->slug])->assertOk()->assertInertia(fn ($page) => $page
            ->component('site/artwork')
            ->where('site.nav', fn ($nav) => collect($nav)->contains(fn (array $link): bool => $link == ['label' => 'Cart (1)', 'href' => '/cart', 'count' => 1]))
        );
        $this->addPrint($piece, $print, 2);
        // The number is given by itself too: a narrow header shows the
        // cart as a bag with it. No other link has one.
        $this->assertSame([['label' => 'Cart (3)', 'href' => '/cart', 'count' => 3]], $cartLinks('/gallery'));
        $this->assertSame([], array_filter($this->props('/gallery')['site']['nav'], fn (array $link): bool => $link['href'] !== '/cart' && array_key_exists('count', $link)));
        $this->assertNotContains('/cart', array_column($this->props('/')['site']['footer'], 'href'));

        // And goes with the last line, in the answer to that very request.
        $lines = $this->cartPage()['lines'];
        $this->assertCount(2, $lines);
        $this->delete($lines[0]['removeHref']);
        $this->assertCount(1, $cartLinks('/cart'));

        $last = $this->cartPage()['lines'][0]['removeHref'];
        $this->followingRedirects()->delete($last)->assertOk()->assertInertia(fn ($page) => $page
            ->component('site/cart')
            ->where('lines', [])
            ->where('site.nav', fn ($nav) => ! collect($nav)->contains(fn (array $link): bool => $link['href'] === '/cart'))
        );
    }

    public function test_print_sizes_are_still_listed_for_the_artwork_page(): void
    {
        $piece = $this->sellable(8500, 'Sold with prints', ['availability' => 'sold']);
        PrintOption::factory()->for($piece)->create(['label' => 'A5', 'price_cents' => 1500, 'sort_order' => 1]);
        PrintOption::factory()->for($piece)->create(['label' => 'A4', 'price_cents' => 3000, 'stock' => 0, 'sort_order' => 2]);

        $detail = $this->props('/artwork/'.$piece->slug)['piece'];

        $this->assertSame(['state' => 'sold'], $detail['original']);
        $this->assertSame(['price' => '$15'], $detail['printFlag']);
        $this->assertSame([
            ['label' => 'A5', 'price' => '$15', 'canBuy' => true],
            ['label' => 'A4', 'price' => '$30', 'soldOut' => true],
        ], $detail['prints']);
        $this->assertArrayNotHasKey('canBuy', $detail);
        $this->assertSame(['href' => '/cart/items', 'quantityMax' => 20], $detail['cart']);
    }
}
