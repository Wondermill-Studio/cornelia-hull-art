<?php

namespace Tests\Feature\Site;

use App\Enums\SettingKey;
use App\Models\Artwork;
use App\Models\Page;
use App\Models\User;
use App\Site\PublicCatalog;
use App\Site\ReservedPaths;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * The public pages' behaviour (Phase 4 plan, sections 2 and 6): what each
 * page shows, in what order and with what counts, the gallery's filters and
 * pages, the addresses of her pages, titles and descriptions, and what is
 * shared with every page.
 */
class PublicSiteTest extends TestCase
{
    use MakesPublicPieces;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCatalog();
    }

    // Home ------------------------------------------------------------------

    public function test_an_empty_site_shows_the_hero_only(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('site/home')
                ->where('hero.galleryHref', '/gallery')
                ->has('hero.headline')
                ->where('featured', null)
                ->where('collections', [])
                ->where('turnItOver', null)
                ->where('about', null)
                ->where('meta.title', 'Cornelia Hull')
                ->has('meta.description')
                ->where('site.nav', [['label' => 'Home', 'href' => '/'], ['label' => 'Gallery', 'href' => '/gallery']])
            );
    }

    public function test_featured_pieces_are_the_marked_ones_or_else_the_newest(): void
    {
        $older = $this->publicPiece(['title' => 'Older']);
        $newer = $this->publicPiece(['title' => 'Newer']);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('featured.lead.title', 'Newer')
            ->where('featured.pieces.1.title', 'Older')
        );

        $older->forceFill(['is_featured' => true])->saveQuietly();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('featured.pieces', 1)
            ->where('featured.lead.title', 'Older')
        );
    }

    public function test_collections_show_their_public_counts_and_leave_out_empty_ones(): void
    {
        $this->publicPiece(collection: 'stones');
        $this->publicPiece(collection: 'stones');
        $this->publicPiece(collection: 'paintings-and-drawings');
        Artwork::factory()->create(['category_id' => $this->collection('painted-objects')->id]);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('collections', 2)
            ->where('collections.0.name', 'Stones')
            ->where('collections.0.count', 2)
            ->where('collections.0.href', '/gallery?collection=stones')
            ->where('collections.0.image.alt', '')
            ->where('collections.1.count', 1)
        );
    }

    public function test_turn_it_over_needs_a_photograph_labelled_reverse(): void
    {
        $piece = $this->publicPiece(['title' => 'Two sides'], photos: 2);
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('turnItOver', null));

        $piece->photographs()->where('label', 'View 2')->update(['label' => ' reverse ']);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('turnItOver.title', 'Two sides')
            ->where('turnItOver.front.label', 'Front')
            ->where('turnItOver.href', '/artwork/'.$piece->slug)
        );
    }

    public function test_the_about_teaser_appears_once_the_page_is_published_with_words(): void
    {
        $about = Page::query()->where('slug', 'about')->firstOrFail();
        $about->forceFill(['intro' => 'I paint what I find.', 'body' => '<p>First <strong>paragraph</strong>.</p><p>Second.</p>'])->save();
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('about', null));

        $about->publish();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('about.quote', 'I paint what I find.')
            ->where('about.text', 'First paragraph .')
            ->where('about.href', '/about')
            ->missing('about.contactHref')
            ->where('site.nav.2', ['label' => 'About', 'href' => '/about'])
        );
    }

    public function test_the_home_text_setting_becomes_the_description(): void
    {
        app(SiteSettings::class)->set(SettingKey::HomeText, 'Painted stones from the shore.');

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('hero.text', 'Painted stones from the shore.')
            ->where('meta.description', 'Painted stones from the shore.')
        );
        $html = (string) $this->get('/')->getContent();
        $this->assertStringContainsString('<meta name="description" content="Painted stones from the shore."', $html);
        $this->assertMatchesRegularExpression('#<title[^>]*>Cornelia Hull</title>#', $html);
    }

    // Gallery ---------------------------------------------------------------

    public function test_the_gallery_lists_public_pieces_in_the_default_order(): void
    {
        $first = $this->publicPiece(['title' => 'Published first']);
        $second = $this->publicPiece(['title' => 'Published second']);
        $curated = $this->publicPiece(['title' => 'Placed first']);
        $curated->forceFill(['sort_order' => 1])->saveQuietly();

        $this->get('/gallery')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/gallery')
            ->where('pieces.0.title', 'Placed first')
            ->where('pieces.1.title', 'Published second')
            ->where('pieces.2.title', 'Published first')
            ->where('pieces.0.href', '/artwork/'.$curated->slug)
            ->where('pagination', ['page' => 1, 'perPage' => PublicCatalog::PER_PAGE, 'total' => 3, 'nextHref' => null, 'previousHref' => null])
            ->where('meta.title', 'Gallery · Cornelia Hull')
        );

        $this->assertNotNull($first->slug);
        $this->assertNotNull($second->slug);
    }

    public function test_filters_narrow_the_gallery_and_their_counts_are_faceted(): void
    {
        $this->publicPiece(['title' => 'Stone heron'], 'stones', ['wildlife']);
        $this->publicPiece(['title' => 'Stone hills'], 'stones', ['landscapes']);
        $this->publicPiece(['title' => 'Painted fox'], 'paintings-and-drawings', ['wildlife']);

        $this->get('/gallery?collection=stones&subject=wildlife')->assertInertia(fn (Assert $page) => $page
            ->has('pieces', 1)
            ->where('pieces.0.title', 'Stone heron')
            ->where('filters.collection', 'stones')
            ->where('filters.subject', 'wildlife')
            ->where('filters.chosen', ['Stones', 'Wildlife'])
            // Collections are counted within the chosen subject.
            ->where('filters.collections.0', ['value' => 'all', 'label' => 'All', 'count' => 2, 'href' => '/gallery?subject=wildlife'])
            ->where('filters.collections.1', ['value' => 'stones', 'label' => 'Stones', 'count' => 1, 'href' => '/gallery?collection=stones&subject=wildlife'])
            ->where('filters.collections.2.value', 'paintings-and-drawings')
            ->has('filters.collections', 3)
            // Subjects are counted within the chosen collection.
            ->where('filters.subjects.0', ['value' => 'all', 'label' => 'All subjects', 'count' => 2, 'href' => '/gallery?collection=stones'])
            ->where('meta.title', 'Stones · Wildlife · Gallery · Cornelia Hull')
        );
    }

    public function test_unknown_filters_and_pages_are_not_found(): void
    {
        $this->publicPiece();

        foreach (['/gallery?collection=nope', '/gallery?subject=nope', '/gallery?page=0', '/gallery?page=2', '/gallery?page=x', '/gallery?collection[]=stones'] as $address) {
            $this->get($address)->assertNotFound()->assertInertia(fn (Assert $page) => $page->component('site/not-found'));
        }

        $this->get('/gallery?collection=painted-objects')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('pieces', 0)->where('pagination.total', 0));
    }

    public function test_a_hundred_and_fifty_pieces_are_paged_without_gaps_or_repeats(): void
    {
        for ($i = 1; $i <= 150; $i++) {
            // The factory's made-up titles run out of unique words.
            fake()->unique(true);
            $this->publicPiece(['title' => sprintf('Piece %03d', $i)], $i % 3 === 0 ? 'painted-objects' : 'stones');
        }

        $seen = [];
        $address = '/gallery';
        $pages = 0;

        while ($address !== null) {
            $pages++;
            $props = $this->get($address)->assertOk()->viewData('page')['props'];
            $this->assertSame(150, $props['pagination']['total']);
            $this->assertLessThanOrEqual(PublicCatalog::PER_PAGE, count($props['pieces']));
            array_push($seen, ...array_column($props['pieces'], 'slug'));
            $address = $props['pagination']['nextHref'];
        }

        $this->assertSame((int) ceil(150 / PublicCatalog::PER_PAGE), $pages);
        $this->assertCount(150, $seen);
        $this->assertCount(150, array_unique($seen));
        $this->assertSame('/gallery?page=6', $this->get('/gallery?page=7')->viewData('page')['props']['pagination']['previousHref']);
    }

    public function test_more_pieces_arrive_as_a_merge_on_a_partial_reload(): void
    {
        for ($i = 1; $i <= PublicCatalog::PER_PAGE + 2; $i++) {
            $this->publicPiece();
        }

        $version = $this->get('/gallery')->viewData('page')['version'];

        $this->get('/gallery?page=2', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'site/gallery',
            'X-Inertia-Partial-Data' => 'pieces,pagination',
        ])->assertOk()
            ->assertJsonCount(2, 'props.pieces')
            ->assertJsonPath('props.pagination.page', 2)
            ->assertJsonMissingPath('props.filters')
            ->assertJsonPath('mergeProps', ['pieces'])
            ->assertJsonPath('matchPropsOn', ['pieces.slug']);
    }

    public function test_a_theme_preview_is_kept_in_the_gallery_links(): void
    {
        for ($i = 1; $i <= PublicCatalog::PER_PAGE + 1; $i++) {
            $this->publicPiece(subjects: ['wildlife']);
        }

        $this->get('/gallery?theme=alpine-dusk')->assertInertia(fn (Assert $page) => $page
            ->where('pagination.nextHref', '/gallery?page=2&theme=alpine-dusk')
            ->where('filters.collections.1.href', '/gallery?collection=stones&theme=alpine-dusk')
        );
        // An unknown theme is not carried along.
        $this->get('/gallery?theme=nope')->assertInertia(fn (Assert $page) => $page->where('pagination.nextHref', '/gallery?page=2'));
    }

    // Artwork ---------------------------------------------------------------

    public function test_the_artwork_page_shows_known_details_only_and_related_pieces(): void
    {
        $piece = $this->publicPiece(['title' => 'Heron', 'medium' => 'Acrylic', 'year' => null, 'support' => '  ', 'dimensions' => null, 'availability' => 'sold', 'price_cents' => 9000], 'stones', ['wildlife'], photos: 2);
        $this->publicPiece(['title' => 'Neighbour'], 'stones');
        $this->publicPiece(['title' => 'Elsewhere'], 'painted-objects');

        $this->get('/artwork/'.$piece->slug)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/artwork')
            ->where('piece.title', 'Heron')
            ->where('piece.medium', 'Acrylic')
            ->missing('piece.year')
            ->missing('piece.support')
            ->missing('piece.dimensions')
            ->missing('piece.price')
            ->where('piece.availability', 'Sold')
            ->where('piece.status', 'sold')
            ->has('piece.views', 2)
            ->where('piece.collection', ['label' => 'Stones', 'href' => '/gallery?collection=stones'])
            ->where('piece.subjects', [['label' => 'Wildlife', 'href' => '/gallery?subject=wildlife']])
            ->where('related.title', 'More from Stones')
            ->has('related.pieces', 1)
            ->where('related.pieces.0.title', 'Neighbour')
            ->where('breadcrumbs', [['label' => 'Gallery', 'href' => '/gallery'], ['label' => 'Stones', 'href' => '/gallery?collection=stones']])
            ->where('meta.title', 'Heron · Cornelia Hull')
        );
    }

    public function test_images_offer_their_sizes_and_are_never_described_larger_than_they_are(): void
    {
        $piece = Artwork::factory()->create(['category_id' => $this->collection('stones')->id, 'title' => 'Small']);
        $this->photoOf($piece, 300, 200, ['label' => 'Front', 'alt_text' => null]);
        $piece->publish();

        $this->get('/artwork/'.$piece->slug)->assertInertia(fn (Assert $page) => $page
            ->where('piece.views.0.width', 300)
            ->where('piece.views.0.height', 200)
            ->where('piece.views.0.alt', 'Small, Front')
            // All three sizes are the photograph itself: offered once.
            ->where('piece.views.0.srcSet', fn (string $set) => substr_count($set, ' 300w') === 1 && ! str_contains($set, ','))
        );

        $large = $this->publicPiece(['title' => 'Large']);
        $this->get('/artwork/'.$large->slug)->assertInertia(fn (Assert $page) => $page
            ->where('piece.views.0.width', 2400)
            ->where('piece.views.0.height', 1600)
            ->where('piece.views.0.srcSet', fn (string $set) => str_contains($set, ' 480w') && str_contains($set, ' 1200w') && str_contains($set, ' 2400w'))
            ->where('piece.views.0.fullSrc', fn (string $src) => str_ends_with($src, '/full.webp'))
        );
    }

    // Pages and addresses ---------------------------------------------------

    public function test_published_pages_are_served_at_their_address_and_contact_has_no_form(): void
    {
        $contact = Page::query()->where('slug', 'contact')->firstOrFail();
        $contact->forceFill(['intro' => 'Say hello.', 'body' => '<p>Write to me at the studio.</p>', 'meta_description' => 'How to reach me'])->save();
        $contact->publish();

        $response = $this->get('/contact')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/page')
            ->where('page.title', 'Contact')
            ->where('page.intro', 'Say hello.')
            ->where('meta.description', 'How to reach me')
            ->where('meta.title', 'Contact · Cornelia Hull')
            ->where('site.nav.2', ['label' => 'Contact', 'href' => '/contact'])
        );
        $this->assertStringNotContainsString('<form', (string) $response->getContent());

        $this->get('/Contact')->assertNotFound();
        $this->get('/contact/more')->assertNotFound();
    }

    public function test_a_page_can_never_take_a_reserved_address(): void
    {
        foreach (['gallery', 'artwork', 'studio', 'login', 'storage', 'uploads', 'styleguide'] as $slug) {
            $page = Page::factory()->published()->create(['title' => 'Squatter '.$slug]);
            $page->forceFill(['slug' => $slug])->saveQuietly();
        }

        $this->get('/gallery')->assertInertia(fn (Assert $page) => $page->component('site/gallery'));
        $this->get('/artwork')->assertNotFound()->assertDontSee('Squatter');
        $this->get('/storage')->assertNotFound()->assertDontSee('Squatter');
        $this->get('/uploads')->assertNotFound()->assertDontSee('Squatter');
        $this->get('/studio')->assertRedirect();
        $this->get('/login')->assertOk()->assertDontSee('Squatter');
        $this->get('/styleguide')->assertOk()->assertDontSee('Squatter');
    }

    public function test_every_route_of_the_application_is_reserved_from_pages(): void
    {
        $unreserved = [];

        /** @var RouteDefinition $route */
        foreach (Route::getRoutes() as $route) {
            if ($route->isFallback || ! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $first = explode('/', trim($route->uri(), '/'))[0];

            if ($first !== '' && ! ReservedPaths::isReserved($first)) {
                $unreserved[] = $route->uri();
            }
        }

        $this->assertSame([], $unreserved, 'Add the first part of these routes to App\Site\ReservedPaths.');
    }

    public function test_unknown_addresses_get_the_themed_not_found_page(): void
    {
        $this->get('/no-such-thing')->assertNotFound()->assertInertia(fn (Assert $page) => $page
            ->component('site/not-found')
            ->where('meta.title', 'Not found · Cornelia Hull')
            ->has('site.nav')
        );
        $this->get('/no-such-thing?theme=alpine-dusk')->assertNotFound()->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'alpine-dusk'));
        // Files and JSON keep the plain answer.
        $file = $this->get('/storage/photos/nothing/full.webp');
        $this->assertContains($file->getStatusCode(), [403, 404]);
        $file->assertDontSee('data-page', false);
        $this->getJson('/no-such-thing')->assertNotFound()->assertJsonMissingPath('component');
    }

    public function test_other_methods_keep_their_answers_beside_the_fallback(): void
    {
        // An address no route has: not found, whatever the method.
        $this->post('/no-such-thing')->assertNotFound();
        $this->delete('/about')->assertNotFound();
        // A real address asked with the wrong method: still 405.
        $this->post('/gallery')->assertMethodNotAllowed();
    }

    // Shared with every page ------------------------------------------------

    public function test_public_pages_share_nothing_about_who_is_signed_in(): void
    {
        $owner = User::factory()->owner()->create();
        $this->publicPiece();

        foreach (['/', '/gallery', '/no-such-thing'] as $address) {
            $this->actingAs($owner)->get($address)->assertInertia(fn (Assert $page) => $page
                ->where('auth.user', null)
                ->where('auth.role', null)
                ->where('auth.permissions.useStudio', false)
            );
        }

        // The studio still knows her.
        $this->actingAs($owner)->get('/studio')->assertInertia(fn (Assert $page) => $page->where('auth.user.id', $owner->id));
    }

    public function test_a_sign_in_link_is_never_offered(): void
    {
        $this->publicPiece();

        foreach (['/', '/gallery', '/no-such-thing'] as $address) {
            $this->get($address)->assertDontSee('/login', false)->assertDontSee('\/login', false);
        }
    }
}
