<?php

namespace Tests\Feature\Shop;

use App\Enums\OrderItemKind;
use App\Enums\PhotoState;
use App\Enums\SeriesOrderMode;
use App\Enums\SettingKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Page;
use App\Models\Reservation;
use App\Models\Series;
use App\Models\SeriesStyle;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Cart\CartWords;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\StartStatus;
use App\Shop\MadeToOrder\CustomerNotes;
use App\Shop\Orders\OrderStatus;
use App\Site\PublicPresenter;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\Support\Shop\MakesOrders;
use Tests\Support\Shop\MakesSeries;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * Made to order, bought directly (Phase 5, work package 6): the public
 * pages of a series, its styles and what they do to its photographs,
 * "Add to cart" with a note, the cart, checkout (nothing is held), the
 * order's own copy of what was chosen, and what the studio and the buyer
 * are shown and sent.
 */
class MadeToOrderTest extends TestCase
{
    use MakesOrders;
    use MakesPublicPieces;
    use MakesSeries;
    use RefreshDatabase;
    use RunsTheShop;
    use UsesTheCart;

    private const REFUSED_WORD = 'grumblethorn';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        $this->openTheShop(shippingCents: 1500);
        config(['shop.notes.refused' => [self::REFUSED_WORD, 'rude phrase']]);
    }

    /**
     * A series with three photographs and three styles: Pig (the second
     * and third photographs), Sheep (the third and the first, in that
     * order) and Highland cow (dearer, no photograph of its own).
     *
     * @return array{0: Series, 1: array<string, SeriesStyle>, 2: list<int>}
     */
    private function animals(): array
    {
        $series = $this->publicSeries(photos: 0, publish: false);
        $all = $this->seriesPhoto($series, 'All together');
        $pig = $this->seriesPhoto($series, 'Pig');
        $both = $this->seriesPhoto($series, 'Pig and sheep');
        $styles = [
            'pig' => $this->styleOf($series, 'Pig', photos: [$pig, $both]),
            'sheep' => $this->styleOf($series, 'Sheep', photos: [$both, $all]),
            'cow' => $this->styleOf($series, 'Highland cow', addsCents: 1500),
        ];
        $series->publish();

        return [$series->refresh(), $styles, [$all->id, $pig->id, $both->id]];
    }

    /**
     * Which photographs the page shows, in order, by her working labels:
     * found on the server, since a label is never sent (D-241).
     *
     * @return list<string|null>
     */
    private function labels(array $props): array
    {
        return $this->labelsOf($props['series']['views']);
    }

    // The public pages ---------------------------------------------------

    public function test_the_list_shows_and_the_navigation_offers_only_series_that_are_on_the_site(): void
    {
        // With none the list is answered and says so (D-234; MadeToOrderSettingTest has the whole of it).
        $this->assertSame([], $this->get('/made-to-order')->assertOk()->viewData('page')['props']['series']);
        $this->assertNotContains('Made to order', array_column($this->get('/')->viewData('page')['props']['site']['nav'], 'label'));

        $draft = $this->publicSeries(['title' => 'Draft Series'], publish: false);
        $this->publicSeries(['title' => 'No Photograph Yet'], photos: 0);
        $this->assertSame([], $this->get('/made-to-order')->assertOk()->viewData('page')['props']['series']);
        $this->assertNotContains('Made to order', array_column($this->get('/')->viewData('page')['props']['site']['nav'], 'label'));

        $second = $this->publicSeries(['title' => 'Second Series', 'sort_order' => 2, 'order_mode' => SeriesOrderMode::ApprovedFirst]);
        $first = $this->publicSeries(['title' => 'First Series', 'sort_order' => 1, 'summary' => 'A sentence about the first.']);

        $response = $this->get('/made-to-order')->assertOk();
        $props = $response->viewData('page')['props'];

        $this->assertSame('site/made-to-order', $response->viewData('page')['component']);
        $this->assertSame(['First Series', 'Second Series'], array_column($props['series'], 'title'));
        $this->assertSame('/made-to-order/'.$first->slug, $props['series'][0]['href']);
        $this->assertSame('A sentence about the first.', $props['series'][0]['summary']);
        $this->assertSame('$85', $props['series'][0]['price']);
        $this->assertSame('From $85', $props['series'][1]['price'], 'one that is asked for says where prices start');
        $this->assertArrayNotHasKey('byRequest', $props['series'][0], 'bought directly: nothing more is said');
        $this->assertTrue($props['series'][1]['byRequest'], 'asked for first: the list can say so beside the price');
        $this->assertStringEndsWith('/made-to-order', $props['meta']['canonical']);

        $nav = array_column($props['site']['nav'], 'href', 'label');
        $this->assertSame('/made-to-order', $nav['Made to order']);
        $this->assertSame(['Home', 'Gallery', 'Made to order'], array_slice(array_keys($nav), 0, 3));

        $this->get('/made-to-order/'.$second->slug)->assertOk();
        $this->assertNull($draft->slug);
    }

    public function test_the_list_sends_a_series_other_photographs_for_its_tile_in_her_order(): void
    {
        [$series] = $this->animals();
        $one = $this->publicSeries(['title' => 'One Photograph', 'sort_order' => 99]);

        $list = $this->get('/made-to-order')->assertOk()->viewData('page')['props']['series'];
        $cards = array_column($list, null, 'title');
        $card = $cards['Felted Animals'];

        // The first photograph is the tile's picture, whole; the others
        // follow in her order, whichever style they show: the list chooses
        // no style, as the series' page with none chosen.
        $this->assertSame(['All together'], $this->labelsOf([$card['image']]));
        $this->assertSame(['Pig', 'Pig and sheep'], $this->labelsOf($card['photos']));
        $this->assertSame(
            array_slice(array_column($this->seriesPage($series)['series']['views'], 'src'), 1),
            array_column($card['photos'], 'src'),
            'the same photographs, in the same order, as its page with no style chosen',
        );

        foreach ($card['photos'] as $photo) {
            $this->assertSame(['src', 'srcSet', 'width', 'height', 'alt'], array_keys($photo), 'a tile photograph and nothing else');
            $this->assertStringContainsString('/storage/photos/', $photo['src']);
        }

        // One photograph: a tile with nothing to go through.
        $this->assertArrayNotHasKey('photos', $cards[$one->title]);

        // A photograph that may not be shown is in neither.
        $this->seriesPhoto($series, 'Not ready', ['state' => PhotoState::Staged]);
        $again = array_column($this->get('/made-to-order')->assertOk()->viewData('page')['props']['series'], null, 'title')['Felted Animals'];
        $this->assertSame(['Pig', 'Pig and sheep'], $this->labelsOf($again['photos']));

        // No record's number reaches the page.
        $this->assertStringNotContainsString('"id"', (string) json_encode($list));
    }

    public function test_an_address_that_is_not_a_public_series_is_not_found(): void
    {
        $series = $this->publicSeries();
        $this->get('/made-to-order/'.$series->slug)->assertOk();

        $hidden = $this->publicSeries(['title' => 'Hidden One']);
        $hidden->archive();
        $trashed = $this->publicSeries(['title' => 'Trashed One']);
        $trashed->delete();
        $unpublished = $this->publicSeries(['title' => 'Taken Off']);
        $unpublished->unpublish();
        $bare = $this->publicSeries(['title' => 'No Photo'], photos: 0);

        foreach ([$hidden->slug, $trashed->slug, $unpublished->slug, $bare->slug, 'never-was', (string) $series->id, 'Felted-Animals', 'a/b'] as $address) {
            $this->get('/made-to-order/'.$address)->assertNotFound();
        }
    }

    public function test_a_series_page_shows_its_words_its_price_and_how_to_order(): void
    {
        [$series] = $this->animals();
        $series->forceFill(['summary' => 'Small felted animals.', 'description' => '<p>Made <strong>by hand</strong>.</p><script>x()</script>', 'note_prompt' => 'A colour you would like?'])->save();

        $response = $this->get('/made-to-order/'.$series->slug)->assertOk();
        $props = $response->viewData('page')['props'];
        $shown = $props['series'];

        $this->assertSame('site/series', $response->viewData('page')['component']);
        $this->assertSame('Felted Animals', $shown['title']);
        $this->assertSame('Small felted animals.', $shown['summary']);
        $this->assertStringContainsString('<strong>by hand</strong>', $shown['description']);
        $this->assertStringNotContainsString('script', $shown['description']);
        $this->assertSame('About three weeks', $shown['leadTime']);
        $this->assertSame('From $85', $shown['price'], 'the styles differ, and none is chosen');
        $this->assertSame(['Pig', 'Sheep', 'Highland cow'], array_column($shown['styles'], 'label'));
        $this->assertSame(['pig', 'sheep', 'highland-cow'], array_column($shown['styles'], 'value'));
        $this->assertSame(['$85', '$85', '$100'], array_column($shown['styles'], 'price'));
        $this->assertSame('/made-to-order/'.$series->slug.'?style=highland-cow', $shown['styles'][2]['href']);
        $this->assertArrayNotHasKey('style', $shown);
        $this->assertSame(['href' => '/cart/items', 'quantityMax' => 5, 'note' => ['prompt' => 'A colour you would like?', 'max' => 500]], $shown['cart']);
        $this->assertArrayNotHasKey('byRequest', $shown);
        $this->assertSame([['label' => 'Made to order', 'href' => '/made-to-order']], $props['breadcrumbs']);
        $this->assertStringEndsWith('/made-to-order/'.$series->slug, $props['meta']['canonical']);
        $this->assertNotNull($props['meta']['image'] ?? null, 'its first photograph is the picture for link previews');

        // No record's number reaches the page.
        $this->assertStringNotContainsString('"id"', (string) json_encode($shown));
    }

    public function test_choosing_a_style_brings_its_photographs_to_the_front_and_keeps_the_others(): void
    {
        [$series] = $this->animals();

        $this->assertSame(['All together', 'Pig', 'Pig and sheep'], $this->labels($this->seriesPage($series)), 'her order, with no style chosen');

        $pig = $this->seriesPage($series, 'pig');
        $this->assertSame(['Pig', 'Pig and sheep', 'All together'], $this->labels($pig), 'the style\'s own first; its first is the main picture; the rest follow');
        $this->assertSame('pig', $pig['series']['style']);
        $this->assertSame([true], array_values(array_filter(array_column($pig['series']['styles'], 'chosen'))));
        $this->assertSame('$85', $pig['series']['price']);
        $this->assertStringEndsWith('/made-to-order/'.$series->slug, $pig['meta']['canonical'], 'a style is the same page: one canonical address');

        $sheep = $this->seriesPage($series, 'sheep');
        $this->assertSame(['Pig and sheep', 'All together', 'Pig'], $this->labels($sheep), 'a photograph may show two styles, in each style\'s own order');

        $cow = $this->seriesPage($series, 'highland-cow');
        $this->assertSame(['All together', 'Pig', 'Pig and sheep'], $this->labels($cow), 'a style with no photograph of its own leaves her order');
        $this->assertSame('$100', $cow['series']['price']);

        // The photograph that shows two styles is one photograph, stored once.
        $this->assertSame(3, DB::table('photographs')->where('series_id', $series->id)->count());
        $this->assertCount(3, array_unique(array_column($pig['series']['views'], 'src')));

        // An unknown or malformed style is the page with none chosen.
        foreach (['goat', 'PIG', '1', '', 'pig-and-sheep'] as $unknown) {
            $page = $this->seriesPage($series, $unknown);
            $this->assertArrayNotHasKey('style', $page['series']);
            $this->assertSame(['All together', 'Pig', 'Pig and sheep'], $this->labels($page));
        }

        $this->get('/made-to-order/'.$series->slug.'?style[]=pig')->assertOk();
    }

    public function test_a_style_that_is_not_offered_and_a_photograph_that_cannot_be_shown_stay_off_the_page(): void
    {
        [$series, $styles] = $this->animals();
        $this->styleOf($series, 'Retired goat', active: false);
        $this->seriesPhoto($series, 'Staged view', ['state' => 'staged']);
        $this->seriesPhoto($series, 'Removed view')->delete();

        $page = $this->seriesPage($series);

        $this->assertSame(['Pig', 'Sheep', 'Highland cow'], array_column($page['series']['styles'], 'label'));
        $this->assertSame(['All together', 'Pig', 'Pig and sheep'], $this->labels($page));
        $this->assertArrayNotHasKey('style', $this->seriesPage($series, 'retired-goat')['series']);

        // Two styles whose names make the same address take their place in the order instead.
        $this->styleOf($series, 'pig!');
        $keys = array_column($this->seriesPage($series)['series']['styles'], 'value', 'label');
        $this->assertSame('pig', $keys['Pig']);
        $this->assertSame('style-4', $keys['pig!']);
        $this->assertNotNull($styles['pig']);
    }

    public function test_a_series_that_is_asked_for_first_has_a_way_to_ask_and_no_way_to_pay(): void
    {
        $series = $this->publicSeries(['title' => 'Pet Portraits', 'order_mode' => SeriesOrderMode::ApprovedFirst, 'base_price_cents' => 12000]);
        $this->styleOf($series, 'Small stone');

        $page = $this->seriesPage($series);

        $this->assertTrue($page['series']['byRequest']);
        $this->assertArrayNotHasKey('cart', $page['series']);
        $this->assertSame('From $120', $page['series']['price']);
        $this->assertArrayNotHasKey('price', $page['series']['styles'][0]);
        // "Ask for one" leads to the series' own request form (RequestFormsTest).
        $this->assertSame('/made-to-order/'.$series->slug.'/request', $page['requestHref']);
        $this->assertSame('/made-to-order/'.$series->slug.'/request?style=small-stone', $this->seriesPage($series, 'small-stone')['requestHref']);

        $this->addFromSeries($series, 'small-stone')->assertSessionHasErrors('cart');
        $this->assertSame([], $this->cartPage()['lines']);

        // The Contact form no longer takes a series (D-192 is over): the address is plain Contact.
        Page::query()->where('slug', 'contact')->firstOrFail()->publish();
        $contact = $this->get('/contact?series='.$series->slug)->assertOk()->viewData('page')['props'];
        $this->assertArrayNotHasKey('about', $contact);
        $this->assertStringNotContainsString('Pet Portraits', (string) json_encode($contact));

        // Without a price she gave, none is shown.
        $series->forceFill(['base_price_cents' => null])->save();
        $this->assertArrayNotHasKey('price', $this->seriesPage($series)['series']);
    }

    public function test_with_the_shop_off_the_work_is_shown_without_price_or_button(): void
    {
        [$series] = $this->animals();
        app(SiteSettings::class)->setMany([SettingKey::ShopEnabled->value => false]);

        $list = $this->get('/made-to-order')->assertOk()->viewData('page')['props'];
        $this->assertArrayNotHasKey('price', $list['series'][0]);
        $this->assertContains('Made to order', array_column($list['site']['nav'], 'label'));

        // Nor how a piece is come by: with the shop off none is bought either way.
        $this->publicSeries(['title' => 'Asked For First', 'order_mode' => SeriesOrderMode::ApprovedFirst, 'base_price_cents' => null]);
        $cards = array_column($this->get('/made-to-order')->assertOk()->viewData('page')['props']['series'], null, 'title');
        $this->assertArrayNotHasKey('byRequest', $cards['Asked For First']);
        $this->assertArrayNotHasKey('price', $cards['Asked For First']);
        app(SiteSettings::class)->setMany([SettingKey::ShopEnabled->value => true]);
        $cards = array_column($this->get('/made-to-order')->assertOk()->viewData('page')['props']['series'], null, 'title');
        $this->assertTrue($cards['Asked For First']['byRequest'], 'with the shop on and no price, the note stands in the price\'s place');
        $this->assertArrayNotHasKey('price', $cards['Asked For First']);
        app(SiteSettings::class)->setMany([SettingKey::ShopEnabled->value => false]);

        $response = $this->get('/made-to-order/'.$series->slug.'?style=highland-cow')->assertOk();
        $page = $response->viewData('page')['props'];

        $this->assertArrayNotHasKey('price', $page['series']);
        $this->assertArrayNotHasKey('cart', $page['series']);
        $this->assertArrayNotHasKey('added', $page);
        $this->assertSame(['Pig', 'Sheep', 'Highland cow'], array_column($page['series']['styles'], 'label'));
        $this->assertSame([], array_filter(array_column($page['series']['styles'], 'price')));
        $this->assertCount(3, $page['series']['views']);
        $this->assertSame('highland-cow', $page['series']['style']);

        foreach (['$85', '$100', '8500', '10000', '/cart'] as $money) {
            $this->assertStringNotContainsString($money, (string) $response->getContent());
        }

        $this->addFromSeries($series, 'pig')->assertNotFound();
    }

    public function test_the_sitemap_lists_the_list_and_each_public_series_once_without_a_style(): void
    {
        $this->assertStringNotContainsString('made-to-order', $this->get('/sitemap.xml')->assertOk()->streamedContent());

        [$series] = $this->animals();
        $hidden = $this->publicSeries(['title' => 'Hidden Series']);
        $hidden->archive();

        $map = $this->get('/sitemap.xml')->assertOk()->streamedContent();

        $this->assertSame(1, substr_count($map, '/made-to-order</loc>'));
        $this->assertSame(1, substr_count($map, '/made-to-order/'.$series->slug.'</loc>'));
        $this->assertStringNotContainsString($hidden->slug, $map);
        $this->assertStringNotContainsString('style=', $map);
    }

    // Add to cart ----------------------------------------------------------

    public function test_a_piece_from_a_series_goes_in_the_cart_with_its_style_its_note_and_its_price(): void
    {
        [$series] = $this->animals();

        $this->from(url('/made-to-order/'.$series->slug).'?style=highland-cow')
            ->addFromSeries($series, 'highland-cow', 2, "  Brown, please.\r\nFor <b>Ada</b> 🐄  ")
            ->assertRedirect('/made-to-order/'.$series->slug.'?style=highland-cow')
            ->assertSessionHasNoErrors();

        $this->assertSame('2 of “Felted Animals” (Highland cow) are in your cart.', $this->seriesPage($series)['added']['message']);

        $cart = $this->cartPage();
        $line = $cart['lines'][0];

        $this->assertSame('made_to_order', $line['kind']);
        $this->assertSame('Felted Animals', $line['title']);
        $this->assertSame('Made to order, Highland cow', $line['detail']);
        $this->assertSame("Brown, please.\nFor <b>Ada</b> 🐄", $line['note'], 'plain text, as typed; the page escapes it');
        $this->assertSame('$100.00', $line['unitPrice']);
        $this->assertSame('$200.00', $line['total']);
        $this->assertSame(2, $line['quantity']);
        $this->assertSame(5, $line['quantityMax']);
        $this->assertSame('/made-to-order/'.$series->slug.'?style=highland-cow', $line['href']);
        $this->assertSame(PublicPresenter::NOTE_PROMPT, $line['noteForm']['prompt']);
        $this->assertSame(500, $line['noteForm']['max']);
        $this->assertArrayNotHasKey('problem', $line);
        $this->assertFalse($cart['checkout']['blocked']);
        $this->assertSame('$200.00', $cart['totals']['subtotal']);
        $this->assertSame(1, $cart['site']['cart']['count'] ?? 1);

        // The session keeps references only: no price, no words but hers.
        $stored = session('shop.cart.lines')[0];
        $this->assertSame(['ref', 'kind', 'quantity', 'series', 'style', 'note'], array_keys($stored));

        // The same piece with a different note is a line of its own.
        $this->addFromSeries($series, 'highland-cow', 1, 'Black this time')->assertSessionHasNoErrors();
        $this->assertCount(2, $this->cartPage()['lines']);
    }

    public function test_what_cannot_be_added_is_refused_with_a_sentence_and_nothing_is_added(): void
    {
        [$series] = $this->animals();
        $plain = $this->publicSeries(['title' => 'Ornaments', 'accepts_notes' => false, 'base_price_cents' => 3200]);

        $this->addFromSeries($series)->assertSessionHasErrors(['style' => CartWords::CHOOSE_A_STYLE]);
        $this->addFromSeries($series, 'goat')->assertSessionHasErrors(['style' => CartWords::CHOOSE_A_STYLE]);
        $this->addFromSeries($series, 'pig', 0)->assertSessionHasErrors('quantity');
        $this->addFromSeries($series, 'pig', 6)->assertSessionHasErrors(['quantity' => 'Choose how many, from 1 to 5.']);
        $this->addFromSeries($series, 'pig', 'two')->assertSessionHasErrors('quantity');
        $this->addFromSeries($series, 'pig', 1, str_repeat('é', 501))->assertSessionHasErrors(['note' => CustomerNotes::tooLong()]);
        $this->addFromSeries($series, 'pig', 1, str_repeat('x', 100000))->assertSessionHasErrors(['note' => CustomerNotes::tooLong()]);
        $this->post('/cart/items', ['series' => $series->slug, 'style' => 'pig', 'note' => ['an', 'array']])->assertSessionHasErrors('note');
        $this->addFromSeries($plain, null, 1, 'A note where none is taken')->assertSessionHasErrors(['note' => CustomerNotes::NOT_OFFERED]);
        $this->post('/cart/items', ['series' => 'never-was'])->assertNotFound();
        $this->post('/cart/items', ['series' => ['x']])->assertNotFound();
        $this->post('/cart/items', ['series' => (string) $series->id])->assertNotFound();

        $this->assertSame([], $this->cartPage()['lines']);

        // A price sent by the visitor is never read.
        $this->post('/cart/items', ['series' => $plain->slug, 'price' => 1, 'unit_price_cents' => 1, 'base_price_cents' => 1])->assertSessionHasNoErrors();
        $this->addFromSeries($series, 'pig', 5, str_repeat('é', 500))->assertSessionHasNoErrors();
        $lines = $this->cartPage()['lines'];
        $this->assertSame('$32.00', $lines[0]['unitPrice']);
        $this->assertArrayNotHasKey('noteForm', $lines[0], 'a series that takes no note offers no box');
        $this->assertSame(500, mb_strlen($lines[1]['note']));
    }

    public function test_a_refused_note_is_answered_respectfully_wherever_it_is_given_and_never_logged(): void
    {
        [$series] = $this->animals();
        // From here on: nothing at all is written to a log.
        Log::spy();
        $rude = 'Write '.strtoupper(self::REFUSED_WORD).' on it';

        // 1. On the series' page.
        $this->from(url('/made-to-order/'.$series->slug).'?style=pig')
            ->addFromSeries($series, 'pig', 1, $rude)
            ->assertRedirect('/made-to-order/'.$series->slug.'?style=pig')
            ->assertSessionHasErrors(['note' => CustomerNotes::REFUSED]);
        $this->assertSame([], $this->cartPage()['lines']);

        // A word that only contains it, and a place name, are taken.
        $this->addFromSeries($series, 'pig', 1, 'From the '.self::REFUSED_WORD.'ers of Scunthorpe')->assertSessionHasNoErrors();
        $line = $this->cartPage()['lines'][0]['line'];

        // 2. In the cart: the same check; the note stays as it was.
        $this->put('/cart/items/'.$line.'/note', ['note' => 'A rude   PHRASE, please'])
            ->assertSessionHasErrors(['note.'.$line => CustomerNotes::REFUSED]);
        $this->put('/cart/items/'.$line.'/note', ['note' => str_repeat('x', 501)])
            ->assertSessionHasErrors(['note.'.$line => CustomerNotes::tooLong()]);
        $this->assertSame('From the '.self::REFUSED_WORD.'ers of Scunthorpe', $this->cartPage()['lines'][0]['note']);

        $this->put('/cart/items/'.$line.'/note', ['note' => ' Green instead '])->assertRedirect('/cart')->assertSessionHasNoErrors();
        $this->assertSame('Green instead', $this->cartPage()['lines'][0]['note']);
        $this->put('/cart/items/'.$line.'/note', ['note' => ''])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('note', $this->cartPage()['lines'][0]);

        // 3. At checkout: a note that reached the cart some other way, or
        // before the list changed, is caught before anything is written.
        $lines = session('shop.cart.lines');
        $lines[0]['note'] = $rude;
        session(['shop.cart.lines' => $lines]);

        $cart = $this->cartPage();
        $this->assertSame(CartWords::noteRefused('“Felted Animals”'), $cart['lines'][0]['problem']);
        $this->assertTrue($cart['checkout']['blocked']);

        $this->checkOut(['key' => (string) Str::uuid(), 'shipping' => 1500, 'lines' => [$line => 8500]])->assertRedirect('/cart');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Reservation::query()->count());

        // The same three places gave the same sentence, which never says the word.
        foreach ([CustomerNotes::REFUSED, CartWords::noteRefused('“Felted Animals”')] as $sentence) {
            $this->assertStringNotContainsStringIgnoringCase(self::REFUSED_WORD, $sentence);
            $this->assertStringContainsString('cannot take this request as it is written', $sentence);
        }

        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log'] as $level) {
            Log::shouldNotHaveReceived($level);
        }

        $this->assertSame(0, DB::table('activity_log')->count());
    }

    public function test_a_note_cannot_be_written_on_a_line_that_takes_none_but_can_always_be_taken_out(): void
    {
        $series = $this->publicSeries();
        $piece = $this->sellable();
        $this->addOriginal($piece);
        $this->addFromSeries($series, null, 1, 'Blue')->assertSessionHasNoErrors();
        [$original, $made] = array_column($this->cartPage()['lines'], 'line');

        $this->put('/cart/items/'.$original.'/note', ['note' => 'On an original'])->assertRedirect('/cart');
        $this->assertArrayNotHasKey('note', $this->cartPage()['lines'][0]);
        $this->put('/cart/items/aaaaaaaaaaaa/note', ['note' => 'Nothing there'])->assertRedirect('/cart');

        $series->forceFill(['accepts_notes' => false])->save();

        $line = $this->cartPage()['lines'][1];
        $this->assertSame(CartWords::noteNotOffered('“Felted Animals”'), $line['problem']);
        $this->assertNotNull($line['noteForm'], 'the box stays, so the note can be taken out');
        $this->put('/cart/items/'.$made.'/note', ['note' => 'Red'])->assertSessionHasErrors(['note.'.$made => CustomerNotes::NOT_OFFERED]);
        $this->put('/cart/items/'.$made.'/note', ['note' => ''])->assertSessionHasNoErrors();

        $line = $this->cartPage()['lines'][1];
        $this->assertArrayNotHasKey('problem', $line);
        $this->assertArrayNotHasKey('noteForm', $line);

        // How many of one: fewer than of a print.
        $this->patch('/cart/items/'.$made, ['quantity' => 6])->assertSessionHasErrors('quantity.'.$made);
        $this->patch('/cart/items/'.$made, ['quantity' => 5])->assertSessionHasNoErrors();
        $this->assertSame(5, $this->cartPage()['lines'][1]['quantity']);
    }

    // Checkout -------------------------------------------------------------

    public function test_buying_from_a_series_holds_nothing_and_the_order_keeps_its_own_copy(): void
    {
        [$series, $styles] = $this->animals();
        $piece = $this->sellable(12000);

        $this->addFromSeries($series, 'highland-cow', 2, "Brown, please.\nFor <i>Ada</i>");
        $this->addOriginal($piece);
        $this->checkOut()->assertRedirectContains('/fake-gateway/pay/');

        $order = Order::query()->latest('id')->firstOrFail();
        $item = $order->items->firstWhere('kind', OrderItemKind::MadeToOrder);

        $this->assertNotNull($item);
        $this->assertSame([$series->id, $styles['cow']->id], [$item->series_id, $item->series_style_id]);
        $this->assertSame('Felted Animals', $item->title);
        $this->assertSame('Made to order, Highland cow', $item->description);
        $this->assertSame(['style' => 'Highland cow', 'lead_time' => 'About three weeks'], $item->options);
        $this->assertSame([2, 10000], [$item->quantity, $item->unit_price_cents]);
        $this->assertSame("Brown, please.\nFor <i>Ada</i>", $item->customer_note);
        $this->assertSame(20000 + 12000, $order->subtotal_cents);
        $this->assertSame('Made to order, Highland cow', $item->kindInWords());

        // Only the original is held: nothing is ever held for what is made to order.
        $this->assertSame(1, Reservation::query()->count());
        $this->assertNotNull(Reservation::query()->firstOrFail()->artwork_id);

        // A second buyer can order the very same thing at once.
        $again = $this->pressPay([LineRequest::fromSeries($series->id, $styles['cow']->id, 5, 10000, 'Another')]);
        $this->assertSame(StartStatus::PayAt, $again->status);
        $this->assertSame(1, Reservation::query()->count());

        // Paid; then the studio renames, reprices and removes the style and
        // changes and trashes the series. The order says what it said.
        $this->payFor($order);
        $styles['cow']->delete();
        $series->forceFill(['title' => 'Renamed Series', 'base_price_cents' => 99900, 'lead_time' => 'A year'])->save();
        $series->delete();

        $item->refresh();
        $this->assertSame([$series->id, null], [$item->series_id, $item->series_style_id], 'only the link to the removed style is cleared');
        $this->assertSame(['Felted Animals', 'Made to order, Highland cow', 10000], [$item->title, $item->description, $item->unit_price_cents]);
        $this->assertSame(['style' => 'Highland cow', 'lead_time' => 'About three weeks'], $item->options);
        $this->assertSame("Brown, please.\nFor <i>Ada</i>", $item->customer_note);
        $this->assertSame(32000 + 1500, $order->refresh()->total_cents);
    }

    public function test_what_changed_about_a_series_since_the_cart_was_filled_is_said_and_nothing_is_written(): void
    {
        [$series, $styles] = $this->animals();
        $name = '“Felted Animals”';
        $ask = fn (?int $style, int $shown, ?string $note = null, int $quantity = 1) => $this->pressPay([LineRequest::fromSeries($series->id, $style, $quantity, $shown, $note)]);
        $kinds = fn ($start): array => array_map(fn ($change) => $change->kind, $start->changes);

        // Repriced, on the series and through the style.
        $series->forceFill(['base_price_cents' => 9000])->save();
        $start = $ask($styles['pig']->id, 8500);
        $this->assertSame(StartStatus::Changed, $start->status);
        $this->assertSame([ChangeKind::PriceChanged], $kinds($start));
        $this->assertSame([8500, 9000, $series->id], [$start->changes[0]->wasCents, $start->changes[0]->nowCents, $start->changes[0]->seriesId]);
        $this->assertSame('The price of “Felted Animals” has changed from $85.00 to $90.00. Your cart now shows the new price.', CartWords::explain($start->changes[0], $name));

        $styles['cow']->forceFill(['price_adjustment_cents' => 2000])->save();
        $this->assertSame([ChangeKind::PriceChanged], $kinds($ask($styles['cow']->id, 10500)));
        $this->assertSame(StartStatus::PayAt, $ask($styles['cow']->id, 11000)->status);

        // The style removed, switched off, another series', or none chosen where there are styles.
        $styles['sheep']->forceFill(['is_active' => false])->save();
        $other = $this->styleOf($this->publicSeries(['title' => 'Another Series']), 'Fox');
        foreach ([$styles['sheep']->id, $other->id, 999999, null] as $style) {
            $this->assertSame([ChangeKind::StyleUnavailable], $kinds($ask($style, 9000)));
        }
        $this->assertStringContainsString('is no longer offered', CartWords::explain($ask(null, 9000)->changes[0], $name));

        // The note: refused, too long, or no longer taken.
        $this->assertSame([ChangeKind::NoteRefused], $kinds($ask($styles['pig']->id, 9000, 'so '.self::REFUSED_WORD.' it is')));
        $this->assertSame([ChangeKind::NoteRefused], $kinds($ask($styles['pig']->id, 9000, str_repeat('x', 501))));
        $series->forceFill(['accepts_notes' => false])->save();
        $this->assertSame([ChangeKind::NoteNotOffered], $kinds($ask($styles['pig']->id, 9000, 'Blue')));
        $this->assertSame(StartStatus::PayAt, $ask($styles['pig']->id, 9000, "  \n ")->status, 'an empty note is no note');
        $series->forceFill(['accepts_notes' => true])->save();

        // More than may be ordered at once.
        $this->assertSame([ChangeKind::Unavailable], $kinds($ask($styles['pig']->id, 9000, quantity: 6)));

        // Switched to "asked for first".
        $series->forceFill(['order_mode' => SeriesOrderMode::ApprovedFirst])->save();
        $start = $ask($styles['pig']->id, 9000);
        $this->assertSame([ChangeKind::NeedsApproval], $kinds($start));
        $this->assertStringContainsString('is now made by request', CartWords::explain($start->changes[0], $name));
        $series->forceFill(['order_mode' => SeriesOrderMode::Direct])->save();

        // Without a price, or with one a style takes to nothing.
        $styles['pig']->forceFill(['price_adjustment_cents' => -9000])->save();
        $this->assertSame([ChangeKind::Unavailable], $kinds($ask($styles['pig']->id, 9000)));
        $styles['pig']->forceFill(['price_adjustment_cents' => 0])->save();

        // Taken off the site, hidden, in the trash, without a photograph, or never there.
        $series->unpublish();
        $this->assertSame([ChangeKind::Unavailable], $kinds($ask($styles['pig']->id, 9000)));
        $series->publish();
        $this->assertSame(StartStatus::PayAt, $ask($styles['pig']->id, 9000)->status);
        $series->delete();
        $this->assertSame([ChangeKind::Unavailable], $kinds($ask($styles['pig']->id, 9000)));
        $this->assertSame([ChangeKind::Unavailable], $kinds($this->pressPay([LineRequest::fromSeries(424242, null, 1, 9000)])));

        // Three orders were written (the three PayAt above); no refused one wrote anything, and nothing was held.
        $this->assertSame(3, Order::query()->count());
        $this->assertSame(3, OrderItem::query()->count());
        $this->assertSame(0, Reservation::query()->count());
    }

    public function test_the_cart_says_each_change_in_a_sentence_before_checkout_is_pressed(): void
    {
        [$series, $styles] = $this->animals();
        $this->addFromSeries($series, 'sheep', 1, 'Blue');
        $problem = fn (): ?string => $this->cartPage()['lines'][0]['problem'] ?? null;

        $this->assertNull($problem());

        // A new price is simply the price the cart shows; pressing "Check out" with the old one says so.
        $form = json_decode((string) json_encode($this->cartPage()['checkout']['form']), true);
        $series->forceFill(['base_price_cents' => 9000])->save();
        $this->assertSame('$90.00', $this->cartPage()['lines'][0]['unitPrice']);
        $this->checkOut($form)->assertRedirect('/cart');
        $this->assertSame(['The price of “Felted Animals” has changed from $85.00 to $90.00. Your cart now shows the new price.'], $this->notices());
        $this->assertSame(0, Order::query()->count());

        $series->forceFill(['order_mode' => SeriesOrderMode::ApprovedFirst])->save();
        $this->assertSame(CartWords::needsApproval('“Felted Animals”'), $problem());
        $this->assertTrue($this->cartPage()['checkout']['blocked']);
        $series->forceFill(['order_mode' => SeriesOrderMode::Direct])->save();

        DB::table('photograph_series_style')->where('series_style_id', $styles['sheep']->id)->delete();
        $styles['sheep']->delete();
        $this->assertSame(CartWords::styleUnavailable('“Felted Animals”'), $problem());
        $this->assertSame('Made to order', $this->cartPage()['lines'][0]['detail']);

        $series->unpublish();
        $line = $this->cartPage()['lines'][0];
        $this->assertSame(CartWords::unavailable(null), $line['problem']);
        $this->assertSame(CartWords::NOT_NAMED, $line['title'], 'a series that is off the site is not named');
        $this->assertArrayNotHasKey('href', $line);
        $this->assertArrayNotHasKey('image', $line);
    }

    // After the order ------------------------------------------------------

    public function test_the_buyer_the_studio_and_the_emails_show_the_style_and_the_note_as_plain_text(): void
    {
        app(SiteSettings::class)->setMany([SettingKey::ContactEmail->value => 'studio.contact@example.com']);
        [$series] = $this->animals();
        $note = "Brown <b>please</b> & *soon*\n[link](http://example.test) for Ada";

        $this->addFromSeries($series, 'highland-cow', 2, $note)->assertSessionHasNoErrors();
        $this->checkOut()->assertRedirectContains('/fake-gateway/pay/');
        $order = $this->payFor(Order::query()->latest('id')->firstOrFail());

        // Her own page.
        $response = $this->get('/order/'.$order->public_token)->assertOk();
        $line = $response->viewData('page')['props']['order']['lines'][0];
        $this->assertSame('Made to order, Highland cow', $line['detail']);
        $this->assertSame($note, $line['note']);
        $this->assertTrue($line['toMake']);
        $this->assertSame('About three weeks', $line['leadTime']);
        $this->assertStringNotContainsString('<b>please</b>', (string) $response->getContent(), 'escaped in the page');
        $this->assertMatchesRegularExpression('/(&lt;|\\\\u003C)b(&gt;|\\\\u003E)please/', (string) $response->getContent());

        // The studio's page.
        $studio = $this->studioOrder($order);
        $shown = $studio['lines'][0];
        $this->assertSame('Made to order, Highland cow', $shown['detail']);
        $this->assertSame($note, $shown['note']);
        $this->assertTrue($shown['toMake']);
        $this->assertSame(['key' => 'to_send', 'label' => 'To make, then send'], $shown['state']);
        $this->assertSame('About three weeks', $shown['leadTime']);
        $this->assertSame(OrderStatus::MAKE_THEN_SEND, $studio['status']['next']);

        // "This will not be made" works as for any item.
        $this->post('/studio/orders/'.$order->id.'/items/'.$shown['id'].'/will-not-be-sent')->assertRedirect();
        $this->assertSame(['key' => 'declined', 'label' => 'Will not be made'], $this->studioOrder($order)['lines'][0]['state']);
        $this->post('/studio/orders/'.$order->id.'/items/'.$shown['id'].'/will-be-sent')->assertRedirect();

        // The emails.
        $mails = [];
        foreach (Mail::mailer()->getSymfonyTransport()->messages() as $sent) {
            /** @var Email $email */
            $email = $sent->getOriginalMessage();
            $mails[] = ['text' => html_entity_decode((string) $email->getTextBody(), ENT_QUOTES | ENT_HTML5), 'html' => (string) $email->getHtmlBody()];
        }

        $this->assertCount(2, $mails);
        [$toStudio, $toBuyer] = $mails;

        $this->assertStringContainsString('2 × Felted Animals (Made to order, Highland cow): $200.00', $toStudio['text']);
        $this->assertStringContainsString('The buyer’s note: Brown <b>please</b> & *soon* [link](http://example.test) for Ada', $toStudio['text']);
        $this->assertStringContainsString('Something in it is to be made, then sent.', $toStudio['text']);
        $this->assertStringContainsString('Your note: Brown <b>please</b> & *soon* [link](http://example.test) for Ada', $toBuyer['text']);
        $this->assertStringContainsString('is made for you first, then sent to that address', $toBuyer['text']);
        $this->assertStringContainsString('“Felted Animals”: About three weeks', $toBuyer['text']);

        foreach ($mails as $mail) {
            $this->assertStringNotContainsString('<b>please</b>', $mail['html'], 'never markup');
            $this->assertStringNotContainsString('<em>soon</em>', $mail['html'], 'never Markdown');
            $this->assertStringNotContainsString('href="http://example.test"', $mail['html'], 'never a link she wrote');
            $this->assertStringContainsString('&lt;b&gt;please', $mail['html']);
        }
    }

    public function test_an_order_of_ready_things_only_reads_as_before(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $line = $this->studioOrder($order)['lines'][0];

        $this->assertFalse($line['toMake']);
        $this->assertNull($line['leadTime']);
        $this->assertSame('To send', $line['state']['label']);
        $this->assertSame('Pack it and send it, then mark it as sent.', $this->studioOrder($order)['status']['next']);
        $this->assertArrayNotHasKey('toMake', $this->get('/order/'.$order->public_token)->viewData('page')['props']['order']['lines'][0]);
        $this->assertSame(Control::class, Control::class);
    }
}
