<?php

namespace Tests\Feature\Shop;

use App\Enums\OrderItemKind;
use App\Enums\PaymentState;
use App\Enums\SeriesOrderMode;
use App\Enums\SettingKey;
use App\Models\ActivityLogEntry;
use App\Models\Order;
use App\Models\Page;
use App\Models\PieceRequest;
use App\Models\Series;
use App\Models\User;
use App\Shop\Cart\CartWords;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\StartStatus;
use App\Site\SearchEngines;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use Tests\Support\Shop\MakesRequests;
use Tests\Support\Shop\MakesSeries;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * "Offer made to order" in Site settings (D-242, design audit AU-43), and
 * what the list says when there is nothing in it (D-234).
 *
 * Three states. On with a series on the site: the list, and "Made to
 * order" in the menu. On with none: the list is still answered, says so,
 * and is neither linked nor listed. Off: none of it is on the site, as if
 * every series had been taken off it, and the studio works as before.
 * Orders and quotes that exist have their own copy and are not touched.
 */
class MadeToOrderSettingTest extends TestCase
{
    use MakesPublicPieces;
    use MakesRequests;
    use MakesSeries;
    use RefreshDatabase;
    use RunsTheShop;
    use UsesTheCart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        // A site that may be listed: "noindex" is then a page's own answer.
        config(['site.allow_indexing' => true]);
        Notification::fake();
        $this->openTheShop(shippingCents: 1500);
    }

    private function offer(bool $on): void
    {
        app(SiteSettings::class)->set(SettingKey::MadeToOrderEnabled, $on);
    }

    /**
     * @return array<string, mixed>
     */
    private function propsOf(string $address): array
    {
        /** @var array<string, mixed> $props */
        $props = $this->get($address)->assertOk()->viewData('page')['props'];

        return $props;
    }

    /**
     * The addresses the menu and the footer lead to, on the home page.
     *
     * @return array{nav: list<string>, footer: list<string>}
     */
    private function links(): array
    {
        $site = $this->propsOf('/')['site'];

        return ['nav' => array_column($site['nav'], 'href'), 'footer' => array_column($site['footer'], 'href')];
    }

    private function sitemap(): string
    {
        return (string) $this->get('/sitemap.xml')->assertOk()->streamedContent();
    }

    // The setting -----------------------------------------------------------

    public function test_made_to_order_is_offered_until_she_turns_it_off(): void
    {
        $this->assertSame('1', SettingKey::MadeToOrderEnabled->default());
        $this->assertTrue((new SiteSettings)->madeToOrderEnabled(), 'nothing stored: on');
        $this->assertDatabaseMissing('settings', ['key' => 'made_to_order_enabled']);

        $this->offer(false);
        $this->assertFalse((new SiteSettings)->madeToOrderEnabled());
        $this->offer(true);
        $this->assertTrue((new SiteSettings)->madeToOrderEnabled());

        foreach ([[true, '1'], [1, '1'], ['1', '1'], [false, '0'], [0, '0'], ['0', '0'], [null, '0'], ['', '0']] as [$given, $stored]) {
            $this->assertSame($stored, SettingKey::MadeToOrderEnabled->normalize($given));
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Made to order is either offered or not.');
        SettingKey::MadeToOrderEnabled->normalize('yes');
    }

    // On, with a series on the site ----------------------------------------

    public function test_on_with_a_series_on_the_site_the_list_is_there_linked_and_listed(): void
    {
        $series = $this->publicSeries(['title' => 'Felted Animals']);

        $response = $this->get('/made-to-order')->assertOk();
        $props = $response->viewData('page')['props'];

        $this->assertSame('site/made-to-order', $response->viewData('page')['component']);
        $this->assertSame(['Felted Animals'], array_column($props['series'], 'title'));
        $this->assertArrayNotHasKey('elsewhere', $props, 'only an empty list says where else to go');
        $this->assertStringEndsWith('/made-to-order', $props['meta']['canonical']);
        $this->assertArrayNotHasKey('robots', $props['meta']);

        $this->assertContains('/made-to-order', $this->links()['nav']);
        $this->assertContains('/made-to-order', $this->links()['footer']);

        $sitemap = $this->sitemap();
        $this->assertStringContainsString('/made-to-order</loc>', $sitemap);
        $this->assertStringContainsString('/made-to-order/'.$series->slug.'</loc>', $sitemap);

        $this->get('/made-to-order/'.$series->slug)->assertOk();
    }

    // On, with nothing on the site -----------------------------------------

    public function test_on_with_no_series_on_the_site_the_list_says_so_and_is_neither_linked_nor_listed(): void
    {
        $empty = function (string $when): array {
            $response = $this->get('/made-to-order')->assertOk();
            $props = $response->viewData('page')['props'];

            $this->assertSame('site/made-to-order', $response->viewData('page')['component'], $when);
            $this->assertSame([], $props['series'], $when);
            $this->assertSame('Made to order · Cornelia Hull', $props['meta']['title'], $when);
            $this->assertSame(SearchEngines::NOINDEX, $props['meta']['robots'], $when);
            $this->assertArrayNotHasKey('canonical', $props['meta'], $when);
            $this->assertArrayNotHasKey('image', $props['meta'], $when);
            $this->assertNotContains('/made-to-order', array_column($props['site']['nav'], 'href'), $when);
            $this->assertNotContains('/made-to-order', array_column($props['site']['footer'], 'href'), $when);
            $this->assertStringNotContainsString('/made-to-order', $this->sitemap(), $when);

            return $props['elsewhere'];
        };

        // No series at all: the gallery is the one way on (Contact is not on the site yet).
        $this->assertSame([['label' => 'Go to the gallery', 'href' => '/gallery']], $empty('no series'));

        // A draft, one without a photograph that can be shown, one hidden and one in the trash are not on the site.
        $this->publicSeries(['title' => 'A Draft'], publish: false);
        $this->publicSeries(['title' => 'No Photograph Yet'], photos: 0);
        $this->publicSeries(['title' => 'Hidden'])->archive();
        $this->publicSeries(['title' => 'In The Trash'])->delete();
        $this->assertCount(1, $empty('none that is public'));

        // Contact, once it is on the site, is the way to ask her.
        Page::query()->where('slug', 'contact')->firstOrFail()->publish();
        $this->assertSame([
            ['label' => 'Go to the gallery', 'href' => '/gallery'],
            ['label' => 'Write to Cornelia', 'href' => '/contact'],
        ], $empty('Contact is on the site'));

        // Commissions, while requests are taken, is the nearer one.
        app(SiteSettings::class)->set(SettingKey::CommissionsEnabled, true);
        $this->assertSame([
            ['label' => 'Go to the gallery', 'href' => '/gallery'],
            ['label' => 'Ask for a commission', 'href' => '/commissions'],
        ], $empty('commission requests are taken'));
    }

    public function test_the_empty_list_is_there_with_the_shop_off_too(): void
    {
        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);

        $this->assertSame([], $this->propsOf('/made-to-order')['series']);
    }

    // Off -------------------------------------------------------------------

    public function test_off_none_of_it_is_on_the_site_whatever_is_published(): void
    {
        $direct = $this->publicSeries(['title' => 'Felted Animals']);
        $asked = $this->publicSeries(['title' => 'Farmyard Animals', 'order_mode' => SeriesOrderMode::ApprovedFirst]);
        $this->get('/made-to-order/'.$asked->slug.'/request')->assertOk();

        $this->offer(false);
        $missing = $this->get('/no-such-page')->assertNotFound();

        foreach (['/made-to-order', '/made-to-order/'.$direct->slug, '/made-to-order/'.$direct->slug.'?style=pig', '/made-to-order/'.$asked->slug, '/made-to-order/'.$asked->slug.'/request'] as $address) {
            $response = $this->get($address)->assertNotFound();

            $this->assertSame('site/not-found', $response->viewData('page')['component'], $address);
            $this->assertEquals($missing->viewData('page')['props'], $response->viewData('page')['props'], "{$address} answers as any address that does not exist");
        }

        $links = $this->links();
        $this->assertNotContains('/made-to-order', $links['nav']);
        $this->assertNotContains('/made-to-order', $links['footer']);
        $this->assertStringNotContainsString('/made-to-order', $this->sitemap());

        // Nothing can be asked for.
        $this->post('/made-to-order/'.$asked->slug.'/request', ['name' => 'Sam', 'email' => 'sam@example.test', 'message' => 'Two sheep, please.', 'quantity' => 1])->assertNotFound();
        $this->assertSame(0, PieceRequest::query()->count());

        // Turned on again, everything that was on the site is back, unchanged.
        $this->offer(true);
        $this->assertSame(['Felted Animals', 'Farmyard Animals'], array_column($this->propsOf('/made-to-order')['series'], 'title'));
        $this->assertContains('/made-to-order', $this->links()['nav']);
        $this->assertStringContainsString('/made-to-order/'.$direct->slug.'</loc>', $this->sitemap());
        $this->get('/made-to-order/'.$asked->slug.'/request')->assertOk();
        $this->assertTrue($direct->refresh()->isOnSite(), 'the setting changes no series');
    }

    public function test_off_with_nothing_on_the_site_the_list_is_not_found_rather_than_empty(): void
    {
        $this->offer(false);

        $response = $this->get('/made-to-order')->assertNotFound();
        $this->assertSame('site/not-found', $response->viewData('page')['component']);
    }

    public function test_off_nothing_from_a_series_can_be_put_in_a_cart_or_checked_out(): void
    {
        $series = $this->publicSeries(['title' => 'Felted Animals']);
        $this->addFromSeries($series)->assertSessionHasNoErrors();
        $this->assertNull($this->cartPage()['lines'][0]['problem'] ?? null);

        $this->offer(false);

        // "Add to cart" is refused as for a series that is not on the site.
        $this->addFromSeries($series)->assertNotFound();
        $this->assertCount(1, $this->cartPage()['lines']);

        // What was in the cart already is as a series taken off the site
        // is: not named, said to be unavailable, and not checked out.
        $line = $this->cartPage()['lines'][0];
        $this->assertSame(CartWords::unavailable(null), $line['problem']);
        $this->assertSame(CartWords::NOT_NAMED, $line['title']);
        $this->assertArrayNotHasKey('href', $line);
        $this->assertTrue($this->cartPage()['checkout']['blocked']);

        $start = $this->pressPay([LineRequest::fromSeries($series->id, null, 1, 8500)]);
        $this->assertSame(StartStatus::Changed, $start->status);
        $this->assertSame([ChangeKind::Unavailable], array_map(fn ($change) => $change->kind, $start->changes));
        $this->assertSame(0, Order::query()->count());

        // On again, the same cart is as it was.
        $this->offer(true);
        $this->assertNull($this->cartPage()['lines'][0]['problem'] ?? null);
        $this->assertSame(StartStatus::PayAt, $this->pressPay([LineRequest::fromSeries($series->id, null, 1, 8500)])->status);
    }

    public function test_off_a_line_already_in_a_cart_says_why_and_can_be_removed(): void
    {
        $series = $this->publicSeries(['title' => 'Felted Animals']);
        $this->addFromSeries($series)->assertSessionHasNoErrors();
        $this->offer(false);

        $line = $this->cartPage()['lines'][0];
        $this->assertSame('Something in your cart is no longer offered on the site, so it cannot be ordered. Please remove it to go on.', $line['problem']);
        $this->assertIsString($line['removeHref']);

        // Removed while off, as any line is: the cart is empty and nothing
        // else was touched.
        $this->delete($line['removeHref'])->assertRedirect('/cart');
        $this->assertSame([], $this->cartPage()['lines']);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_off_an_order_and_a_quote_that_exist_are_not_touched(): void
    {
        $series = $this->publicSeries(['title' => 'Felted Animals']);

        // An order whose payment page is open, from a series bought directly.
        $order = $this->orderAtThePaymentPage(LineRequest::fromSeries($series->id, null, 1, 8500));
        // A quote sent for a piece from a series she agrees first.
        $asked = $this->publicSeries(['title' => 'Farmyard Animals', 'order_mode' => SeriesOrderMode::ApprovedFirst]);
        $quote = $this->sentQuote($this->seriesRequest($asked));

        $this->offer(false);

        // The order's page is there, with its own copy of what was ordered.
        $item = $order->items()->sole();
        $this->assertSame(OrderItemKind::MadeToOrder, $item->kind);
        $this->assertSame('Felted Animals', $item->title);

        // The quote's page is there and is paid as before: from its own copy.
        $this->get($this->quotePage($quote))->assertOk();
        $paid = $this->payQuote($quote);
        $this->assertSame(PaymentState::Paid, $paid->payment_state);
        $this->assertSame($asked->id, $paid->items()->sole()->series_id);
    }

    // The studio ------------------------------------------------------------

    public function test_the_studio_works_on_series_while_it_is_off_and_says_that_it_is_off(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $series = $this->publicSeries(['title' => 'Felted Animals']);

        $this->get('/studio/made-to-order')->assertOk()->assertInertia(fn (Assert $page) => $page->where('offered', true));
        $this->get('/studio/made-to-order/'.$series->id.'/edit')->assertOk()->assertInertia(fn (Assert $page) => $page->where('publicHref', '/made-to-order/'.$series->slug));

        $this->offer(false);

        $this->get('/studio/made-to-order')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('offered', false)
            ->where('series.0.title', 'Felted Animals')
            ->where('series.0.onSite', true)
        );
        // Its editor opens; there is no page on the site to lead to.
        $this->get('/studio/made-to-order/'.$series->id.'/edit')->assertOk()->assertInertia(fn (Assert $page) => $page->where('publicHref', null));
        // A new one can still be started.
        $this->post('/studio/made-to-order', ['start_id' => '6f1f3a52-3f0b-4c61-9d0a-0f6f1f3a523f'])->assertRedirect();
        $this->assertSame(2, Series::query()->count());
    }

    public function test_site_settings_shows_it_saves_it_and_logs_the_change_by_name(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $save = fn (array $changes) => $this->from('/studio/site-settings')->put('/studio/site-settings', [
            'theme' => 'morning-mist', 'home_headline' => '', 'home_text' => '', 'contact_email' => '',
            ...$changes,
        ]);

        $this->get('/studio/site-settings')->assertOk()->assertInertia(fn (Assert $page) => $page->where('shop.madeToOrder', true));

        $save(['made_to_order_enabled' => false])->assertSessionHasNoErrors();
        $this->assertFalse((new SiteSettings)->madeToOrderEnabled());
        $this->assertSame('Made to order turned off', ActivityLogEntry::query()->latest('id')->firstOrFail()->summary);
        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page->where('shop.madeToOrder', false));

        // A save that leaves it out leaves it as it is, and the same again is no change.
        $before = ActivityLogEntry::query()->count();
        $save(['home_headline' => 'New words'])->assertSessionHasNoErrors();
        $save(['home_headline' => 'New words', 'made_to_order_enabled' => false])->assertSessionHasNoErrors();
        $this->assertFalse((new SiteSettings)->madeToOrderEnabled());
        $this->assertSame($before + 1, ActivityLogEntry::query()->count(), 'only the headline was logged');

        $save(['home_headline' => 'New words', 'made_to_order_enabled' => true])->assertSessionHasNoErrors();
        $this->assertTrue((new SiteSettings)->madeToOrderEnabled());
        $this->assertSame('Made to order turned on', ActivityLogEntry::query()->latest('id')->firstOrFail()->summary);

        // Neither on nor off is refused, and nothing changes.
        $save(['home_headline' => 'New words', 'made_to_order_enabled' => 'sometimes'])->assertSessionHasErrors(['made_to_order_enabled' => 'Made to order is either offered or not.']);
        $this->assertTrue((new SiteSettings)->madeToOrderEnabled());

        // An editor cannot change it.
        $this->actingAs(User::factory()->editor()->create());
        $save(['made_to_order_enabled' => false])->assertForbidden();
        $this->assertTrue((new SiteSettings)->madeToOrderEnabled());
    }
}
