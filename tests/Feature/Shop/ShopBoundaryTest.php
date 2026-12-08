<?php

namespace Tests\Feature\Shop;

use App\Models\Artwork;
use App\Models\Order;
use App\Models\PrintOption;
use App\Models\Series;
use App\Models\User;
use App\Payments\CustomerFacts;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Cart\Cart;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\StartCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Shop\MakesSeries;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * The publication boundary with the shop on (the same method as
 * Site\PublicBoundaryTest, which runs with it off): a recognisable value
 * is planted in every private field the shop adds or touches, and every
 * page a visitor can reach, the shop's own included, is searched for it.
 * Prices are public while the shop is on; nothing else here is.
 */
class ShopBoundaryTest extends TestCase
{
    use MakesPublicPieces;
    use MakesSeries;
    use RefreshDatabase;
    use RunsTheShop;
    use UsesTheCart;

    /** @var array<string, string> */
    private array $markers = [];

    private Artwork $piece;

    private Order $someoneElses;

    private Order $own;

    private Series $series;

    private Series $draftSeries;

    /** @var list<array<string, mixed>> */
    private array $afterTheOrder = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        $this->openTheShop(shippingCents: 1500);
        $this->plant();
    }

    private function plant(): void
    {
        $this->piece = $this->sellable(12000, 'Public Heron', ['private_note' => 'PRIVATENOTEMARKER', 'sort_order' => 7777331]);
        DB::table('artworks')->where('id', $this->piece->id)->update(['source_ref' => 'SOURCEREFMARKER', 'lock_version' => 987654]);
        $print = $this->printOf($this->piece, 4500, stock: 4242424, label: 'A4');
        PrintOption::factory()->for($this->piece)->create(['label' => 'INACTIVEPRINTMARKER', 'price_cents' => 5000, 'is_active' => false]);

        // Pieces the site does not show, however they are sold.
        $draft = Artwork::factory()->available(7654300)->create(['title' => 'DRAFTTITLEMARKER', 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($draft);
        // For sale when she put it in her cart; shown only since (below).
        $shown = $this->sellable(9876500, 'Shown Only Stone');

        // Someone else's order, paid, with a made-up buyer; and it holds prints.
        $this->someoneElses = $this->orderAtThePaymentPage(LineRequest::print($print->id, 3));
        $this->deliver(Control::pay($this->referenceOf($this->someoneElses), new CustomerFacts(
            email: 'buyer-marker@example.test', name: 'Buyermarker Person', shippingName: 'Buyermarker Person',
            line1: 'SHIPLINEMARKER Street', city: 'Markerville', state: 'OR', postalCode: '00002', country: 'US',
        )))->assertOk();
        DB::table('orders')->where('id', $this->someoneElses->id)->update(['studio_note' => 'STUDIONOTEMARKER', 'attention_note' => 'ATTENTIONNOTEMARKER']);
        $this->someoneElses->refresh();

        $this->plantSeries();

        // This visitor's own cart and her own order, waiting for payment.
        $this->addOriginal($this->piece);
        $this->addPrint($this->piece, 'A4', 2);
        $this->addOriginal($shown);
        session(['shop.cart.lines' => [...session('shop.cart.lines'), ['ref' => 'draftdraft12', 'kind' => 'original', 'quantity' => 1, 'artwork' => $draft->id]]]);
        // After her order is started: a piece from the series with her own
        // note, and one from a series that is not on the site.
        $this->afterTheOrder = [
            ['ref' => 'madetoorder1', 'kind' => 'made_to_order', 'quantity' => 2, 'series' => $this->series->id, 'style' => $this->series->styles()->firstOrFail()->id, 'note' => 'Her own note'],
            ['ref' => 'draftseries1', 'kind' => 'made_to_order', 'quantity' => 1, 'series' => $this->draftSeries->id, 'style' => null, 'note' => 'To a draft'],
        ];
        $this->checkOutOwn();
        DB::table('artworks')->where('id', $shown->id)->update(['sales_method' => 'display_only']);

        $this->markers = [
            'private note' => 'PRIVATENOTEMARKER',
            'piece source ref' => 'SOURCEREFMARKER',
            'lock version' => '987654',
            'curation order' => '7777331',
            'print stock' => '4242424',
            'print stock left' => '4242421',
            'inactive print' => 'INACTIVEPRINTMARKER',
            'draft title' => 'DRAFTTITLEMARKER',
            'draft price' => '76,543',
            'price of a piece shown only' => '98,765',
            'sales method' => 'fixed_price',
            'sales method, the other' => 'display_only',
            'sales method field' => 'sales_method',
            'sales method label' => 'For sale at a set price',
            'someone else\'s order number' => $this->someoneElses->number,
            'someone else\'s order address' => $this->someoneElses->public_token,
            'someone else\'s submission' => $this->someoneElses->submission_key,
            'buyer name' => 'Buyermarker',
            'buyer email' => 'buyer-marker@example.test',
            'buyer address' => 'SHIPLINEMARKER',
            'studio note on an order' => 'STUDIONOTEMARKER',
            'attention note' => 'ATTENTIONNOTEMARKER',
            'visitor' => app(Cart::class)->visitor(),
            'visitor hash' => (string) StartCheckout::sourceHash(app(Cart::class)->visitor()),
            'gateway reference' => $this->referenceOf($this->someoneElses),
            'payment reference' => (string) Control::paymentReferenceOf($this->referenceOf($this->someoneElses)),
            'idempotency key' => $this->checkoutOf($this->own)->idempotency_key,
            'studio address' => '/studio',
            'sign-in link' => '/login',
        ];
    }

    /**
     * Made to order: a series on the site that is bought directly, with
     * what is private about it; a series that is not on the site; and
     * somebody else's paid order of a piece, with her note.
     */
    private function plantSeries(): void
    {
        $this->series = $this->publicSeries(['title' => 'Public Felted Animals', 'base_price_cents' => 8500, 'sort_order' => 8888442], photos: 0, publish: false);
        DB::table('series')->where('id', $this->series->id)->update(['source_ref' => 'SERIESSOURCEREFMARKER', 'lock_version' => 876543]);
        $photo = $this->seriesPhoto($this->series, 'Pig', ['original_name' => 'SERIESORIGINALNAMEMARKER.jpg']);
        $this->seriesPhoto($this->series, 'SERIESSTAGEDLABELMARKER', ['state' => 'staged']);
        $style = $this->styleOf($this->series, 'Pig', photos: [$photo]);
        $this->styleOf($this->series, 'INACTIVESTYLEMARKER', addsCents: 1357900, active: false);
        DB::table('series_options')->insert(['series_id' => $this->series->id, 'group_label' => 'OPTIONGROUPMARKER', 'label' => 'OPTIONLABELMARKER', 'price_adjustment_cents' => 2468000, 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->series->publish();

        $this->draftSeries = $this->publicSeries(['title' => 'DRAFTSERIESMARKER', 'base_price_cents' => 6543200], publish: false);

        $made = $this->orderAtThePaymentPage(LineRequest::fromSeries($this->series->id, $style->id, 1, 8500, 'SOMEONEELSESNOTEMARKER'));
        $this->deliver(Control::pay($this->referenceOf($made), new CustomerFacts(
            email: 'made-buyer-marker@example.test', name: 'Madebuyermarker Person', shippingName: 'Madebuyermarker Person',
            line1: 'MADESHIPMARKER Street', city: 'Markerville', state: 'OR', postalCode: '00003', country: 'US',
        )))->assertOk();

        $this->markers += [
            'series source ref' => 'SERIESSOURCEREFMARKER',
            'series lock version' => '876543',
            'series order' => '8888442',
            'series photo name' => 'SERIESORIGINALNAMEMARKER',
            'staged series photo' => 'SERIESSTAGEDLABELMARKER',
            'style not offered' => 'INACTIVESTYLEMARKER',
            'price of a style not offered' => '13,579',
            'series option group' => 'OPTIONGROUPMARKER',
            'series option' => 'OPTIONLABELMARKER',
            'series option price' => '24,680',
            'draft series' => 'DRAFTSERIESMARKER',
            'draft series price' => '65,432',
            'someone else\'s note' => 'SOMEONEELSESNOTEMARKER',
            'someone else\'s made-to-order order' => $made->number,
            'the other buyer' => 'Madebuyermarker',
            'the other buyer\'s address' => 'MADESHIPMARKER',
            'order mode' => 'approved_first',
            'order mode label' => 'Bought directly',
        ];
    }

    /** Her own order: for the piece and the prints, the two lines that can be ordered. */
    private function checkOutOwn(): void
    {
        $page = $this->cartPage();

        // The lines that cannot be ordered are taken out for the press, and put back after.
        $all = session('shop.cart.lines');
        session(['shop.cart.lines' => array_slice($all, 0, 2)]);
        $this->checkOut()->assertRedirectContains('/fake-gateway/pay/');
        $this->own = Order::query()->latest('id')->firstOrFail();
        session(['shop.cart.lines' => [...$all, ...$this->afterTheOrder], 'shop.cart.pending' => ['order' => $this->own->id, 'same' => false]]);
        $this->assertCount(4, $page['lines']);
    }

    /**
     * @return list<string>
     */
    private function addresses(): array
    {
        return [
            '/',
            '/gallery',
            '/artwork/'.$this->piece->slug,
            '/cart',
            '/order/'.$this->own->public_token,
            '/fake-gateway/pay/'.$this->referenceOf($this->own),
            '/checkout',
            '/made-to-order',
            '/made-to-order/'.$this->series->slug,
            '/made-to-order/'.$this->series->slug.'?style=pig',
            '/made-to-order/'.$this->series->slug.'?style=inactivestylemarker',
            '/made-to-order/draftseriesmarker',
            '/no-such-page',
            '/order/'.str_repeat('a', 64),
        ];
    }

    public function test_no_private_value_reaches_any_page_with_the_shop_on(): void
    {
        $owner = User::factory()->owner()->create(['email' => 'signed-in-owner-marker@example.test', 'name' => 'Ownermarker']);
        $this->markers['signed-in email'] = 'signed-in-owner-marker@example.test';
        $this->markers['signed-in name'] = 'Ownermarker';

        foreach ([null, $owner] as $viewer) {
            foreach ($this->addresses() as $address) {
                $response = ($viewer !== null ? $this->actingAs($viewer) : $this)->followingRedirects()->get($address);
                $body = (string) $response->getContent()."\n".json_encode($response->viewData('page'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                // The files the page loads are named by the build, not by anything stored.
                $body = (string) preg_replace('#/build/[^"\'\s<>]+#', '', $body);

                $this->assertStringContainsString('data-page', $body, "{$address} is an Inertia page");

                foreach ($this->markers as $what => $marker) {
                    $this->assertNotSame('', $marker, $what);
                    $this->assertStringNotContainsString($marker, $body, "The {$what} appears on {$address}".($viewer ? ' (signed in)' : ''));
                }

                $this->assertNull($response->viewData('page')['props']['auth']['user'], "{$address} is told nobody is signed in");
            }
        }
    }

    public function test_the_shops_pages_send_views_never_models_and_no_field_named_like_a_number_or_a_token(): void
    {
        foreach ($this->addresses() as $address) {
            $props = $this->followingRedirects()->get($address)->viewData('page')['props'];
            $keys = [];
            array_walk_recursive($props, function ($value, $key) use (&$keys): void {
                $keys[] = (string) $key;
            });

            foreach ($keys as $key) {
                // The lines of the cart are named by made-up names, which the checkout form sends back as keys.
                if (preg_match('/\A[a-z0-9]{12}\z/', $key) === 1) {
                    continue;
                }

                $this->assertDoesNotMatchRegularExpression('/(^|_)(id|ids|key|token)$|[a-z](Id|Ids|Key|Token)$/', $key, "{$address} sends a field named like a record number or a token: {$key}");
                $this->assertNotContains($key, ['artwork_id', 'print_option_id', 'order_id', 'stock', 'reserved', 'left', 'price_cents', 'unit_price_cents', 'source_hash', 'submission_key', 'public_token', 'created_at', 'updated_at', 'payment_state', 'customer_note', 'studio_note'], "{$address} sends a model field: {$key}");
            }
        }
    }

    public function test_the_cart_shows_her_own_things_and_the_order_page_her_own_order_only(): void
    {
        $cart = $this->cartPage();

        $this->assertSame(['Public Heron', 'Public Heron', 'Shown Only Stone', 'Something in your cart', 'Public Felted Animals', 'Something in your cart'], array_column($cart['lines'], 'title'));
        $this->assertSame(['Made to order, Pig', 'Her own note', '$85.00'], [$cart['lines'][4]['detail'], $cart['lines'][4]['note'], $cart['lines'][4]['unitPrice']]);
        $this->assertArrayNotHasKey('unitPrice', $cart['lines'][5], 'a series that is not on the site has no price and no name');
        $this->assertArrayNotHasKey('unitPrice', $cart['lines'][2], 'a piece that is shown only has no price');
        $this->assertSame('/order/'.$this->own->public_token, $cart['waiting']['href']);

        $order = $this->get('/order/'.$this->own->public_token)->viewData('page')['props']['order'];
        $this->assertSame($this->own->number, $order['number']);
        $this->assertSame('confirming', $order['state']);
    }
}
