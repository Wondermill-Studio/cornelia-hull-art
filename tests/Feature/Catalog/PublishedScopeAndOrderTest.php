<?php

namespace Tests\Feature\Catalog;

use App\Models\Artwork;
use App\Models\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PublishedScopeAndOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_published_pieces_that_are_not_trashed_are_public(): void
    {
        $live = Artwork::factory()->published()->create(['title' => 'Live']);
        Artwork::factory()->create(['title' => 'Draft']);
        Artwork::factory()->archived()->create(['title' => 'Hidden']);
        Artwork::factory()->unpublished()->create(['title' => 'Taken down']);
        Artwork::factory()->published()->trashed()->create(['title' => 'Trashed']);

        $this->assertSame([$live->id], Artwork::query()->published()->pluck('id')->all());
    }

    public function test_the_published_scope_holds_even_when_trashed_rows_were_asked_for(): void
    {
        Artwork::factory()->published()->create();
        $trashed = Artwork::factory()->published()->create();
        $trashed->delete();

        $ids = Artwork::withTrashed()->published()->pluck('id')->all();

        $this->assertNotContains($trashed->id, $ids);
        $this->assertCount(1, $ids);
    }

    public function test_only_published_pages_that_are_not_trashed_are_public(): void
    {
        $live = Page::factory()->published()->create();
        Page::factory()->create();
        Page::factory()->published()->trashed()->create();
        Page::factory()->published()->create()->unpublish();

        $this->assertSame([$live->id], Page::query()->published()->pluck('id')->all());
        $this->assertSame([$live->id], Page::withTrashed()->published()->pluck('id')->all());
    }

    public function test_the_default_order_puts_curated_pieces_first_lowest_first_and_unset_last(): void
    {
        $unsetNew = Artwork::factory()->published(Carbon::parse('2026-05-01'))->create(['title' => 'unset-new']);
        $second = Artwork::factory()->published(Carbon::parse('2020-01-01'))->curatedAt(2)->create(['title' => 'second']);
        $first = Artwork::factory()->published(Carbon::parse('2020-01-01'))->curatedAt(1)->create(['title' => 'first']);
        $zero = Artwork::factory()->published(Carbon::parse('2020-01-01'))->curatedAt(0)->create(['title' => 'zero']);
        $unsetOld = Artwork::factory()->published(Carbon::parse('2021-05-01'))->create(['title' => 'unset-old']);

        $order = Artwork::query()->inDefaultOrder()->pluck('id')->all();

        $this->assertSame([$zero->id, $first->id, $second->id, $unsetNew->id, $unsetOld->id], $order);
    }

    public function test_among_equals_it_goes_by_first_published_then_created_then_newest_row(): void
    {
        Carbon::setTestNow('2026-01-01 00:00:00');
        $draftOld = Artwork::factory()->create(['title' => 'draft-old']);

        Carbon::setTestNow('2026-02-01 00:00:00');
        $draftNew = Artwork::factory()->create(['title' => 'draft-new']);

        Carbon::setTestNow('2026-03-01 00:00:00');
        $publishedEarly = Artwork::factory()->published(Carbon::parse('2026-01-15'))->create(['title' => 'early']);
        $publishedLate = Artwork::factory()->published(Carbon::parse('2026-02-15'))->create(['title' => 'late']);
        // Same first-published instant and same creation second: newest row wins.
        $tieA = Artwork::factory()->published(Carbon::parse('2026-02-15'))->create(['title' => 'tie-a']);
        $tieB = Artwork::factory()->published(Carbon::parse('2026-02-15'))->create(['title' => 'tie-b']);

        $order = Artwork::query()->inDefaultOrder()->pluck('id')->all();

        $this->assertSame([
            $tieB->id, $tieA->id, $publishedLate->id,   // 15 Feb, newest row first
            $publishedEarly->id,                         // 15 Jan
            $draftNew->id, $draftOld->id,                // never published: by creation
        ], $order);
    }

    public function test_the_default_order_applies_to_the_published_scope_and_is_stable_on_unpublish(): void
    {
        $older = Artwork::factory()->published(Carbon::parse('2025-01-01'))->create();
        $newer = Artwork::factory()->published(Carbon::parse('2026-01-01'))->create();

        $older->unpublish()->publish();

        $this->assertSame(
            [$newer->id, $older->id],
            Artwork::query()->published()->inDefaultOrder()->pluck('id')->all(),
            'republishing does not move a piece to the top',
        );
    }
}
