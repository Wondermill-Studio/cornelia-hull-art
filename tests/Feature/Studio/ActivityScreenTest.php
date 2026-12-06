<?php

namespace Tests\Feature\Studio;

use App\Enums\ActivityAction;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Page;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The Activity screen (work package 13): read-only, newest first, paginated,
 * with who, what and a link to the item when its screen exists.
 */
class ActivityScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->administrator()->create(['name' => 'Cornelia Hull']);
        $this->actingAs($this->admin);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function entry(array $attributes = []): ActivityLogEntry
    {
        return ActivityLogEntry::factory()->create([
            'user_id' => $this->admin->id,
            'action' => ActivityAction::Created,
            'subject_type' => null,
            'subject_id' => null,
            'summary' => 'Something',
            ...$attributes,
        ]);
    }

    public function test_it_is_empty_until_something_happens(): void
    {
        $this->get('/studio/activity')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('studio/activity')
            ->has('entries', 0)
            ->where('hasAny', false)
            ->where('paging.total', 0)
        );
    }

    public function test_entries_come_newest_first_with_who_and_what(): void
    {
        $this->entry(['summary' => 'Oldest', 'created_at' => Carbon::parse('2026-12-01 09:00:00')]);
        $this->entry(['summary' => 'Newest', 'action' => ActivityAction::Published, 'created_at' => Carbon::parse('2026-12-03 15:42:00')]);
        $this->entry(['summary' => 'Middle', 'created_at' => Carbon::parse('2026-12-02 12:00:00')]);

        $this->get('/studio/activity')->assertInertia(fn (Assert $page) => $page
            ->where('entries.0.summary', 'Newest')
            ->where('entries.0.actionLabel', 'Put on the site')
            ->where('entries.0.who', ['name' => 'Cornelia Hull', 'note' => null])
            ->where('entries.1.summary', 'Middle')
            ->where('entries.2.summary', 'Oldest')
            ->where('hasAny', true)
        );
    }

    public function test_entries_of_the_same_moment_keep_a_steady_order(): void
    {
        $at = Carbon::parse('2026-12-03 10:00:00');
        $first = $this->entry(['summary' => 'First', 'created_at' => $at]);
        $second = $this->entry(['summary' => 'Second', 'created_at' => $at]);

        $this->get('/studio/activity')->assertInertia(fn (Assert $page) => $page
            ->where('entries.0.id', $second->id)
            ->where('entries.1.id', $first->id)
        );
    }

    public function test_the_system_a_disabled_person_and_a_missing_person_all_show_sensibly(): void
    {
        $gone = User::factory()->disabled()->create(['name' => 'Sam Gone']);
        $this->entry(['summary' => 'By the system', 'user_id' => null, 'created_at' => now()->subMinutes(3)]);
        $this->entry(['summary' => 'By Sam', 'user_id' => $gone->id, 'created_at' => now()->subMinutes(2)]);

        $this->get('/studio/activity')->assertInertia(fn (Assert $page) => $page
            ->where('entries.0.who', ['name' => 'Sam Gone', 'note' => 'This person can no longer sign in'])
            ->where('entries.1.who', ['name' => 'The system', 'note' => null])
        );
    }

    public function test_an_entry_links_to_its_screen_while_that_screen_exists(): void
    {
        $page = Page::factory()->create();
        $trashed = Page::factory()->trashed()->create();
        $subject = Subject::factory()->create();
        $this->entry(['summary' => 'Page', 'subject_type' => 'Page', 'subject_id' => $page->id, 'created_at' => now()->subMinutes(5)]);
        $this->entry(['summary' => 'Trashed page', 'subject_type' => 'Page', 'subject_id' => $trashed->id, 'created_at' => now()->subMinutes(4)]);
        $this->entry(['summary' => 'Missing page', 'subject_type' => 'Page', 'subject_id' => 99999, 'created_at' => now()->subMinutes(3)]);
        $this->entry(['summary' => 'Subject', 'subject_type' => 'Subject', 'subject_id' => $subject->id, 'created_at' => now()->subMinutes(2)]);
        $this->entry(['summary' => 'Unknown kind', 'subject_type' => 'Commission', 'subject_id' => 1, 'created_at' => now()->subMinute()]);
        $this->entry(['summary' => 'No item', 'created_at' => now()]);

        $this->get('/studio/activity')->assertInertia(fn (Assert $inertia) => $inertia
            ->where('entries.5.url', route('studio.pages.edit', $page))
            ->where('entries.4.url', null)
            ->where('entries.3.url', null)
            ->where('entries.2.url', route('studio.site-settings'))
            ->where('entries.1.url', null)
            ->where('entries.0.url', null)
        );
    }

    public function test_an_artwork_entry_links_to_the_piece_while_it_is_out_of_the_trash(): void
    {
        $piece = Artwork::factory()->create();
        $trashed = Artwork::factory()->trashed()->create();
        $this->entry(['summary' => 'Piece', 'subject_type' => 'Artwork', 'subject_id' => $piece->id, 'created_at' => now()->subMinute()]);
        $this->entry(['summary' => 'Trashed piece', 'subject_type' => 'Artwork', 'subject_id' => $trashed->id, 'created_at' => now()]);

        $this->get('/studio/activity')->assertInertia(fn (Assert $inertia) => $inertia
            ->where('entries.1.url', route('studio.artwork.edit', $piece))
            ->where('entries.0.url', null)
        );
    }

    public function test_it_is_paginated_twenty_five_to_a_page(): void
    {
        foreach (range(1, 30) as $number) {
            $this->entry(['summary' => "Entry {$number}", 'created_at' => now()->subMinutes(100 - $number)]);
        }

        $this->get('/studio/activity')->assertInertia(fn (Assert $page) => $page
            ->has('entries', 25)
            ->where('entries.0.summary', 'Entry 30')
            ->where('paging.total', 30)
            ->where('paging.from', 1)
            ->where('paging.to', 25)
            ->where('paging.lastPage', 2)
            ->where('paging.previousUrl', null)
            ->where('paging.nextUrl', url('/studio/activity?page=2'))
        );

        $this->get('/studio/activity?page=2')->assertInertia(fn (Assert $page) => $page
            ->has('entries', 5)
            ->where('entries.0.summary', 'Entry 5')
            ->where('paging.from', 26)
            ->where('paging.nextUrl', null)
        );
    }

    public function test_it_can_be_narrowed_to_a_person_or_the_system_and_to_a_kind_of_change(): void
    {
        $other = User::factory()->create(['name' => 'Ada Other']);
        $this->entry(['summary' => 'Mine, created', 'created_at' => now()->subMinutes(4)]);
        $this->entry(['summary' => 'Mine, published', 'action' => ActivityAction::Published, 'created_at' => now()->subMinutes(3)]);
        $this->entry(['summary' => 'Ada, created', 'user_id' => $other->id, 'created_at' => now()->subMinutes(2)]);
        $this->entry(['summary' => 'System, created', 'user_id' => null, 'created_at' => now()->subMinute()]);

        $summaries = fn (string $query) => collect($this->get("/studio/activity{$query}")->viewData('page')['props']['entries'])->pluck('summary')->all();

        $this->assertSame(['System, created', 'Ada, created', 'Mine, published', 'Mine, created'], $summaries(''));
        $this->assertSame(['Mine, published', 'Mine, created'], $summaries("?person={$this->admin->id}"));
        $this->assertSame(['Ada, created'], $summaries("?person={$other->id}"));
        $this->assertSame(['System, created'], $summaries('?person=system'));
        $this->assertSame(['Mine, published'], $summaries('?action=published'));
        $this->assertSame(['Mine, published'], $summaries("?person={$this->admin->id}&action=published"));
        $this->assertSame([], $summaries('?person=system&action=published'));

        // Nonsense in the address is ignored, not an error.
        $this->assertCount(4, $summaries('?person=abc&action=nonsense'));
        $this->assertCount(4, $summaries('?person[]=1&action[]=x'));

        $this->get('/studio/activity')->assertInertia(fn (Assert $page) => $page
            ->where('people.people', fn ($people) => collect($people)->pluck('name')->all() === ['Ada Other', 'Cornelia Hull'])
            ->where('people.system', true)
            ->has('actions', count(ActivityAction::cases()))
        );
    }

    public function test_the_filters_are_kept_across_pages(): void
    {
        foreach (range(1, 27) as $number) {
            $this->entry(['action' => ActivityAction::Published, 'created_at' => now()->subMinutes(100 - $number)]);
        }
        $this->entry();

        $this->get('/studio/activity?action=published')->assertInertia(fn (Assert $page) => $page
            ->where('paging.total', 27)
            ->where('paging.nextUrl', url('/studio/activity?action=published&page=2'))
            ->where('filters.action', 'published')
        );
    }

    public function test_an_editor_cannot_see_it_and_nothing_changes_the_log(): void
    {
        $this->entry();

        $this->actingAs(User::factory()->editor()->create())->get('/studio/activity')->assertForbidden();

        // It is read-only: no route changes or removes an entry, and the model refuses.
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->actingAs($this->admin)->{$method}('/studio/activity')->assertStatus(405);
        }
        $this->assertSame(1, ActivityLogEntry::query()->count());
    }
}
