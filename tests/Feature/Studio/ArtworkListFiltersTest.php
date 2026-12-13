<?php

namespace Tests\Feature\Studio;

use App\Models\Artwork;
use App\Models\Category;
use App\Models\PrintOption;
use App\Models\Subject;
use App\Models\User;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The Artwork list's filters: status (with the Trash, a place of its own),
 * collection, subject and purchasing, alone, together, with the search, and
 * counted within one another. Named in the address as the gallery names
 * them; a value that names nothing is the filter left out.
 */
class ArtworkListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private Category $stones;

    private Category $paintings;

    private Subject $wildlife;

    private Subject $landscapes;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stones = Category::factory()->create(['name' => 'Stones', 'singular' => 'Stone', 'sort_order' => 1]);
        $this->paintings = Category::factory()->create(['name' => 'Paintings', 'singular' => 'Painting', 'sort_order' => 2]);
        $this->wildlife = Subject::factory()->create(['name' => 'Wildlife', 'sort_order' => 1]);
        $this->landscapes = Subject::factory()->create(['name' => 'Landscapes', 'sort_order' => 2]);

        // Stones: a draft fox (wildlife, for sale), a published heron
        // (wildlife, with a print), a hidden pebble.
        $this->piece('Fox stone', $this->stones, [$this->wildlife])->forceFill(['availability' => 'available', 'price_cents' => 12000])->save();
        $heron = $this->piece('Heron stone', $this->stones, [$this->wildlife], 'published');
        PrintOption::factory()->create(['artwork_id' => $heron->id, 'label' => 'A4', 'price_cents' => 4500, 'stock' => null]);
        $this->piece('Pebble', $this->stones, [], 'archived');
        // Paintings: a published harbour (landscapes, for sale), a draft
        // fox study (wildlife and landscapes), and a hill in the trash
        // (landscapes, for sale, was on the site).
        $this->piece('Harbour', $this->paintings, [$this->landscapes], 'published')->forceFill(['availability' => 'available', 'price_cents' => 30000])->save();
        $this->piece('Fox study', $this->paintings, [$this->wildlife, $this->landscapes]);
        $hill = $this->piece('Hill', $this->paintings, [$this->landscapes], 'published');
        $hill->forceFill(['availability' => 'available', 'price_cents' => 9000])->save();
        $hill->delete();

        $this->actingAs(User::factory()->editor()->create());
    }

    /**
     * @param  list<Subject>  $subjects
     */
    private function piece(string $title, Category $collection, array $subjects, string $status = 'draft'): Artwork
    {
        $piece = Artwork::factory()->create(['title' => $title, 'category_id' => $collection->id]);
        $piece->subjects()->attach(array_map(fn (Subject $subject) => $subject->id, $subjects));

        match ($status) {
            'published' => $piece->publish(),
            'archived' => $piece->publish()->archive(),
            default => null,
        };

        return $piece;
    }

    /**
     * The titles the list shows for an address, in alphabetical order.
     *
     * @return list<string>
     */
    private function titles(string $query): array
    {
        $titles = [];

        $this->get('/studio/artwork'.($query !== '' ? "?{$query}" : ''))->assertOk()
            ->assertInertia(function (Assert $page) use (&$titles) {
                $titles = collect($page->toArray()['props']['pieces'])->pluck('title')->sort()->values()->all();

                return $page;
            });

        return $titles;
    }

    public function test_each_filter_alone(): void
    {
        $this->assertSame(['Fox stone', 'Fox study', 'Harbour', 'Heron stone', 'Pebble'], $this->titles(''));

        $this->assertSame(['Fox stone', 'Fox study'], $this->titles('state=draft'));
        $this->assertSame(['Harbour', 'Heron stone'], $this->titles('state=published'));
        $this->assertSame(['Pebble'], $this->titles('state=archived'));
        $this->assertSame(['Hill'], $this->titles('state=trash'));

        $this->assertSame(['Fox stone', 'Heron stone', 'Pebble'], $this->titles('collection='.$this->stones->slug));
        $this->assertSame(['Fox stone', 'Fox study', 'Heron stone'], $this->titles('subject='.$this->wildlife->slug));
        $this->assertSame(['Fox stone', 'Harbour'], $this->titles('purchase=for-sale'));
        $this->assertSame(['Heron stone'], $this->titles('purchase=prints'));
    }

    public function test_the_purchasing_filter_does_not_wait_for_the_shop(): void
    {
        $this->assertFalse(app(SiteSettings::class)->shopEnabled());
        $this->assertSame(['Fox stone', 'Harbour'], $this->titles('purchase=for-sale'));
    }

    public function test_filters_combine_with_each_other_and_with_the_search(): void
    {
        $this->assertSame(['Fox stone'], $this->titles('state=draft&collection='.$this->stones->slug));
        $this->assertSame(['Fox study'], $this->titles('subject='.$this->wildlife->slug.'&collection='.$this->paintings->slug));
        $this->assertSame(['Harbour'], $this->titles('state=published&purchase=for-sale&subject='.$this->landscapes->slug));
        $this->assertSame([], $this->titles('state=archived&purchase=for-sale'));

        $this->assertSame(['Fox stone', 'Fox study'], $this->titles('search=fox'));
        $this->assertSame(['Fox study'], $this->titles('search=fox&collection='.$this->paintings->slug));
        $this->assertSame(['Fox stone'], $this->titles('search=fox&purchase=for-sale&state=draft&subject='.$this->wildlife->slug.'&collection='.$this->stones->slug));
    }

    public function test_the_trash_is_a_place_of_its_own_and_takes_the_other_filters_too(): void
    {
        // No other status, and no other filter, ever shows a trashed piece.
        foreach (['', 'state=published', 'purchase=for-sale', 'subject='.$this->landscapes->slug, 'collection='.$this->paintings->slug, 'search=hill'] as $query) {
            $this->assertNotContains('Hill', $this->titles($query), $query);
        }

        // And the trash shows only trashed ones, narrowed like any list.
        $this->assertSame(['Hill'], $this->titles('state=trash&collection='.$this->paintings->slug.'&purchase=for-sale&search=hi'));
        $this->assertSame([], $this->titles('state=trash&collection='.$this->stones->slug));
        $this->assertSame([], $this->titles('state=trash&search=fox'));

        $this->get('/studio/artwork?state=trash')->assertInertia(fn (Assert $page) => $page
            ->where('pieces.0.trashed', true)
            ->where('filters.state', 'trash'));

        // The link under the list counts everything in the trash,
        // whatever the list is narrowed to.
        $this->get('/studio/artwork?collection='.$this->stones->slug.'&search=fox')->assertInertia(fn (Assert $page) => $page
            ->where('counts.trash', 0)
            ->where('trashCount', 1));
    }

    public function test_what_names_nothing_is_the_filter_left_out(): void
    {
        $all = ['Fox stone', 'Fox study', 'Harbour', 'Heron stone', 'Pebble'];

        foreach (['state=nonsense', 'collection=nowhere', 'subject=nothing', 'purchase=free', 'collection[]=stones', 'purchase[]=prints', 'collection=', 'purchase=all'] as $query) {
            $this->assertSame($all, $this->titles($query), $query);
        }

        $this->get('/studio/artwork?collection=nowhere&subject=nothing&purchase=free&state=nonsense')->assertInertia(fn (Assert $page) => $page
            ->where('filters', ['state' => 'all', 'collection' => null, 'subject' => null, 'purchase' => 'all', 'search' => '']));
    }

    public function test_removed_collections_and_subjects_are_not_offered_and_not_found(): void
    {
        $this->paintings->delete();
        $this->landscapes->delete();

        $this->get('/studio/artwork?collection='.$this->paintings->slug.'&subject='.$this->landscapes->slug)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('filters.collection', null)
            ->where('filters.subject', null)
            ->has('pieces', 5)
            ->where('choices.collections', [
                ['value' => 'all', 'label' => 'All', 'count' => 5],
                ['value' => $this->stones->slug, 'label' => 'Stones', 'count' => 3],
            ])
            ->where('choices.subjects', [
                ['value' => 'all', 'label' => 'All', 'count' => 5],
                ['value' => $this->wildlife->slug, 'label' => 'Wildlife', 'count' => 3],
            ]));
    }

    public function test_each_choice_is_counted_within_the_other_filters(): void
    {
        $this->get('/studio/artwork')->assertInertia(fn (Assert $page) => $page
            ->where('counts', ['all' => 5, 'draft' => 2, 'published' => 2, 'archived' => 1, 'trash' => 1])
            ->where('choices.collections', [
                ['value' => 'all', 'label' => 'All', 'count' => 5],
                ['value' => $this->stones->slug, 'label' => 'Stones', 'count' => 3],
                ['value' => $this->paintings->slug, 'label' => 'Paintings', 'count' => 2],
            ])
            ->where('choices.subjects', [
                ['value' => 'all', 'label' => 'All', 'count' => 5],
                ['value' => $this->wildlife->slug, 'label' => 'Wildlife', 'count' => 3],
                ['value' => $this->landscapes->slug, 'label' => 'Landscapes', 'count' => 2],
            ])
            ->where('choices.purchase', [
                ['value' => 'all', 'label' => 'All', 'count' => 5],
                ['value' => 'for-sale', 'label' => 'For sale', 'count' => 2],
                ['value' => 'prints', 'label' => 'Has prints', 'count' => 1],
            ])
            ->where('hasPieces', true));

        // In Paintings, drafts only: every other menu counts inside that,
        // and each menu's own counts ignore its own choice.
        $this->get('/studio/artwork?state=draft&collection='.$this->paintings->slug)->assertInertia(fn (Assert $page) => $page
            ->has('pieces', 1)
            ->where('counts', ['all' => 2, 'draft' => 1, 'published' => 1, 'archived' => 0, 'trash' => 1])
            ->where('choices.collections.0.count', 2)
            ->where('choices.collections.1.count', 1)
            ->where('choices.collections.2.count', 1)
            ->where('choices.subjects.0.count', 1)
            ->where('choices.subjects.1.count', 1)
            ->where('choices.subjects.2.count', 1)
            ->where('choices.purchase.1.count', 0));

        // In the trash, the other menus count trashed pieces.
        $this->get('/studio/artwork?state=trash')->assertInertia(fn (Assert $page) => $page
            ->where('choices.collections.0.count', 1)
            ->where('choices.collections.1.count', 0)
            ->where('choices.collections.2.count', 1)
            ->where('choices.subjects.2.count', 1)
            ->where('choices.purchase.1.count', 1)
            ->where('counts.all', 5));

        // The search narrows every count.
        $this->get('/studio/artwork?search=fox')->assertInertia(fn (Assert $page) => $page
            ->where('counts', ['all' => 2, 'draft' => 2, 'published' => 0, 'archived' => 0, 'trash' => 0])
            ->where('choices.collections.1.count', 1)
            ->where('choices.purchase.1.count', 1));
    }

    public function test_paging_keeps_the_filters_and_an_empty_studio_is_told_apart(): void
    {
        Artwork::factory()->count(35)->create(['category_id' => $this->stones->id]);

        $this->get('/studio/artwork?collection='.$this->stones->slug.'&state=draft')->assertInertia(fn (Assert $page) => $page
            ->has('pieces', 30)
            ->where('paging.total', 36)
            ->where('paging.nextUrl', url('/studio/artwork?collection='.$this->stones->slug.'&state=draft&page=2')));

        Artwork::withTrashed()->get()->each(function (Artwork $piece): void {
            $piece->subjects()->detach();
            $piece->printOptions()->delete();
        });
        DB::table('artworks')->delete();

        $this->get('/studio/artwork?purchase=prints')->assertInertia(fn (Assert $page) => $page
            ->has('pieces', 0)
            ->where('hasPieces', false));
    }
}
