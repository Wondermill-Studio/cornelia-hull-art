<?php

namespace Tests\Feature\Studio;

use App\Enums\ActivityAction;
use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Http\Controllers\Studio\ArtworkController;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\User;
use App\Site\PublicCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * The Artwork list (search, filters, Trash, pages of thirty, covers) and
 * the wizard's beginning: opening "Add a piece" makes nothing; the first
 * step forward makes one untitled draft.
 */
class ArtworkScreensTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
    }

    public function test_the_list_shows_collection_availability_price_and_cover_never_the_private_note(): void
    {
        $stones = Category::factory()->create(['name' => 'Stones', 'singular' => 'Stone']);
        $piece = Artwork::factory()->create([
            'title' => 'Sleeping fox', 'category_id' => $stones->id,
            'availability' => Availability::Available, 'price_cents' => 12000, 'private_note' => 'Secret',
        ]);
        $photo = $this->upload($this->editor, $piece);
        Artwork::factory()->create(['title' => 'Not for sale', 'availability' => Availability::NotForSale, 'price_cents' => null]);

        $response = $this->actingAs($this->editor)->get('/studio/artwork?search=fox');
        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('studio/artwork/index')
            ->has('pieces', 1)
            ->where('pieces.0.title', 'Sleeping fox')
            ->where('pieces.0.collection', 'Stone')
            ->where('pieces.0.availability', 'Available')
            ->where('pieces.0.price', '$120')
            ->where('pieces.0.cover.url', route('studio.artwork.photos.size', ['artwork' => $piece->id, ...$photo->refresh()->sizeRouteParameters('thumbnail')]))
            ->where('pieces.0.cover.width', fn ($width) => $width > 0)
            ->where('pieces.0.trashed', false)
            ->where('filters', ['state' => 'all', 'collection' => null, 'subject' => null, 'purchase' => 'all', 'search' => 'fox'])
            // Counted within the search, as the list is.
            ->where('counts.all', 1));

        $this->assertStringNotContainsString('Secret', (string) $response->getContent());

        $this->get('/studio/artwork?search=sale')->assertInertia(fn (Assert $page) => $page
            ->where('pieces.0.availability', null)
            ->where('pieces.0.price', null)
            ->where('pieces.0.cover', null));
    }

    public function test_the_search_treats_its_words_literally(): void
    {
        Artwork::factory()->create(['title' => '100% fox']);
        Artwork::factory()->create(['title' => 'Badger']);

        $this->actingAs($this->editor)->get('/studio/artwork?search=%25')
            ->assertInertia(fn (Assert $page) => $page->has('pieces', 1)->where('pieces.0.title', '100% fox'));
        $this->get('/studio/artwork?search=_')
            ->assertInertia(fn (Assert $page) => $page->has('pieces', 0));
    }

    public function test_the_list_is_filtered_by_state_and_the_trash_is_its_own_filter(): void
    {
        $draft = Artwork::factory()->create(['title' => 'Draft one']);
        $published = Artwork::factory()->published()->create(['title' => 'On the site one']);
        $hidden = Artwork::factory()->archived()->create(['title' => 'Hidden one']);
        $trashed = Artwork::factory()->published()->create(['title' => 'Trashed one']);
        $trashed->delete();

        $this->actingAs($this->editor);

        foreach (['draft' => $draft, 'published' => $published, 'archived' => $hidden] as $state => $piece) {
            $this->get("/studio/artwork?state={$state}")->assertInertia(fn (Assert $page) => $page
                ->has('pieces', 1)
                ->where('pieces.0.id', $piece->id)
                ->where('filters.state', $state));
        }

        $this->get('/studio/artwork?state=trash')->assertInertia(fn (Assert $page) => $page
            ->has('pieces', 1)
            ->where('pieces.0.id', $trashed->id)
            ->where('pieces.0.trashed', true)
            ->where('pieces.0.status', 'published')
            ->where('pieces.0.trashedAgo', fn ($ago) => is_string($ago))
            ->where('counts', ['all' => 3, 'draft' => 1, 'published' => 1, 'archived' => 1, 'trash' => 1]));

        $this->get('/studio/artwork?state=nonsense')->assertInertia(fn (Assert $page) => $page
            ->where('filters.state', 'all')
            ->has('pieces', 3));
    }

    public function test_the_list_comes_in_pages_of_thirty(): void
    {
        Artwork::factory()->count(ArtworkController::PER_PAGE + 5)->create();

        $this->actingAs($this->editor)->get('/studio/artwork?state=draft')->assertInertia(fn (Assert $page) => $page
            ->has('pieces', ArtworkController::PER_PAGE)
            ->where('paging.total', ArtworkController::PER_PAGE + 5)
            ->where('paging.lastPage', 2)
            ->where('paging.nextUrl', url('/studio/artwork?state=draft&page=2')));

        $this->get('/studio/artwork?state=draft&page=2')->assertInertia(fn (Assert $page) => $page
            ->has('pieces', 5)
            ->where('paging.previousUrl', url('/studio/artwork?state=draft&page=1')));
    }

    public function test_opening_add_a_piece_makes_nothing_and_the_first_step_forward_makes_one_draft(): void
    {
        $this->actingAs($this->editor)->get('/studio/artwork/add')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('studio/artwork/wizard')
            ->where('piece', null)
            ->where('step', 'photos')
            ->has('options.categories')
            ->has('limits'));
        $this->assertSame(0, Artwork::withTrashed()->count());

        $response = $this->post('/studio/artwork', ['step' => 'about']);
        $piece = Artwork::query()->sole();
        $response->assertRedirect("/studio/artwork/{$piece->id}/add?step=about");
        $this->assertSame('', $piece->title);
        $this->assertSame(ListingStatus::Draft, $piece->status);
        $this->assertSame(1, DB::table('activity_log')->where('action', ActivityAction::Created->value)->count());

        $this->get("/studio/artwork/{$piece->id}/add?step=selling")->assertInertia(fn (Assert $page) => $page
            ->component('studio/artwork/wizard')
            ->where('piece.id', $piece->id)
            ->where('step', 'selling'));

        $this->get("/studio/artwork/{$piece->id}/add?step=nowhere")->assertInertia(fn (Assert $page) => $page->where('step', 'photos'));
    }

    public function test_featured_on_homepage_is_said_in_the_list_and_counted_for_the_editor_only_when_public(): void
    {
        // Marked, but a draft: the list says so, and the home page does not count it.
        $piece = Artwork::factory()->create(['title' => 'Sleeping fox', 'is_featured' => true]);
        Artwork::factory()->create(['title' => 'Plain']);

        $this->actingAs($this->editor)->get('/studio/artwork?search=fox')->assertInertia(fn (Assert $page) => $page
            ->where('pieces.0.featured', true));
        $this->get('/studio/artwork?search=plain')->assertInertia(fn (Assert $page) => $page
            ->where('pieces.0.featured', false));

        $this->get("/studio/artwork/{$piece->id}/edit")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('options.featured.limit', PublicCatalog::FEATURED_LIMIT)
            ->where('options.featured.count', 0));
        $this->assertSame(ListingStatus::Draft, $piece->refresh()->status);
    }

    /**
     * A double click on the wizard's first step, or the same request sent
     * again after its answer was lost, opens the draft the first one made
     * (independent review of 7773a05).
     */
    public function test_the_same_first_step_sent_twice_makes_one_draft(): void
    {
        $startId = '3f2a9c1e-7b4d-4e8a-9c11-5d6e7f8a9b0c';

        $first = $this->actingAs($this->editor)->post('/studio/artwork', ['step' => 'photos', 'start_id' => $startId]);
        $second = $this->post('/studio/artwork', ['step' => 'photos', 'start_id' => strtoupper($startId)]);

        $piece = Artwork::query()->sole();
        $first->assertRedirect("/studio/artwork/{$piece->id}/add?step=photos");
        $second->assertRedirect("/studio/artwork/{$piece->id}/add?step=photos");
        $this->assertSame(1, DB::table('activity_log')->where('action', ActivityAction::Created->value)->count());

        // Another start is another piece.
        $this->post('/studio/artwork', ['step' => 'photos', 'start_id' => '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d']);
        $this->post('/studio/artwork', ['step' => 'photos']);
        $this->assertSame(3, Artwork::query()->count());
    }

    public function test_the_wizard_sends_a_piece_on_the_site_to_the_editor(): void
    {
        $piece = Artwork::factory()->published()->create();

        $this->actingAs($this->editor)->get("/studio/artwork/{$piece->id}/add")
            ->assertRedirect("/studio/artwork/{$piece->id}/edit");
    }

    public function test_home_leads_to_the_wizard_and_to_each_draft(): void
    {
        $draft = Artwork::factory()->create(['title' => 'Unfinished']);

        $this->actingAs($this->editor)->get('/studio')->assertInertia(fn (Assert $page) => $page
            ->where('drafts.recent.0.id', $draft->id));

        // The addresses Home uses answer.
        $this->get('/studio/artwork/add')->assertOk();
        $this->get("/studio/artwork/{$draft->id}/edit")->assertOk();
    }
}
