<?php

namespace Tests\Feature\Studio;

use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\User;
use App\Saving\ArtworkForm;
use App\Site\PublicCatalog;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * What she chooses for a collection on the home page (D-305): whether it is
 * shown there and which piece stands for it; what stands in when that piece
 * cannot be shown; and the same choice made from the piece's own editor.
 */
class CollectionHomePageTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private User $administrator;

    private Category $stones;

    private Category $paintings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->seed(CategorySeeder::class);
        $this->administrator = User::factory()->administrator()->create();
        $this->actingAs($this->administrator);
        [$this->stones, $this->paintings] = Category::query()->inOrder()->limit(2)->get()->all();
    }

    private function piece(Category $collection, string $title, int $place): Artwork
    {
        $piece = Artwork::factory()->create(['title' => $title, 'category_id' => $collection->id, 'sort_order' => $place]);
        $this->upload($this->administrator, $piece)->forceFill(['alt_text' => 'A painted stone'])->save();
        $this->actingAs($this->administrator);

        return $piece->refresh()->publish();
    }

    /** @return list<array<string, mixed>> */
    private function onHome(): array
    {
        /** @var list<array<string, mixed>> $collections */
        $collections = $this->get('/')->assertOk()->inertiaProps('collections');

        return $collections;
    }

    private function token(Artwork $piece): string
    {
        return (string) $piece->photographs()->firstOrFail()->refresh()->public_token;
    }

    /** @return TestResponse<Response> */
    private function choose(Category $collection, ?int $piece): TestResponse
    {
        return $this->from('/studio/site-settings')->put("/studio/site-settings/collections/{$collection->id}/cover", ['artwork' => $piece]);
    }

    private function assertStandsFor(Artwork $piece, Category $collection): void
    {
        $this->assertSame($piece->id, (new PublicCatalog)->covers([$collection->refresh()])[$collection->id]->id);
        $card = collect($this->onHome())->firstWhere('name', $collection->name);
        $this->assertIsArray($card);
        $this->assertStringContainsString($this->token($piece), $card['image']['src']);
    }

    public function test_existing_collections_are_shown_with_their_first_piece(): void
    {
        $first = $this->piece($this->stones, 'First', 1);
        $this->piece($this->stones, 'Second', 2);

        $this->assertSame([true, null], [$this->stones->refresh()->on_home_page, $this->stones->cover_artwork_id]);
        $this->assertStandsFor($first, $this->stones);
        $this->assertTrue((new Category)->on_home_page);
    }

    public function test_a_collection_left_off_the_home_page_is_still_in_the_gallery(): void
    {
        $this->piece($this->stones, 'A stone', 1);
        $this->piece($this->paintings, 'A painting', 1);

        $this->from('/studio/site-settings')->put("/studio/site-settings/collections/{$this->stones->id}/home-page", ['shown' => false])
            ->assertRedirect('/studio/site-settings')->assertSessionHasNoErrors();

        $this->assertSame([$this->paintings->name], array_column($this->onHome(), 'name'));
        $this->get('/gallery?collection='.$this->stones->slug)->assertOk()->assertInertia(fn (Assert $page) => $page->has('pieces', 1)->etc());
        $this->assertStringContainsString('no longer shown on the home page', ActivityLogEntry::query()->latest('id')->firstOrFail()->summary);

        $this->put("/studio/site-settings/collections/{$this->paintings->id}/home-page", ['shown' => false]);
        $this->assertSame([], $this->onHome());

        $this->put("/studio/site-settings/collections/{$this->stones->id}/home-page", ['shown' => true]);
        $this->assertSame([$this->stones->name], array_column($this->onHome(), 'name'));
        $this->put("/studio/site-settings/collections/{$this->stones->id}/home-page", ['shown' => 'perhaps'])->assertInvalid('shown');
    }

    public function test_a_cover_is_chosen_replaced_and_left_to_the_site_again(): void
    {
        $first = $this->piece($this->stones, 'First', 1);
        $second = $this->piece($this->stones, 'Second', 2);
        $third = $this->piece($this->stones, 'Third', 3);

        $this->choose($this->stones, $second->id)->assertSessionHasNoErrors();
        $this->assertStandsFor($second, $this->stones);
        $this->choose($this->stones, $third->id);
        $this->assertStandsFor($third, $this->stones);
        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page
            ->where('collections.0.onHomePage', true)
            ->where('collections.0.cover.title', 'Third')
            ->where('collections.0.cover.chosen', true)
            ->where('collections.0.asleep', null)->etc());

        $this->choose($this->stones, null);
        $this->assertStandsFor($first, $this->stones);
        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page
            ->where('collections.0.cover.title', 'First')->where('collections.0.cover.chosen', false)
            ->where('collections.1.cover', null)->etc());
        // The pieces themselves were not touched.
        $this->assertSame(0, Artwork::query()->whereKey([$first->id, $second->id, $third->id])->whereColumn('updated_at', '>', 'published_at')->count());
    }

    public function test_only_a_public_piece_of_the_collection_can_be_chosen(): void
    {
        $this->piece($this->stones, 'First', 1);
        $elsewhere = $this->piece($this->paintings, 'Elsewhere', 1);
        $draft = Artwork::factory()->create(['title' => 'Draft', 'category_id' => $this->stones->id]);
        $bare = Artwork::factory()->published()->create(['title' => 'Bare', 'category_id' => $this->stones->id]);
        $trashed = $this->piece($this->stones, 'Trashed', 5);
        $trashed->delete();

        foreach ([[$elsewhere->id, 'not in this collection'], [$draft->id, 'not on the site'], [$bare->id, 'no photo'], [$trashed->id, 'in the trash'], [999999, 'Choose one of the pieces']] as [$id, $words]) {
            $this->choose($this->stones, $id)->assertInvalid(['artwork' => $words]);
        }

        $this->assertNull($this->stones->refresh()->cover_artwork_id);
        $this->assertSame(['First'], array_column($this->getJson("/studio/site-settings/collections/{$this->stones->id}/covers")->assertOk()->json('pieces'), 'title'));
    }

    public function test_a_chosen_piece_that_cannot_be_shown_sleeps_and_comes_back(): void
    {
        $first = $this->piece($this->stones, 'First', 1);
        $chosen = $this->piece($this->stones, 'Chosen', 2);
        $this->choose($this->stones, $chosen->id);
        $asleep = fn (?string $reason) => $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page
            ->where('collections.0.asleep', $reason === null ? null : ['title' => 'Chosen', 'reason' => $reason])->etc());
        $old = $this->token($chosen);

        $chosen->refresh()->unpublish();
        $this->assertStandsFor($first, $this->stones);
        $this->assertStringNotContainsString($old, (string) $this->get('/')->getContent());
        $asleep('is not on the site');
        $chosen->refresh()->publish();
        $this->assertStandsFor($chosen->refresh(), $this->stones);
        $asleep(null);

        $chosen->delete();
        $this->assertStandsFor($first, $this->stones);
        $asleep('is in the trash');
        $chosen->restore();
        $this->assertStandsFor($chosen->refresh(), $this->stones);

        // With nothing public left, the collection leaves the home page.
        $first->refresh()->unpublish();
        $chosen->refresh()->unpublish();
        $this->assertSame([], $this->onHome());
    }

    public function test_moving_a_cover_to_another_collection_sets_the_first_piece_by_number(): void
    {
        // In the gallery's order the one added first comes last.
        $oldest = $this->piece($this->stones, 'Oldest', 9);
        $cover = $this->piece($this->stones, 'Cover', 5);
        $newest = $this->piece($this->stones, 'Newest', 1);
        $this->choose($this->stones, $cover->id);

        // Any other save of it, and the move of any other piece, change nothing.
        $cover->refresh()->forceFill(['title' => 'Cover still'])->save();
        $newest->refresh()->forceFill(['category_id' => $this->paintings->id])->save();
        $this->assertSame($cover->id, $this->stones->refresh()->cover_artwork_id);
        $newest->forceFill(['category_id' => $this->stones->id])->save();

        // Moved as she moves it: in its editor, with Save.
        $cover->refresh();
        $values = [...app(ArtworkForm::class)->values($cover), 'category_id' => $this->paintings->id];
        $this->putJson("/studio/artwork/{$cover->id}", ['save_id' => (string) Str::uuid(), 'lock_version' => $cover->lock_version, 'values' => $values])
            ->assertOk()->assertJsonPath('record.collection_cover.is_cover', false);

        $this->assertSame($oldest->id, $this->stones->refresh()->cover_artwork_id);
        $this->assertNull($this->paintings->refresh()->cover_artwork_id);
        $this->assertStandsFor($oldest, $this->stones);
        $this->assertStringContainsString('as its cover was moved', ActivityLogEntry::query()->where('subject_type', 'Category')->latest('id')->firstOrFail()->summary);

        // Moved back, it is not the cover again.
        $cover->refresh()->forceFill(['category_id' => $this->stones->id])->save();
        $this->assertSame($oldest->id, $this->stones->refresh()->cover_artwork_id);

        // Only a piece visitors can see is set; with none, there is no choice.
        $cover->refresh()->unpublish();
        $newest->refresh()->unpublish();
        $oldest->refresh()->forceFill(['category_id' => $this->paintings->id])->save();
        $this->assertNull($this->stones->refresh()->cover_artwork_id);
    }

    public function test_the_home_page_reads_no_more_for_more_collections(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            (new PublicCatalog)->homeCollections();

            return count(DB::getQueryLog());
        };

        $this->piece($this->stones, 'A', 1);
        $this->choose($this->stones, $this->piece($this->stones, 'B', 2)->id);
        $this->piece($this->paintings, 'C', 1);
        $few = $count();

        foreach (Category::factory()->count(4)->create() as $more) {
            $this->piece($more, 'More '.$more->id, 1);
        }

        $this->assertSame($few, $count());
        $this->assertCount(6, (new PublicCatalog)->homeCollections());
    }

    public function test_a_piece_is_made_the_cover_from_its_editor(): void
    {
        $first = $this->piece($this->stones, 'First', 1);
        $second = $this->piece($this->stones, 'Second', 2);
        $this->put("/studio/site-settings/collections/{$this->stones->id}/home-page", ['shown' => false]);
        $flag = fn (Artwork $piece, bool $is) => $this->get("/studio/artwork/{$piece->id}/edit")
            ->assertInertia(fn (Assert $page) => $page->where('piece.collection_cover.is_cover', $is)->where('piece.collection_cover.can_choose', true)->etc());

        $flag($second, false);
        $state = $this->getJson("/studio/artwork/{$second->id}/collection-cover")->assertOk()->json('cover');
        $this->assertSame(['First', false, null, false, null], [$state['current']['title'], $state['current']['chosen'], $state['seen'], $state['is_cover'], $state['refusal']]);

        $version = $second->refresh()->lock_version;
        $this->putJson("/studio/artwork/{$second->id}/collection-cover", ['collection' => $this->stones->id, 'seen' => null])
            ->assertOk()->assertJsonPath('cover.is_cover', true);
        $flag($second, true);

        // Nothing else changed: neither the piece nor the collection's place on the home page.
        $this->assertSame($version, $second->refresh()->lock_version);
        $this->assertFalse($this->stones->refresh()->on_home_page);

        // Asked about with an answer that is out of date: told, not done.
        $this->putJson("/studio/artwork/{$first->id}/collection-cover", ['collection' => $this->stones->id, 'seen' => null])
            ->assertStatus(409)->assertJsonPath('cover.seen', $second->id);
        $this->putJson("/studio/artwork/{$first->id}/collection-cover", ['collection' => $this->paintings->id, 'seen' => $second->id])->assertStatus(409);
        $this->assertSame($second->id, $this->stones->refresh()->cover_artwork_id);

        $this->putJson("/studio/artwork/{$first->id}/collection-cover", ['collection' => $this->stones->id, 'seen' => $second->id])->assertOk();
        $flag($first, true);
        $flag($second, false);
    }

    public function test_the_editor_cannot_choose_a_piece_visitors_cannot_see_nor_an_editor_any(): void
    {
        $draft = Artwork::factory()->create(['title' => 'Draft', 'category_id' => $this->stones->id]);
        $this->assertStringContainsString('not on the site', (string) $this->getJson("/studio/artwork/{$draft->id}/collection-cover")->json('cover.refusal'));
        $this->putJson("/studio/artwork/{$draft->id}/collection-cover", ['collection' => $this->stones->id, 'seen' => null])->assertStatus(422);
        $this->assertSame('draft', $draft->refresh()->status->value);

        $piece = $this->piece($this->stones, 'First', 1);
        $this->actingAs(User::factory()->editor()->create());
        $this->get("/studio/artwork/{$piece->id}/edit")->assertInertia(fn (Assert $page) => $page->where('piece.collection_cover.can_choose', false)->etc());
        $this->putJson("/studio/artwork/{$piece->id}/collection-cover", ['collection' => $this->stones->id, 'seen' => null])->assertForbidden();
        $this->assertNull($this->stones->refresh()->cover_artwork_id);
    }
}
