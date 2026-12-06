<?php

namespace Tests\Feature\Catalog;

use App\Enums\ActivityAction;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class ActivityRecorderTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_records_who_did_what_to_which_item(): void
    {
        $user = User::factory()->create();
        $artwork = Artwork::factory()->create();

        $entry = ActivityRecorder::record(ActivityAction::Published, $artwork, 'Put "Quiet Pond" on the site', $user);

        $row = DB::table('activity_log')->first();
        $this->assertSame($entry->id, $row->id);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame('published', $row->action);
        $this->assertSame('Artwork', $row->subject_type);
        $this->assertSame($artwork->id, $row->subject_id);
        $this->assertSame('Put "Quiet Pond" on the site', $row->summary);
        $this->assertNotNull($row->created_at);
        $this->assertSame(ActivityAction::Published, $entry->fresh()->action);
        $this->assertTrue($entry->fresh()->user->is($user));
    }

    public function test_the_actor_defaults_to_whoever_is_signed_in_or_nobody(): void
    {
        $user = User::factory()->create();

        ActivityRecorder::record(ActivityAction::Created, null, 'Nobody signed in');
        $this->actingAs($user);
        ActivityRecorder::record(ActivityAction::Created, null, 'Signed in');

        $this->assertSame([null, $user->id], ActivityLogEntry::query()->orderBy('id')->pluck('user_id')->all());
        $this->assertNull(ActivityLogEntry::query()->first()?->subject_type);
    }

    public function test_the_summary_is_made_short_flat_and_free_of_markup(): void
    {
        $long = str_repeat('word ', 200);
        $entry = ActivityRecorder::record(ActivityAction::Created, null, $long);
        $this->assertLessThanOrEqual(ActivityRecorder::MAX_SUMMARY, mb_strlen($entry->summary));
        $this->assertStringEndsWith('…', $entry->summary);

        $messy = ActivityRecorder::record(ActivityAction::Created, null, "  <script>x()</script><p>Two\n\n lines\t here</p> ");
        $this->assertSame('x()Two lines here', $messy->summary);

        $this->assertSame('', ActivityRecorder::record(ActivityAction::Created)->summary);
    }

    public function test_every_action_has_a_label_and_a_unique_stored_value(): void
    {
        $values = array_map(fn (ActivityAction $a) => $a->value, ActivityAction::cases());

        $this->assertSame($values, array_values(array_unique($values)));
        $this->assertCount(33, $values);
        foreach (ActivityAction::cases() as $action) {
            $this->assertNotSame('', $action->label());
            $this->assertLessThanOrEqual(60, strlen($action->value));
        }
    }

    public function test_entries_are_never_edited_or_deleted_through_the_model(): void
    {
        $entry = ActivityRecorder::record(ActivityAction::Created, null, 'x');

        try {
            $entry->update(['summary' => 'changed']);
            $this->fail('An entry was edited.');
        } catch (LogicException) {
            // expected
        }

        try {
            $entry->delete();
            $this->fail('An entry was deleted.');
        } catch (LogicException) {
            // expected
        }

        $this->assertSame('x', DB::table('activity_log')->value('summary'));
    }

    public function test_the_log_outlives_the_person(): void
    {
        $user = User::factory()->create();
        ActivityRecorder::record(ActivityAction::Created, null, 'x', $user);

        $user->delete();

        $this->assertNull(DB::table('activity_log')->value('user_id'));
        $this->assertDatabaseCount('activity_log', 1);
    }
}
