<?php

namespace Tests\Feature\Studio;

use App\Enums\ActivityAction;
use App\Http\Middleware\ConfirmSubmissions;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Subject;
use App\Models\User;
use Database\Seeders\SubjectSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The gallery's subjects inside Site settings (work package 10, D-070): add,
 * rename, move, remove and restore, the stable address, duplicates, the piece
 * counts, and that nothing is ever deleted for good (D-064).
 */
class SubjectsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/studio/site-settings/subjects';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SubjectSeeder::class);

        // These tests are written around the first four starting subjects,
        // with Whimsy last; the two added later (D-296) are set aside.
        DB::table('subjects')->whereIn('slug', ['florals', 'people'])->delete();

        $this->actingAs(User::factory()->administrator()->create());
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        return Subject::query()->inOrder()->pluck('name')->all();
    }

    private function subject(string $name): Subject
    {
        return Subject::withTrashed()->where('name', $name)->firstOrFail();
    }

    public function test_the_screen_lists_the_subjects_in_order_with_how_many_pieces_use_each(): void
    {
        $wildlife = $this->subject('Wildlife');
        Artwork::factory()->count(2)->create()->each(fn (Artwork $artwork) => $artwork->subjects()->attach($wildlife));
        // A piece in the trash is not counted.
        Artwork::factory()->trashed()->create()->subjects()->attach($wildlife);

        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page
            ->where('subjects.0.name', 'Landscapes')
            ->where('subjects.0.pieces', 0)
            ->where('subjects.1.name', 'Wildlife')
            ->where('subjects.1.pieces', 2)
            ->where('subjects.3.name', 'Whimsy')
            ->has('subjects', 4)
            ->has('removedSubjects', 0)
        );
    }

    public function test_adding_puts_the_subject_last_with_an_address_and_logs_it(): void
    {
        $this->post(self::BASE, ['name' => '  Birds   and  bees '])->assertRedirect();

        $this->assertSame(['Landscapes', 'Wildlife', 'Animals and Pets', 'Whimsy', 'Birds and bees'], $this->names());
        $this->assertSame('birds-and-bees', $this->subject('Birds and bees')->slug);

        $entry = ActivityLogEntry::query()->sole();
        $this->assertSame(ActivityAction::SettingsChanged, $entry->action);
        $this->assertSame('Subject', $entry->subject_type);
        $this->assertSame('Subjects: added “Birds and bees”', $entry->summary);
    }

    public function test_a_new_subject_goes_after_removed_ones_too(): void
    {
        $this->delete(self::BASE.'/'.$this->subject('Whimsy')->id);
        $this->post(self::BASE, ['name' => 'Birds']);
        $this->post(self::BASE.'/'.$this->subject('Whimsy')->id.'/restore');

        $this->assertSame(['Landscapes', 'Wildlife', 'Animals and Pets', 'Whimsy', 'Birds'], $this->names());
    }

    public function test_renaming_changes_the_name_and_never_the_address(): void
    {
        $subject = $this->subject('Whimsy');

        $this->put(self::BASE.'/'.$subject->id, ['name' => 'Fun things'])->assertRedirect();

        $subject->refresh();
        $this->assertSame('Fun things', $subject->name);
        $this->assertSame('whimsy', $subject->slug);
        $this->assertSame('Subjects: renamed “Whimsy” to “Fun things”', ActivityLogEntry::query()->sole()->summary);
    }

    public function test_changing_only_the_case_of_a_name_is_allowed_and_the_same_name_logs_nothing(): void
    {
        $subject = $this->subject('Wildlife');

        $this->put(self::BASE.'/'.$subject->id, ['name' => 'WILDLIFE'])->assertSessionHasNoErrors();
        $this->assertSame('WILDLIFE', $subject->refresh()->name);

        $before = ActivityLogEntry::query()->count();
        $this->put(self::BASE.'/'.$subject->id, ['name' => ' WILDLIFE '])->assertSessionHasNoErrors();
        $this->assertSame($before, ActivityLogEntry::query()->count());
    }

    public function test_a_name_in_use_is_refused_whatever_its_case_or_spacing(): void
    {
        foreach (['wildlife', ' WILDLIFE ', 'Animals   and Pets'] as $name) {
            $this->post(self::BASE, ['name' => $name])
                ->assertSessionHasErrors('name');
        }

        $this->post(self::BASE, ['name' => 'wildlife'])
            ->assertSessionHasErrors(['name' => 'You already have a subject called “Wildlife”.']);

        $this->put(self::BASE.'/'.$this->subject('Whimsy')->id, ['name' => 'wildlife'])
            ->assertSessionHasErrors(['name' => 'You already have a subject called “Wildlife”.']);

        $this->assertCount(4, $this->names());
        $this->assertSame(0, ActivityLogEntry::query()->count());
    }

    public function test_a_name_of_a_removed_subject_is_refused_and_the_removed_one_is_offered_back(): void
    {
        $removed = $this->subject('Whimsy');
        $this->delete(self::BASE.'/'.$removed->id);

        $this->post(self::BASE, ['name' => 'whimsy'])
            ->assertSessionHasErrors(['name' => '“Whimsy” was removed earlier. You can bring it back instead.', 'restore' => (string) $removed->id]);

        $this->put(self::BASE.'/'.$this->subject('Wildlife')->id, ['name' => 'Whimsy'])
            ->assertSessionHasErrors(['restore' => (string) $removed->id]);

        $this->assertSame(1, Subject::onlyTrashed()->count());
        $this->assertSame(1, Subject::withTrashed()->where('slug', 'whimsy')->count());
    }

    public function test_names_must_be_present_short_enough_and_plain(): void
    {
        $this->post(self::BASE, ['name' => ''])->assertSessionHasErrors(['name' => 'Type a name for the subject.']);
        $this->post(self::BASE, ['name' => '   '])->assertSessionHasErrors(['name' => 'Type a name for the subject.']);
        $this->post(self::BASE, ['name' => '<b></b>'])->assertSessionHasErrors(['name' => 'Type a name for the subject.']);
        $this->post(self::BASE, ['name' => str_repeat('x', 61)])->assertSessionHasErrors(['name' => "A subject's name can be up to 60 characters."]);
        $this->post(self::BASE, ['name' => ['a']])->assertSessionHasErrors('name');

        $this->post(self::BASE, ['name' => str_repeat('é', 60)])->assertSessionHasNoErrors();

        $this->post(self::BASE, ['name' => 'Sea <i>life</i>'])->assertSessionHasNoErrors();
        $this->assertContains('Sea life', $this->names());
    }

    public function test_moving_swaps_places_with_the_neighbour_and_stops_at_the_ends(): void
    {
        $wildlife = $this->subject('Wildlife');

        $this->post(self::BASE."/{$wildlife->id}/move", ['direction' => 'up'])->assertRedirect();
        $this->assertSame(['Wildlife', 'Landscapes', 'Animals and Pets', 'Whimsy'], $this->names());
        $this->assertSame('Subjects: moved “Wildlife” up', ActivityLogEntry::query()->sole()->summary);

        // Already first: nothing happens and nothing is logged.
        $this->post(self::BASE."/{$wildlife->id}/move", ['direction' => 'up']);
        $this->assertSame(['Wildlife', 'Landscapes', 'Animals and Pets', 'Whimsy'], $this->names());
        $this->assertSame(1, ActivityLogEntry::query()->count());

        $this->post(self::BASE.'/'.$this->subject('Whimsy')->id.'/move', ['direction' => 'down']);
        $this->assertSame(['Wildlife', 'Landscapes', 'Animals and Pets', 'Whimsy'], $this->names());

        $this->post(self::BASE."/{$wildlife->id}/move", ['direction' => 'down']);
        $this->assertSame(['Landscapes', 'Wildlife', 'Animals and Pets', 'Whimsy'], $this->names());
    }

    public function test_moving_is_exact_even_when_places_were_tied_or_gapped(): void
    {
        DB::table('subjects')->update(['sort_order' => 5]);
        $ids = Subject::query()->inOrder()->pluck('id')->all();

        $this->post(self::BASE."/{$ids[2]}/move", ['direction' => 'up']);

        $this->assertSame([$ids[0], $ids[2], $ids[1], $ids[3]], Subject::query()->inOrder()->pluck('id')->all());
        $this->assertSame([1, 2, 3, 4], Subject::query()->inOrder()->pluck('sort_order')->all());
    }

    public function test_a_bad_direction_is_refused(): void
    {
        $this->post(self::BASE.'/'.$this->subject('Wildlife')->id.'/move', ['direction' => 'sideways'])
            ->assertSessionHasErrors('direction');
    }

    public function test_removing_keeps_the_subject_and_its_pieces_links_and_restoring_brings_it_back_in_place(): void
    {
        $wildlife = $this->subject('Wildlife');
        $artwork = Artwork::factory()->create();
        $artwork->subjects()->attach($wildlife);

        $this->delete(self::BASE."/{$wildlife->id}")->assertRedirect();

        $this->assertSame(['Landscapes', 'Animals and Pets', 'Whimsy'], $this->names());
        $this->assertSame(1, DB::table('artwork_subject')->where('subject_id', $wildlife->id)->count(), 'the piece keeps its link');
        $this->get('/studio/site-settings')->assertInertia(fn (Assert $page) => $page
            ->has('subjects', 3)
            ->where('removedSubjects.0.name', 'Wildlife')
            ->where('removedSubjects.0.pieces', 1)
        );

        $this->post(self::BASE."/{$wildlife->id}/restore")->assertRedirect();

        $this->assertSame(['Landscapes', 'Wildlife', 'Animals and Pets', 'Whimsy'], $this->names());
        $this->assertSame('wildlife', $wildlife->refresh()->slug);
        $this->assertSame(1, $wildlife->artworks()->count());

        $this->assertSame(
            ['Subjects: removed “Wildlife”', 'Subjects: brought back “Wildlife”'],
            ActivityLogEntry::query()->orderBy('id')->pluck('summary')->all(),
        );
    }

    public function test_nothing_is_ever_deleted_for_good(): void
    {
        $subject = $this->subject('Wildlife');

        $this->delete(self::BASE."/{$subject->id}");

        $this->assertDatabaseHas('subjects', ['id' => $subject->id]);
        $this->assertNotNull(DB::table('subjects')->where('id', $subject->id)->value('deleted_at'));

        // Removing it again, or restoring one that is showing, changes nothing.
        $this->delete(self::BASE."/{$subject->id}")->assertNotFound();
        $this->post(self::BASE.'/'.$this->subject('Whimsy')->id.'/restore')->assertRedirect();
        $this->assertCount(3, $this->names());
        $this->assertSame(1, ActivityLogEntry::query()->count(), 'only the removal is logged: restoring a subject that is showing changes nothing');
    }

    public function test_moving_removing_and_bringing_back_confirm_what_was_done(): void
    {
        // The screen shows "moved", "was removed" and "is back" only when
        // the answer confirms it (ConfirmSubmissions, D-111).
        $wildlife = $this->subject('Wildlife');

        foreach ([
            ['post', self::BASE."/{$wildlife->id}/move", ['direction' => 'up']],
            ['delete', self::BASE."/{$wildlife->id}", []],
            ['post', self::BASE."/{$wildlife->id}/restore", []],
        ] as [$method, $url, $data]) {
            $id = (string) Str::uuid();

            $response = $this->withHeader(ConfirmSubmissions::HEADER, $id)
                ->from('/studio/site-settings')
                ->{$method}($url, $data)
                ->assertRedirect('/studio/site-settings')
                ->assertSessionHasNoErrors();

            $this->assertSame($id, $response->getCookie(ConfirmSubmissions::COOKIE, decrypt: false)?->getValue(), "{$method} {$url}");
        }

        // A refused move is not confirmed.
        $this->withHeader(ConfirmSubmissions::HEADER, (string) Str::uuid())
            ->from('/studio/site-settings')
            ->post(self::BASE."/{$wildlife->id}/move", ['direction' => 'sideways'])
            ->assertSessionHasErrors('direction')
            ->assertCookieMissing(ConfirmSubmissions::COOKIE);
    }

    public function test_an_editor_cannot_change_subjects(): void
    {
        $this->actingAs(User::factory()->editor()->create());
        $wildlife = $this->subject('Wildlife');

        $this->post(self::BASE, ['name' => 'Birds'])->assertForbidden();
        $this->put(self::BASE."/{$wildlife->id}", ['name' => 'Birds'])->assertForbidden();
        $this->post(self::BASE."/{$wildlife->id}/move", ['direction' => 'up'])->assertForbidden();
        $this->delete(self::BASE."/{$wildlife->id}")->assertForbidden();
        $this->post(self::BASE."/{$wildlife->id}/restore")->assertForbidden();

        $this->assertSame(['Landscapes', 'Wildlife', 'Animals and Pets', 'Whimsy'], $this->names());
        $this->assertSame(0, ActivityLogEntry::query()->count());
    }

    public function test_the_seeder_does_not_undo_what_was_done_here(): void
    {
        $this->delete(self::BASE.'/'.$this->subject('Whimsy')->id);
        $this->put(self::BASE.'/'.$this->subject('Wildlife')->id, ['name' => 'Birds']);

        $this->seed(SubjectSeeder::class);

        // It adds what has never existed (here the two set aside in setUp),
        // and leaves the rename and the removal as they are.
        $this->assertSame(['Landscapes', 'Birds', 'Animals and Pets', 'Florals', 'People'], $this->names());
        $this->assertSame(6, Subject::withTrashed()->count());
    }
}
