<?php

namespace Tests\Feature\Studio;

use App\Enums\ActivityAction;
use App\Http\Middleware\ConfirmSubmissions;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\User;
use App\Saving\ArtworkForm;
use App\Site\PublicCatalog;
use Database\Seeders\CategorySeeder;
use Database\Seeders\SubjectSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * The gallery's collections inside Site settings, managed as subjects are
 * (SubjectsTest): add, rename, move, remove and restore, the stable address,
 * duplicates, the piece counts, and that nothing is ever deleted for good
 * (D-064). And what becomes of the pieces of a removed collection: they keep
 * it, stay where they were, and are back in it when it is restored.
 */
class CollectionsTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private const BASE = '/studio/site-settings/collections';

    private User $administrator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->seed(CategorySeeder::class);
        $this->administrator = User::factory()->administrator()->create();
        $this->actingAs($this->administrator);
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        return Category::query()->inOrder()->pluck('name')->all();
    }

    private function collection(string $name): Category
    {
        return Category::withTrashed()->where('name', $name)->firstOrFail();
    }

    /**
     * A piece on the site, in the collection, with a photograph visitors can see.
     */
    private function publicPiece(Category $collection, string $title): Artwork
    {
        $piece = Artwork::factory()->create(['title' => $title, 'category_id' => $collection->id]);
        $this->upload($this->administrator, $piece)->forceFill(['alt_text' => 'A painted stone'])->save();
        // Uploading goes outside the session; back to it.
        $this->actingAs($this->administrator);

        return $piece->refresh()->publish();
    }

    public function test_the_screen_lists_the_collections_in_order_with_how_many_pieces_are_in_each(): void
    {
        $stones = $this->collection('Stones');
        Artwork::factory()->count(2)->create(['category_id' => $stones->id]);
        // A piece in the trash is not counted.
        Artwork::factory()->trashed()->create(['category_id' => $stones->id]);

        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page
            ->where('collections.0', ['id' => $stones->id, 'name' => 'Stones', 'singular' => 'Stone', 'pieces' => 2, 'onHomePage' => true, 'cover' => null, 'asleep' => null])
            ->where('collections.1.name', 'Painted objects')
            ->where('collections.1.pieces', 0)
            ->where('collections.2.name', 'Paintings and drawings')
            ->has('collections', 3)
            ->has('removedCollections', 0)
            ->where('limits.collectionName', 60)
        );
    }

    public function test_adding_puts_the_collection_last_with_an_address_and_logs_it(): void
    {
        $this->post(self::BASE, ['name' => '  Painted   furniture ', 'singular' => ' Piece of  furniture '])->assertRedirect();

        $this->assertSame(['Stones', 'Painted objects', 'Paintings and drawings', 'Painted furniture'], $this->names());
        $added = $this->collection('Painted furniture');
        $this->assertSame(['painted-furniture', 'Piece of furniture'], [$added->slug, $added->singular]);

        $entry = ActivityLogEntry::query()->sole();
        $this->assertSame(ActivityAction::SettingsChanged, $entry->action);
        $this->assertSame('Category', $entry->subject_type);
        $this->assertSame('Collections: added “Painted furniture”', $entry->summary);
    }

    public function test_the_word_for_one_piece_may_be_left_out_and_is_then_the_name(): void
    {
        $this->post(self::BASE, ['name' => 'Murals'])->assertSessionHasNoErrors();
        $this->post(self::BASE, ['name' => 'Cards', 'singular' => '  '])->assertSessionHasNoErrors();

        $this->assertSame('Murals', $this->collection('Murals')->singular);
        $this->assertSame('Cards', $this->collection('Cards')->singular);
    }

    public function test_a_new_collection_goes_after_removed_ones_too(): void
    {
        $this->delete(self::BASE.'/'.$this->collection('Paintings and drawings')->id);
        $this->post(self::BASE, ['name' => 'Murals']);
        $this->post(self::BASE.'/'.$this->collection('Paintings and drawings')->id.'/restore');

        $this->assertSame(['Stones', 'Painted objects', 'Paintings and drawings', 'Murals'], $this->names());
    }

    public function test_renaming_changes_the_name_and_the_word_for_one_piece_and_never_the_address(): void
    {
        $collection = $this->collection('Stones');

        $this->put(self::BASE.'/'.$collection->id, ['name' => 'Painted rocks', 'singular' => 'Painted rock'])->assertRedirect();

        $collection->refresh();
        $this->assertSame(['Painted rocks', 'Painted rock', 'stones'], [$collection->name, $collection->singular, $collection->slug]);
        $this->assertSame('Collections: renamed “Stones” to “Painted rocks”', ActivityLogEntry::query()->sole()->summary);

        // Only the word for one piece.
        $this->put(self::BASE.'/'.$collection->id, ['name' => 'Painted rocks', 'singular' => 'Rock'])->assertSessionHasNoErrors();
        $this->assertSame('Rock', $collection->refresh()->singular);
        $this->assertSame('Collections: one piece of “Painted rocks” is now called “Rock”', ActivityLogEntry::query()->latest('id')->firstOrFail()->summary);

        // The same again: nothing changes and nothing is logged.
        $this->put(self::BASE.'/'.$collection->id, ['name' => ' Painted rocks ', 'singular' => 'Rock'])->assertSessionHasNoErrors();
        $this->assertSame(2, ActivityLogEntry::query()->count());
    }

    public function test_a_name_in_use_is_refused_whatever_its_case_or_spacing(): void
    {
        foreach (['stones', ' STONES ', 'Painted   objects'] as $name) {
            $this->post(self::BASE, ['name' => $name])->assertSessionHasErrors('name');
        }

        $this->post(self::BASE, ['name' => 'stones'])
            ->assertSessionHasErrors(['name' => 'You already have a collection called “Stones”.']);
        $this->put(self::BASE.'/'.$this->collection('Painted objects')->id, ['name' => 'stones'])
            ->assertSessionHasErrors(['name' => 'You already have a collection called “Stones”.']);

        // Its own name in another case is a rename, not a clash.
        $this->put(self::BASE.'/'.$this->collection('Stones')->id, ['name' => 'STONES', 'singular' => 'Stone'])->assertSessionHasNoErrors();

        $this->assertCount(3, $this->names());
    }

    public function test_a_name_of_a_removed_collection_is_refused_and_the_removed_one_is_offered_back(): void
    {
        $removed = $this->collection('Stones');
        $this->delete(self::BASE.'/'.$removed->id);

        $this->post(self::BASE, ['name' => 'stones'])
            ->assertSessionHasErrors(['name' => '“Stones” was removed earlier. You can bring it back instead.', 'restore' => (string) $removed->id]);
        $this->put(self::BASE.'/'.$this->collection('Painted objects')->id, ['name' => 'Stones'])
            ->assertSessionHasErrors(['restore' => (string) $removed->id]);

        $this->assertSame(1, Category::onlyTrashed()->count());
        $this->assertSame(1, Category::withTrashed()->where('slug', 'stones')->count());
    }

    public function test_names_must_be_present_short_enough_and_plain(): void
    {
        $this->post(self::BASE, ['name' => ''])->assertSessionHasErrors(['name' => 'Type a name for the collection.']);
        $this->post(self::BASE, ['name' => '   '])->assertSessionHasErrors(['name' => 'Type a name for the collection.']);
        $this->post(self::BASE, ['name' => '<b></b>'])->assertSessionHasErrors(['name' => 'Type a name for the collection.']);
        $this->post(self::BASE, ['name' => str_repeat('x', 61)])->assertSessionHasErrors(['name' => "A collection's name can be up to 60 characters."]);
        $this->post(self::BASE, ['name' => 'Murals', 'singular' => str_repeat('x', 61)])
            ->assertSessionHasErrors(['singular' => 'What one piece is called can be up to 60 characters.']);
        $this->post(self::BASE, ['name' => ['a']])->assertSessionHasErrors('name');

        $this->assertCount(3, $this->names());

        $this->post(self::BASE, ['name' => 'Sea <i>glass</i>', 'singular' => '<b>Glass</b>'])->assertSessionHasNoErrors();
        $this->assertSame('Glass', $this->collection('Sea glass')->singular);
    }

    public function test_moving_swaps_places_with_the_neighbour_and_stops_at_the_ends(): void
    {
        $objects = $this->collection('Painted objects');

        $this->post(self::BASE."/{$objects->id}/move", ['direction' => 'up'])->assertRedirect();
        $this->assertSame(['Painted objects', 'Stones', 'Paintings and drawings'], $this->names());
        $this->assertSame('Collections: moved “Painted objects” up', ActivityLogEntry::query()->sole()->summary);

        // Already first: nothing happens and nothing is logged.
        $this->post(self::BASE."/{$objects->id}/move", ['direction' => 'up']);
        $this->assertSame(['Painted objects', 'Stones', 'Paintings and drawings'], $this->names());
        $this->assertSame(1, ActivityLogEntry::query()->count());

        $this->post(self::BASE."/{$objects->id}/move", ['direction' => 'down']);
        $this->assertSame(['Stones', 'Painted objects', 'Paintings and drawings'], $this->names());
        $this->assertSame([1, 2, 3], Category::query()->inOrder()->pluck('sort_order')->all());

        $this->post(self::BASE."/{$objects->id}/move", ['direction' => 'sideways'])->assertSessionHasErrors('direction');
    }

    public function test_removing_keeps_the_collection_and_its_pieces_and_restoring_brings_it_back_in_place(): void
    {
        $stones = $this->collection('Stones');
        $piece = Artwork::factory()->create(['category_id' => $stones->id]);

        $this->delete(self::BASE."/{$stones->id}")->assertRedirect();

        $this->assertSame(['Painted objects', 'Paintings and drawings'], $this->names());
        $this->assertSame($stones->id, (int) DB::table('artworks')->where('id', $piece->id)->value('category_id'), 'the piece still points at it');
        $this->assertNull($piece->refresh()->category, 'and reads as without a collection meanwhile');
        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page
            ->has('collections', 2)
            ->where('removedCollections.0.name', 'Stones')
            ->where('removedCollections.0.pieces', 1)
        );

        $this->post(self::BASE."/{$stones->id}/restore")->assertRedirect();

        $this->assertSame(['Stones', 'Painted objects', 'Paintings and drawings'], $this->names());
        $this->assertSame('stones', $stones->refresh()->slug);
        $this->assertTrue($piece->refresh()->category?->is($stones));

        $this->assertSame(
            ['Collections: removed “Stones”', 'Collections: brought back “Stones”'],
            ActivityLogEntry::query()->orderBy('id')->pluck('summary')->all(),
        );
    }

    public function test_nothing_is_ever_deleted_for_good(): void
    {
        $collection = $this->collection('Stones');

        $this->delete(self::BASE."/{$collection->id}");

        $this->assertNotNull(DB::table('categories')->where('id', $collection->id)->value('deleted_at'));

        // Removing it again, or restoring one that is showing, changes nothing.
        $this->delete(self::BASE."/{$collection->id}")->assertNotFound();
        $this->post(self::BASE.'/'.$this->collection('Painted objects')->id.'/restore')->assertRedirect();
        $this->assertCount(2, $this->names());
        $this->assertSame(1, ActivityLogEntry::query()->count());
    }

    public function test_every_collection_can_be_removed_and_more_than_three_can_be_had(): void
    {
        foreach (['Murals', 'Cards'] as $name) {
            $this->post(self::BASE, ['name' => $name])->assertSessionHasNoErrors();
        }

        $this->assertCount(5, $this->names());
        $this->get('/studio/artwork/add')->assertInertia(fn (Assert $page) => $page->has('options.categories', 5));

        foreach (Category::query()->get() as $collection) {
            $this->delete(self::BASE."/{$collection->id}")->assertRedirect();
        }

        $this->assertSame([], $this->names());
        $this->get('/studio/site-settings')->assertOk()->assertInertia(fn (Assert $page) => $page->has('collections', 0)->has('removedCollections', 5));
        $this->get('/studio/artwork/add')->assertOk()->assertInertia(fn (Assert $page) => $page->has('options.categories', 0));
        $this->get('/')->assertOk();
        $this->get('/gallery')->assertOk();
    }

    public function test_the_changes_confirm_what_was_done(): void
    {
        $objects = $this->collection('Painted objects');

        foreach ([
            ['post', self::BASE."/{$objects->id}/move", ['direction' => 'up']],
            ['delete', self::BASE."/{$objects->id}", []],
            ['post', self::BASE."/{$objects->id}/restore", []],
        ] as [$method, $url, $data]) {
            $id = (string) Str::uuid();

            $response = $this->withHeader(ConfirmSubmissions::HEADER, $id)
                ->from('/studio/site-settings')
                ->{$method}($url, $data)
                ->assertRedirect('/studio/site-settings')
                ->assertSessionHasNoErrors();

            $this->assertSame($id, $response->getCookie(ConfirmSubmissions::COOKIE, decrypt: false)?->getValue(), "{$method} {$url}");
        }
    }

    public function test_an_editor_cannot_change_collections(): void
    {
        $this->actingAs(User::factory()->editor()->create());
        $stones = $this->collection('Stones');

        $this->post(self::BASE, ['name' => 'Murals'])->assertForbidden();
        $this->put(self::BASE."/{$stones->id}", ['name' => 'Murals'])->assertForbidden();
        $this->post(self::BASE."/{$stones->id}/move", ['direction' => 'down'])->assertForbidden();
        $this->delete(self::BASE."/{$stones->id}")->assertForbidden();
        $this->post(self::BASE."/{$stones->id}/restore")->assertForbidden();

        $this->assertSame(['Stones', 'Painted objects', 'Paintings and drawings'], $this->names());
        $this->assertSame(0, ActivityLogEntry::query()->count());
    }

    public function test_the_seeder_does_not_undo_what_was_done_here(): void
    {
        $this->delete(self::BASE.'/'.$this->collection('Paintings and drawings')->id);
        $this->put(self::BASE.'/'.$this->collection('Stones')->id, ['name' => 'Rocks', 'singular' => 'Rock']);
        $this->post(self::BASE.'/'.$this->collection('Painted objects')->id.'/move', ['direction' => 'up']);

        $this->seed(CategorySeeder::class);
        $this->seed(CategorySeeder::class);

        $this->assertSame(['Painted objects', 'Rocks'], $this->names());
        $this->assertSame(3, Category::withTrashed()->count(), 'a removed collection is not brought back or made again');
    }

    public function test_the_sample_loader_still_finds_a_removed_collection_and_does_not_bring_it_back(): void
    {
        $this->seed(SubjectSeeder::class);
        $stones = $this->collection('Stones');
        $this->delete(self::BASE."/{$stones->id}");

        // It looks the seeded collections up by their address, removed or not.
        $this->artisan('demo:artwork', ['--count' => 3])->assertSuccessful();

        $this->assertGreaterThan(0, Artwork::query()->count());
        $this->assertTrue($stones->refresh()->trashed());
        $this->assertSame(3, Category::withTrashed()->count());
    }

    public function test_the_gallery_and_the_home_page_pass_over_a_removed_collection_and_keep_its_pieces(): void
    {
        $stones = $this->collection('Stones');
        $objects = $this->collection('Painted objects');
        $fox = $this->publicPiece($stones, 'Sleeping fox');
        $this->publicPiece($stones, 'Two herons');
        $this->publicPiece($objects, 'Painted spoon');

        $this->get('/gallery?collection=stones')->assertOk();

        $this->delete(self::BASE."/{$stones->id}");

        $catalog = app(PublicCatalog::class);
        // The filter and the address are gone, as for a collection that never was.
        $this->assertSame(['Painted objects', 'Paintings and drawings'], array_map(fn (array $row) => $row['collection']->name, $catalog->collectionCounts()));
        $this->assertNull($catalog->collection('stones'));
        // Its pieces stay in the gallery and keep their own pages.
        $this->assertSame(3, $catalog->pieces()->count());
        $this->assertSame(3, $catalog->gallery(null, null, 1)->total());
        $this->get('/gallery')->assertOk();
        $this->get('/artwork/'.$fox->slug)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('piece.title', 'Sleeping fox')
            ->has('breadcrumbs', 1));
        $this->get('/')->assertOk();

        $this->post(self::BASE."/{$stones->id}/restore");

        $this->assertSame(2, collect($catalog->collectionCounts())->firstWhere('collection.id', $stones->id)['count'] ?? null);
        $this->assertNotNull($catalog->collection('stones'));
        $this->get('/artwork/'.$fox->slug)->assertInertia(fn (Assert $page) => $page->has('breadcrumbs', 2));
    }

    public function test_a_piece_of_a_removed_collection_opens_saves_and_keeps_it_until_another_is_chosen(): void
    {
        $stones = $this->collection('Stones');
        $objects = $this->collection('Painted objects');
        $piece = $this->publicPiece($stones, 'Sleeping fox');
        $other = Artwork::factory()->create(['category_id' => $objects->id]);

        $this->delete(self::BASE."/{$stones->id}");

        // It opens: the removed collection is not a choice, and is named.
        $this->get("/studio/artwork/{$piece->id}/edit")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('piece.values.category_id', $stones->id)
            ->has('options.categories', 2)
            ->where('options.removedCategory', ['id' => $stones->id, 'name' => 'Stones']));
        $this->get("/studio/artwork/{$other->id}/edit")->assertInertia(fn (Assert $page) => $page->where('options.removedCategory', null));
        $this->get('/studio/artwork')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('pieces', fn ($pieces) => collect($pieces)->firstWhere('id', $piece->id)['collection'] === null));

        $save = fn (Artwork $artwork, array $changes) => $this->putJson("/studio/artwork/{$artwork->id}", [
            'save_id' => (string) Str::uuid(),
            'lock_version' => $artwork->refresh()->lock_version,
            'values' => [...app(ArtworkForm::class)->values($artwork), ...$changes],
        ]);

        // On the site, saved whole: an unrelated change goes through and the
        // stored collection is neither refused nor lost.
        $save($piece, ['summary' => 'Asleep on a round stone'])->assertOk();
        $this->assertSame(['Asleep on a round stone', $stones->id], [$piece->refresh()->summary, $piece->category_id]);

        // A piece that was never in it cannot be put into it.
        $save($other, ['category_id' => $stones->id])->assertJsonPath('errors.category_id.0', 'Choose one of the collections.');
        $this->assertSame($objects->id, $other->refresh()->category_id);

        // She gives it another collection: that is stored, and going back
        // to the removed one is then refused like any other.
        $save($piece, ['category_id' => $objects->id])->assertOk();
        $this->assertSame($objects->id, $piece->refresh()->category_id);
        $save($piece, ['category_id' => $stones->id])->assertStatus(422);
        $this->assertSame($objects->id, $piece->refresh()->category_id);
    }
}
