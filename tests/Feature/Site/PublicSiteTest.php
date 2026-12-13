<?php

namespace Tests\Feature\Site;

use App\Enums\PhotoFace;
use App\Enums\SettingKey;
use App\Enums\SizesState;
use App\Enums\StudioPermission;
use App\Models\Artwork;
use App\Models\Page;
use App\Models\Subject;
use App\Models\User;
use App\Site\PublicCatalog;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Photos\AuthorsThumbnails;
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
    use AuthorsThumbnails;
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
            ->missing('featured.lead')
            ->where('featured.pieces.0.title', 'Newer')
            ->where('featured.pieces.1.title', 'Older')
        );

        $older->forceFill(['is_featured' => true])->saveQuietly();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('featured.pieces', 1)
            ->where('featured.pieces.0.title', 'Older')
            ->where('featured.pieces.0.href', '/artwork/'.$older->slug)
            // The picture shown large is the cover photograph, whole: its
            // largest public size (a 3000 by 2000 photograph's is 2400 by
            // 1600), never the photograph as she uploaded it.
            ->where('featured.pieces.0.picture.width', 2400)
            ->where('featured.pieces.0.picture.height', 1600)
            ->missing('featured.pieces.0.picture.authored')
        );
    }

    public function test_featured_pieces_are_in_the_default_order_and_at_most_the_limit(): void
    {
        $titles = [];

        // Two more than the home page offers, each first published later than the one before.
        for ($i = 1; $i <= PublicCatalog::FEATURED_LIMIT + 2; $i++) {
            $this->publicPiece(['title' => $titles[] = "Piece {$i}", 'is_featured' => true]);
        }

        $this->publicPiece(['title' => 'Not marked']);
        // Her own order comes before the order of publishing.
        Artwork::query()->where('title', 'Piece 1')->sole()->forceFill(['sort_order' => 1])->saveQuietly();

        $expected = ['Piece 1', ...array_slice(array_reverse(array_slice($titles, 1)), 0, PublicCatalog::FEATURED_LIMIT - 1)];

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('featured.pieces', PublicCatalog::FEATURED_LIMIT)
            ->where('featured.pieces', fn ($pieces): bool => collect($pieces)->pluck('title')->all() === $expected)
        );

        $catalog = app(PublicCatalog::class);
        $this->assertSame(PublicCatalog::FEATURED_LIMIT + 2, $catalog->featuredCount());
        // The same answer each time it is asked.
        $this->assertSame($catalog->featured()->modelKeys(), $catalog->featured()->modelKeys());
    }

    public function test_with_none_marked_the_newest_few_stand_in(): void
    {
        for ($i = 1; $i <= PublicCatalog::FEATURED_FALLBACK + 2; $i++) {
            $this->publicPiece(['title' => "Piece {$i}"]);
        }

        $newest = PublicCatalog::FEATURED_FALLBACK + 2;

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('featured.pieces', PublicCatalog::FEATURED_FALLBACK)
            ->where('featured.pieces.0.title', "Piece {$newest}")
        );
        $this->assertSame(0, app(PublicCatalog::class)->featuredCount());
    }

    public function test_marking_a_piece_as_featured_never_shows_one_that_is_not_public(): void
    {
        $shown = $this->publicPiece(['title' => 'On the site', 'is_featured' => true]);

        // A draft, with a photograph ready.
        $draft = Artwork::factory()->create(['title' => 'Draft', 'is_featured' => true, 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($draft);
        // Taken off the site again.
        $hidden = $this->publicPiece(['title' => 'Hidden', 'is_featured' => true]);
        $hidden->archive();
        // On the site, then put in the trash.
        $this->publicPiece(['title' => 'Trashed', 'is_featured' => true])->delete();
        // Published without a photograph that can be shown.
        $this->publicPiece(['title' => 'No photograph', 'is_featured' => true], photos: 0);

        // Marking it changed nothing else about any of them.
        $this->assertSame('draft', $draft->refresh()->status->value);
        $this->assertNull($draft->published_at);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('featured.pieces', 1)
            ->where('featured.pieces.0.slug', $shown->slug)
        );
        $this->assertSame(1, app(PublicCatalog::class)->featuredCount());

        // With the only public one unmarked, the others still do not appear:
        // the newest public piece stands in.
        $shown->forceFill(['is_featured' => false])->saveQuietly();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('featured.pieces', 1)
            ->where('featured.pieces.0.slug', $shown->slug)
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

    public function test_turn_it_over_needs_a_front_and_a_reverse_chosen_in_the_studio(): void
    {
        $piece = $this->publicPiece(['title' => 'Two sides'], photos: 2);
        $second = $piece->photographs()->where('label', 'View 2')->firstOrFail();
        $first = $piece->photographs()->whereKeyNot($second->id)->firstOrFail();
        $none = fn () => $this->get('/')->assertInertia(fn (Assert $page) => $page->where('turnItOver', null));
        $none();

        // Her labels do nothing (D-297): not "Reverse", and not "Front".
        $second->forceFill(['label' => 'Reverse'])->save();
        $none();

        // Nor does one side without the other.
        $second->forceFill(['face' => PhotoFace::Reverse])->save();
        $none();

        $first->forceFill(['face' => PhotoFace::Front])->save();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('turnItOver.title', 'Two sides')
            // The site's own names for the two faces, not her labels.
            ->where('turnItOver.front.label', 'Front')
            ->where('turnItOver.reverse.label', 'Reverse')
            ->where('turnItOver.href', '/artwork/'.$piece->slug)
        );

        // A side whose photograph cannot be shown yet is no side.
        $second->forceFill(['sizes' => null, 'sizes_state' => SizesState::Pending])->save();
        $none();
    }

    public function test_turn_it_over_shows_any_piece_with_both_sides_and_only_those(): void
    {
        $paired = [];

        foreach (['Heron', 'Fox', 'Owl'] as $title) {
            $piece = $this->publicPiece(['title' => $title], photos: 2);
            [$front, $reverse] = $piece->photographs()->orderBy('position')->get()->all();
            $front->forceFill(['face' => PhotoFace::Front])->save();
            $reverse->forceFill(['face' => PhotoFace::Reverse])->save();
            $paired[] = $title;
        }

        // Featured, and first in the list, but with one side only; and a
        // draft with both: neither is ever shown.
        $half = $this->publicPiece(['title' => 'Half', 'is_featured' => true, 'sort_order' => 1], photos: 2);
        $half->photographs()->orderBy('position')->firstOrFail()->forceFill(['face' => PhotoFace::Front])->save();
        $draft = Artwork::factory()->create(['title' => 'Draft', 'category_id' => $this->collection('stones')->id]);
        $this->photoOf($draft, attributes: ['face' => PhotoFace::Front]);
        $this->photoOf($draft, attributes: ['face' => PhotoFace::Reverse]);

        $this->assertSame(3, app(PublicCatalog::class)->turnItOverCount());

        $shown = [];

        for ($view = 0; $view < 40; $view++) {
            $shown[] = $this->get('/')->assertOk()->viewData('page')['props']['turnItOver']['title'];
        }

        // Only those three, and (40 views of 3) each of them at least once.
        $this->assertEqualsCanonicalizing($paired, array_values(array_unique($shown)));
    }

    public function test_a_side_left_out_of_the_pieces_photos_takes_the_piece_out_of_turn_it_over(): void
    {
        $piece = $this->publicPiece(['title' => 'Two sides'], photos: 3);
        [$front, $reverse] = $piece->photographs()->orderBy('position')->get()->all();
        $front->forceFill(['face' => PhotoFace::Front])->save();
        $reverse->forceFill(['face' => PhotoFace::Reverse])->save();
        $thumbnail = $this->thumbnailOf($piece, $reverse);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('turnItOver.title', 'Two sides'));
        $this->assertSame(1, app(PublicCatalog::class)->turnItOverCount());

        // "Thumbnail only" (D-224): the photograph is not among the
        // piece's photos, so it cannot be a side.
        $thumbnail->forceFill(['hides_source' => true])->save();

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('turnItOver', null));
        $this->assertSame(0, app(PublicCatalog::class)->turnItOverCount());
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
            ->where('filters.subjects.0', ['value' => 'all', 'label' => 'All', 'count' => 2, 'href' => '/gallery?collection=stones'])
            ->where('meta.title', 'Stones · Wildlife · Gallery · Cornelia Hull')
        );
    }

    public function test_unknown_filters_and_pages_are_not_found(): void
    {
        $this->publicPiece();

        // painted-objects exists but has no public piece: not shown to exist.
        foreach (['/gallery?collection=nope', '/gallery?subject=nope', '/gallery?collection=painted-objects', '/gallery?subject=landscapes', '/gallery?page=0', '/gallery?page=2', '/gallery?page=x', '/gallery?collection[]=stones'] as $address) {
            $this->get($address)->assertNotFound()->assertInertia(fn (Assert $page) => $page->component('site/not-found'));
        }
    }

    /**
     * A subject no public piece has (made for, or used only by, unpublished
     * work) answers as an unknown one, so its existence and name cannot be
     * confirmed by guessing its address (from the independent review).
     */
    public function test_a_subject_used_only_by_unpublished_pieces_is_not_revealed(): void
    {
        $this->publicPiece();
        $secret = Subject::query()->create(['name' => 'Secret Commission', 'sort_order' => 50]);
        $draft = Artwork::factory()->create(['category_id' => $this->collection('stones')->id]);
        $draft->subjects()->attach($secret->id);

        $known = $this->get('/gallery?subject='.$secret->slug);
        $unknown = $this->get('/gallery?subject=no-such-subject');

        $this->assertSame($unknown->getStatusCode(), $known->getStatusCode(), 'A subject with no public piece answers differently from one that does not exist.');
        $known->assertDontSee('Secret Commission');
    }

    public function test_subjects_and_collections_without_a_public_piece_are_never_listed_or_found(): void
    {
        $this->publicPiece(['title' => 'Stone heron'], 'stones', ['wildlife']);
        $draft = Artwork::factory()->create(['category_id' => $this->collection('painted-objects')->id]);
        $this->photoOf($draft);
        $draft->subjects()->attach($this->subject('landscapes')->id);
        $hidden = $this->publicPiece(['title' => 'Hidden hills'], 'paintings-and-drawings', ['whimsy']);
        $hidden->archive();

        $this->get('/gallery')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('filters.collections', [
                ['value' => 'all', 'label' => 'All', 'count' => 1, 'href' => '/gallery'],
                ['value' => 'stones', 'label' => 'Stones', 'count' => 1, 'href' => '/gallery?collection=stones'],
            ])
            ->where('filters.subjects', [
                ['value' => 'all', 'label' => 'All', 'count' => 1, 'href' => '/gallery'],
                ['value' => 'wildlife', 'label' => 'Wildlife', 'count' => 1, 'href' => '/gallery?subject=wildlife'],
            ])
        );

        foreach (['/gallery?collection=painted-objects', '/gallery?collection=paintings-and-drawings', '/gallery?subject=landscapes', '/gallery?subject=whimsy', '/gallery?collection=stones&subject=landscapes'] as $address) {
            $this->get($address)->assertNotFound();
        }
    }

    public function test_a_subject_in_the_trash_is_not_found_though_a_public_piece_still_has_it(): void
    {
        $piece = $this->publicPiece(['title' => 'Stone heron'], 'stones', ['wildlife']);
        $retired = Subject::query()->create(['name' => 'Retired Subject', 'sort_order' => 50]);
        $piece->subjects()->attach($retired->id);
        $retired->delete();

        $this->get('/gallery?subject='.$retired->slug)->assertNotFound()->assertDontSee('Retired Subject');
        $this->get('/gallery')->assertOk()->assertDontSee('Retired Subject');
        $this->get('/artwork/'.$piece->slug)->assertOk()->assertDontSee('Retired Subject');
    }

    /**
     * Once chosen, a collection or subject with public pieces stays shown,
     * with 0, when nothing matches the other filter too: it is listed under
     * "All" already, so nothing new is told.
     */
    public function test_a_public_subject_with_nothing_in_the_chosen_collection_is_shown_with_none(): void
    {
        $this->publicPiece(['title' => 'Stone heron'], 'stones', ['wildlife']);
        $this->publicPiece(['title' => 'Painted hills'], 'paintings-and-drawings', ['landscapes']);

        $this->get('/gallery?collection=stones&subject=landscapes')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('pieces', 0)
            ->where('pagination.total', 0)
            ->where('filters.chosen', ['Stones', 'Landscapes'])
            ->where('filters.subjects', [
                ['value' => 'all', 'label' => 'All', 'count' => 1, 'href' => '/gallery?collection=stones'],
                ['value' => 'landscapes', 'label' => 'Landscapes', 'count' => 0, 'href' => '/gallery?collection=stones&subject=landscapes'],
                ['value' => 'wildlife', 'label' => 'Wildlife', 'count' => 1, 'href' => '/gallery?collection=stones&subject=wildlife'],
            ])
            ->where('filters.collections', [
                ['value' => 'all', 'label' => 'All', 'count' => 1, 'href' => '/gallery?subject=landscapes'],
                ['value' => 'stones', 'label' => 'Stones', 'count' => 0, 'href' => '/gallery?collection=stones&subject=landscapes'],
                ['value' => 'paintings-and-drawings', 'label' => 'Paintings and drawings', 'count' => 1, 'href' => '/gallery?collection=paintings-and-drawings&subject=landscapes'],
            ])
        );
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

        $this->get('/gallery?theme=blue-hour')->assertInertia(fn (Assert $page) => $page
            ->where('pagination.nextHref', '/gallery?page=2&theme=blue-hour')
            ->where('filters.collections.1.href', '/gallery?collection=stones&theme=blue-hour')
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
            ->where('piece.original', ['state' => 'sold'])
            ->missing('piece.printFlag')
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

    public function test_a_sentence_kept_for_the_home_page_is_left_off_the_pieces_page(): void
    {
        // D-300: "Featured only" beside the sentence in the studio.
        $piece = $this->publicPiece([
            'title' => 'Heron',
            'summary' => 'A grey heron waits in the shallows.',
            'description' => '<p>The story of the heron.</p>',
            'is_featured' => true,
        ]);

        // As before while it is not ticked: under the title, and beside
        // the piece in the Featured part of the home page.
        $this->get('/artwork/'.$piece->slug)->assertInertia(fn (Assert $page) => $page
            ->where('piece.summary', 'A grey heron waits in the shallows.')
            ->where('meta.description', 'A grey heron waits in the shallows.')
        );
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('featured.pieces.0.summary', 'A grey heron waits in the shallows.')
        );

        $piece->forceFill(['summary_featured_only' => true])->saveQuietly();

        // Ticked: the piece's page does not show it, nor give it to search
        // engines as the page's description; the description stands in,
        // as it does for a piece with no sentence.
        $this->get('/artwork/'.$piece->slug)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->missing('piece.summary')
            ->where('meta.description', 'The story of the heron.')
        );
        $this->get('/artwork/'.$piece->slug)->assertDontSee('A grey heron waits in the shallows.');

        // The home page still shows it with the featured piece.
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('featured.pieces.0.title', 'Heron')
            ->where('featured.pieces.0.summary', 'A grey heron waits in the shallows.')
        );
    }

    public function test_related_pieces_are_the_ones_that_follow_in_the_gallerys_order_and_go_round_at_the_end(): void
    {
        // Seven stones in her order, A to G; one more in another collection
        // and one stone that is not public, neither of which is ever offered.
        $stones = [];

        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $place => $title) {
            $stones[$title] = $this->publicPiece(['title' => $title, 'sort_order' => $place + 1], 'stones');
        }

        $this->publicPiece(['title' => 'Elsewhere', 'sort_order' => 2], 'painted-objects');
        Artwork::factory()->create(['title' => 'Draft', 'sort_order' => 3, 'category_id' => $stones['A']->category_id]);

        $related = fn (string $title): array => array_column($this->get('/artwork/'.$stones[$title]->slug)->assertOk()->viewData('page')['props']['related']['pieces'], 'title');

        // The four after it, not the collection's first four.
        $this->assertSame(['B', 'C', 'D', 'E'], $related('A'));
        $this->assertSame(['D', 'E', 'F', 'G'], $related('C'));
        // Round to the start after the last; never the piece itself.
        $this->assertSame(['F', 'G', 'A', 'B'], $related('E'));
        $this->assertSame(['A', 'B', 'C', 'D'], $related('G'));
    }

    public function test_a_small_collection_offers_its_other_pieces_once_each(): void
    {
        $one = $this->publicPiece(['title' => 'One', 'sort_order' => 1], 'stones');
        $two = $this->publicPiece(['title' => 'Two', 'sort_order' => 2], 'stones');
        $this->publicPiece(['title' => 'Three', 'sort_order' => 3], 'stones');
        $alone = $this->publicPiece(['title' => 'Alone'], 'painted-objects');

        $related = fn (Artwork $piece): array => array_column($this->get('/artwork/'.$piece->slug)->assertOk()->viewData('page')['props']['related']['pieces'], 'title');

        $this->assertSame(['Two', 'Three'], $related($one));
        $this->assertSame(['Three', 'One'], $related($two));
        // The only piece of its collection is offered nothing.
        $this->assertSame([], $related($alone));
    }

    public function test_images_offer_their_sizes_and_are_never_described_larger_than_they_are(): void
    {
        $piece = Artwork::factory()->create(['category_id' => $this->collection('stones')->id, 'title' => 'Small']);
        $this->photoOf($piece, 300, 200, ['label' => 'Front', 'alt_text' => null]);
        $piece->publish();

        $this->get('/artwork/'.$piece->slug)->assertInertia(fn (Assert $page) => $page
            ->where('piece.views.0.width', 300)
            ->where('piece.views.0.height', 200)
            // Without a description the picture is named by the piece
            // alone: her working label is not put in its place (D-241).
            ->where('piece.views.0.alt', 'Small')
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

    public function test_published_pages_are_served_at_their_address_and_contact_has_its_form(): void
    {
        $contact = Page::query()->where('slug', 'contact')->firstOrFail();
        $contact->forceFill(['intro' => 'Say hello.', 'body' => '<p>Write to me at the studio.</p>', 'meta_description' => 'How to reach me'])->save();
        $contact->publish();

        $response = $this->get('/contact')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/contact')
            ->where('page.title', 'Contact')
            ->where('page.intro', 'Say hello.')
            ->where('meta.description', 'How to reach me')
            ->where('meta.title', 'Contact · Cornelia Hull')
            ->where('site.nav.2', ['label' => 'Contact', 'href' => '/contact'])
            ->where('form.action', '/contact')
            ->where('form.sent', false)
            ->where('asking', null)
        );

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

    public function test_unknown_addresses_get_the_themed_not_found_page(): void
    {
        $this->get('/no-such-thing')->assertNotFound()->assertInertia(fn (Assert $page) => $page
            ->component('site/not-found')
            ->where('meta.title', 'Not found · Cornelia Hull')
            ->has('site.nav')
        );
        $this->get('/no-such-thing?theme=blue-hour')->assertNotFound()->assertInertia(fn (Assert $page) => $page->where('theme.slug', 'blue-hour'));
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
            $response = $this->actingAs($owner)->get($address)->assertInertia(fn (Assert $page) => $page
                // Nobody, and nothing of the studio: no role, no permissions.
                ->where('auth', ['user' => null])
            );

            foreach (StudioPermission::cases() as $permission) {
                $this->assertStringNotContainsString('"'.$permission->key().'"', (string) $response->getContent(), "{$address} names the studio's permission {$permission->key()}");
            }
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
