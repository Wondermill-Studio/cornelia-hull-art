<?php

namespace Tests\Feature\Catalog;

use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Models\Artwork;
use App\Models\PrintOption;
use App\Models\Subject;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use LogicException;
use Tests\TestCase;

class ArtworkLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_piece_is_a_draft_that_is_not_for_sale_and_has_no_address(): void
    {
        $artwork = Artwork::create(['title' => 'Quiet Pond'])->fresh();

        $this->assertSame(ListingStatus::Draft, $artwork->status);
        $this->assertSame(Availability::NotForSale, $artwork->availability);
        $this->assertNull($artwork->slug);
        $this->assertNull($artwork->published_at);
        $this->assertSame(0, $artwork->lock_version);
        $this->assertFalse($artwork->is_featured);
        $this->assertNull($artwork->sort_order);
        $this->assertNull($artwork->category_id);
    }

    public function test_a_draft_can_be_saved_without_a_title(): void
    {
        $this->assertSame('', Artwork::create(['title' => null])->fresh()->title);
        $this->assertSame('', Artwork::create([])->fresh()->title);
    }

    public function test_publishing_gives_the_address_and_first_published_time(): void
    {
        Carbon::setTestNow('2026-03-01 10:00:00');
        $artwork = Artwork::create(['title' => 'Quiet Pond, at Dawn!']);

        $artwork->publish();

        $artwork = $artwork->fresh();
        $this->assertSame(ListingStatus::Published, $artwork->status);
        $this->assertSame('quiet-pond-at-dawn', $artwork->slug);
        $this->assertTrue($artwork->published_at->equalTo('2026-03-01 10:00:00'));
    }

    public function test_the_address_is_made_unique_across_pieces_including_trashed_ones(): void
    {
        $first = Artwork::factory()->create(['title' => 'Heron']);
        $second = Artwork::factory()->create(['title' => 'Heron']);
        $third = Artwork::factory()->create(['title' => 'Heron']);

        $first->publish();
        $first->delete();
        $second->publish();
        $third->publish();

        $this->assertSame('heron', $first->slug);
        $this->assertSame('heron-2', $second->slug);
        $this->assertSame('heron-3', $third->slug);
    }

    public function test_a_title_with_nothing_to_make_an_address_from_still_gets_one(): void
    {
        $artwork = Artwork::factory()->create(['title' => '!!!'])->publish();
        $blank = Artwork::factory()->create(['title' => ''])->publish();

        $this->assertSame('artwork', $artwork->slug);
        $this->assertSame('artwork-2', $blank->slug);
    }

    public function test_the_address_and_time_never_change_afterwards(): void
    {
        Carbon::setTestNow('2026-03-01 10:00:00');
        $artwork = Artwork::factory()->create(['title' => 'Original Title']);
        $artwork->publish();
        $slug = $artwork->slug;

        Carbon::setTestNow('2026-06-01 10:00:00');
        $artwork->title = 'A Completely New Title';
        $artwork->save();
        $this->assertSame($slug, $artwork->fresh()->slug, 'editing the title');

        $artwork->unpublish();
        $this->assertSame(ListingStatus::Draft, $artwork->fresh()->status);

        $artwork->title = 'Yet Another';
        $artwork->publish();

        $artwork->archive();
        $artwork->publish();

        $artwork = $artwork->fresh();
        $this->assertSame($slug, $artwork->slug);
        $this->assertTrue($artwork->published_at->equalTo('2026-03-01 10:00:00'));
        $this->assertSame(ListingStatus::Published, $artwork->status);
    }

    public function test_a_later_publication_ignores_a_given_time(): void
    {
        $artwork = Artwork::factory()->create()->publish(Carbon::parse('2025-01-01 00:00:00'));
        $artwork->unpublish()->publish(Carbon::parse('2026-01-01 00:00:00'));

        $this->assertTrue($artwork->fresh()->published_at->equalTo('2025-01-01 00:00:00'));
    }

    public function test_the_address_cannot_be_changed_by_hand(): void
    {
        $artwork = Artwork::factory()->published()->create();
        $artwork->slug = 'something-else';

        $this->expectException(LogicException::class);
        $artwork->save();
    }

    public function test_the_first_published_time_cannot_be_changed_by_hand(): void
    {
        $artwork = Artwork::factory()->published()->create();
        $artwork->published_at = now()->addYear();

        $this->expectException(LogicException::class);
        $artwork->save();
    }

    public function test_saving_cannot_put_a_piece_on_the_site_without_publishing_it(): void
    {
        $artwork = Artwork::factory()->create();
        $artwork->status = ListingStatus::Published;

        $this->expectException(LogicException::class);
        $artwork->save();
    }

    public function test_status_address_and_time_cannot_be_mass_assigned(): void
    {
        $artwork = Artwork::create([
            'title' => 'Sneaky',
            'status' => 'published',
            'slug' => 'sneaky',
            'published_at' => now(),
            'lock_version' => 50,
            'source_ref' => 'ART-1',
        ])->fresh();

        $this->assertSame(ListingStatus::Draft, $artwork->status);
        $this->assertNull($artwork->slug);
        $this->assertNull($artwork->published_at);
        $this->assertSame(0, $artwork->lock_version);
        $this->assertNull($artwork->source_ref);
    }

    public function test_a_trashed_piece_cannot_be_published(): void
    {
        $artwork = Artwork::factory()->trashed()->create();

        $this->expectException(LogicException::class);
        $artwork->publish();
    }

    public function test_a_restored_piece_comes_back_as_it_was(): void
    {
        $artwork = Artwork::factory()->published()->create();
        $slug = $artwork->slug;

        $artwork->delete();
        $this->assertNull(Artwork::query()->published()->find($artwork->id));

        Artwork::withTrashed()->findOrFail($artwork->id)->restore();

        $restored = Artwork::query()->published()->findOrFail($artwork->id);
        $this->assertSame($slug, $restored->slug);
    }

    public function test_factory_states_go_through_the_publish_path(): void
    {
        $published = Artwork::factory()->published()->create();
        $archived = Artwork::factory()->archived()->create();
        $unpublished = Artwork::factory()->unpublished()->create();
        $draft = Artwork::factory()->create();

        $this->assertNotNull($published->slug);
        $this->assertNotNull($published->published_at);
        $this->assertSame(ListingStatus::Archived, $archived->fresh()->status);
        $this->assertNotNull($archived->slug);
        $this->assertSame(ListingStatus::Draft, $unpublished->fresh()->status);
        $this->assertNotNull($unpublished->slug);
        $this->assertNull($draft->slug);
    }

    public function test_the_database_refuses_a_duplicate_address_but_allows_many_without_one(): void
    {
        Artwork::factory()->count(3)->create();
        $this->assertSame(3, Artwork::query()->whereNull('slug')->count());

        $a = Artwork::factory()->published()->create(['title' => 'One']);
        $b = Artwork::factory()->create(['title' => 'Two']);

        $this->expectException(QueryException::class);
        Artwork::query()->whereKey($b->id)->update(['slug' => $a->slug]);
    }

    public function test_source_ref_is_unique_when_present_and_optional(): void
    {
        $a = Artwork::factory()->create();
        $b = Artwork::factory()->create();
        Artwork::factory()->create();

        Artwork::query()->whereKey($a->id)->update(['source_ref' => 'ART-0001']);

        $this->expectException(QueryException::class);
        Artwork::query()->whereKey($b->id)->update(['source_ref' => 'ART-0001']);
    }

    public function test_prices_are_unsigned_whole_cents(): void
    {
        $artwork = Artwork::factory()->create(['price_cents' => 12345]);
        $this->assertSame(12345, $artwork->fresh()->price_cents);

        $this->expectException(QueryException::class);
        Artwork::query()->whereKey($artwork->id)->update(['price_cents' => -1]);
    }

    public function test_subjects_print_options_and_category_relate(): void
    {
        $artwork = Artwork::factory()->create();
        $artwork->subjects()->attach(Subject::factory()->count(2)->create());
        PrintOption::factory()->count(2)->create(['artwork_id' => $artwork->id]);

        $artwork = $artwork->fresh();
        $this->assertCount(2, $artwork->subjects);
        $this->assertCount(2, $artwork->printOptions);
        $this->assertNotNull($artwork->category);
        $this->assertTrue($artwork->category->artworks->contains($artwork));
    }
}
