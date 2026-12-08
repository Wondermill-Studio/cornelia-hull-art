<?php

namespace Tests\Feature\Studio;

use App\Enums\ActivityAction;
use App\Http\Controllers\Studio\InquiryController;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Inquiry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The studio's Messages screen (D-150): who may read visitors' messages,
 * the list and its count, one message, marking it answered and taking that
 * back, and what the activity log says.
 */
class InquiriesScreenTest extends TestCase
{
    use RefreshDatabase;

    private function administrator(): User
    {
        return User::factory()->administrator()->create();
    }

    // Who ---------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function roles(): array
    {
        return [
            'owner' => ['owner', true],
            'administrator (the artist)' => ['administrator', true],
            'editor' => ['editor', false],
        ];
    }

    #[DataProvider('roles')]
    public function test_owners_and_administrators_read_messages_and_editors_do_not(string $role, bool $allowed): void
    {
        $inquiry = Inquiry::factory()->create();
        $user = User::factory()->{$role}()->create();

        foreach ([
            ['get', '/studio/messages'],
            ['get', "/studio/messages/{$inquiry->id}"],
            ['post', "/studio/messages/{$inquiry->id}/answered"],
            ['post', "/studio/messages/{$inquiry->id}/not-answered"],
        ] as [$method, $url]) {
            $response = $this->actingAs($user)->{$method}($url);

            $allowed
                ? $this->assertLessThan(400, $response->getStatusCode(), "{$method} {$url}")
                : $response->assertForbidden();
        }

        $this->actingAs($user)->get('/studio')->assertInertia(fn (Assert $page) => $allowed
            ? $page->where('messages.waiting', 1)->where('auth.permissions.manageInquiries', true)
            : $page->where('messages', null)->where('auth.permissions.manageInquiries', false));

        if (! $allowed) {
            $this->assertNull($inquiry->refresh()->handled_at);
            $this->assertSame(0, ActivityLogEntry::query()->count());
        }
    }

    public function test_nobody_signed_out_reaches_a_message(): void
    {
        $inquiry = Inquiry::factory()->create();

        $this->get('/studio/messages')->assertRedirect(route('login'));
        $this->get("/studio/messages/{$inquiry->id}")->assertRedirect(route('login'));
        $this->post("/studio/messages/{$inquiry->id}/answered")->assertRedirect(route('login'));
        $this->assertNull($inquiry->refresh()->handled_at);
    }

    public function test_a_disabled_account_reaches_no_message_and_changes_none(): void
    {
        $inquiry = Inquiry::factory()->create(['name' => 'Private Person-Unique']);
        $disabled = User::factory()->owner()->disabled()->create();

        foreach ([
            ['get', '/studio/messages'],
            ['get', "/studio/messages/{$inquiry->id}"],
            ['post', "/studio/messages/{$inquiry->id}/answered"],
        ] as [$method, $url]) {
            $response = $this->actingAs($disabled)->{$method}($url);

            $this->assertContains($response->getStatusCode(), [302, 401, 403], "{$method} {$url}");
            $this->assertStringNotContainsString('Private Person-Unique', (string) $response->getContent());
        }

        $this->assertNull($inquiry->refresh()->handled_at);
        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::InquiryHandled)->count());
    }

    // The list -----------------------------------------------------------------

    public function test_an_empty_list_says_so(): void
    {
        $this->actingAs($this->administrator())->get('/studio/messages')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('studio/inquiries/index')
            ->where('inquiries', [])
            ->where('waiting', 0)
            ->where('hasAny', false)
        );
    }

    public function test_the_list_is_newest_first_with_the_number_waiting(): void
    {
        $this->travelTo(now()->startOfMinute());
        $piece = Artwork::factory()->published()->create(['title' => 'Heron at dawn']);

        $old = Inquiry::factory()->handled()->create(['name' => 'Old Answered', 'created_at' => now()->subDays(3)]);
        $middle = Inquiry::factory()->create(['name' => 'Middle Waiting', 'created_at' => now()->subDay(), 'artwork_id' => $piece->id]);
        $new = Inquiry::factory()->create([
            'name' => 'New Waiting',
            'created_at' => now()->subHour(),
            'message' => "First line\n\nSecond line ".str_repeat('long ', 60),
        ]);

        $this->actingAs($this->administrator())->get('/studio/messages')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('inquiries', 3)
            ->where('inquiries.0.id', $new->id)
            ->where('inquiries.0.name', 'New Waiting')
            ->where('inquiries.0.handled', false)
            ->where('inquiries.0.piece', null)
            ->where('inquiries.0.excerpt', fn (string $excerpt) => str_starts_with($excerpt, 'First line Second line long') && mb_strlen($excerpt) <= InquiryController::EXCERPT + 1 && str_ends_with($excerpt, '…'))
            ->where('inquiries.1.id', $middle->id)
            ->where('inquiries.1.piece', 'Heron at dawn')
            ->where('inquiries.2.id', $old->id)
            ->where('inquiries.2.handled', true)
            ->where('waiting', 2)
            ->where('show', 'all')
            ->where('hasAny', true)
            // The list carries no email address: that is on the message itself.
            ->missing('inquiries.0.email')
        );
    }

    public function test_the_list_can_show_only_those_waiting_and_pages_at_twenty_five(): void
    {
        Inquiry::factory()->count(27)->create();
        Inquiry::factory()->count(3)->handled()->create();
        $admin = $this->administrator();

        $this->actingAs($admin)->get('/studio/messages?show=waiting')->assertInertia(fn (Assert $page) => $page
            ->has('inquiries', 25)
            ->where('paging.total', 27)
            ->where('paging.lastPage', 2)
            ->where('paging.nextUrl', fn (string $url) => str_contains($url, 'show=waiting') && str_contains($url, 'page=2'))
            ->where('show', 'waiting')
            ->where('waiting', 27)
        );

        $this->actingAs($admin)->get('/studio/messages?show=waiting&page=2')->assertInertia(fn (Assert $page) => $page->has('inquiries', 2));
        $this->actingAs($admin)->get('/studio/messages')->assertInertia(fn (Assert $page) => $page->where('paging.total', 30));
        // Anything else in `show` is the whole list.
        $this->actingAs($admin)->get('/studio/messages?show=<script>')->assertInertia(fn (Assert $page) => $page->where('show', 'all')->where('paging.total', 30));
    }

    // One message ----------------------------------------------------------------

    public function test_a_message_is_sent_to_the_screen_as_the_plain_text_typed(): void
    {
        $nasty = "<script>alert(1)</script>\n<img src=x onerror=alert(2)>";
        $piece = Artwork::factory()->published()->create(['title' => 'Heron at dawn']);
        $inquiry = Inquiry::factory()->create(['name' => 'Ann <b>Smith</b>', 'email' => 'ann@example.test', 'message' => $nasty, 'artwork_id' => $piece->id]);

        $response = $this->actingAs($this->administrator())->get("/studio/messages/{$inquiry->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('studio/inquiries/show')
            ->where('inquiry.name', 'Ann <b>Smith</b>')
            ->where('inquiry.email', 'ann@example.test')
            ->where('inquiry.message', $nasty)
            ->where('inquiry.handled', false)
            ->where('inquiry.handledAt', null)
            ->where('inquiry.piece.title', 'Heron at dawn')
            ->where('inquiry.piece.url', route('studio.artwork.edit', $piece->id))
            ->where('inquiry.piece.trashed', false)
        );

        // In the page as sent, the markup is data, escaped: never a tag.
        $html = (string) $response->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<b>Smith</b>', $html);
    }

    public function test_a_message_about_a_piece_now_in_the_trash_names_it_without_a_link(): void
    {
        $piece = Artwork::factory()->published()->create(['title' => 'Gone heron']);
        $inquiry = Inquiry::factory()->create(['artwork_id' => $piece->id]);
        $piece->delete();

        $this->actingAs($this->administrator())->get("/studio/messages/{$inquiry->id}")->assertInertia(fn (Assert $page) => $page
            ->where('inquiry.piece.title', 'Gone heron')
            ->where('inquiry.piece.url', null)
            ->where('inquiry.piece.trashed', true)
        );
    }

    public function test_an_unknown_message_is_not_found(): void
    {
        $admin = $this->administrator();

        $this->actingAs($admin)->get('/studio/messages/999999')->assertNotFound();
        $this->actingAs($admin)->post('/studio/messages/999999/answered')->assertNotFound();
        $this->actingAs($admin)->get('/studio/messages/abc')->assertNotFound();
    }

    // Answered, and not ------------------------------------------------------------

    public function test_marking_answered_and_taking_it_back_are_each_logged_once_without_the_message(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = $this->administrator();
        $inquiry = Inquiry::factory()->create(['name' => 'Vera Visitor', 'email' => 'vera@example.test', 'message' => 'SECRETMESSAGEWORDS']);

        $this->actingAs($admin)->post("/studio/messages/{$inquiry->id}/answered")->assertRedirect("/studio/messages/{$inquiry->id}");
        $this->assertTrue(now()->equalTo($inquiry->refresh()->handled_at));

        // Again changes nothing and logs nothing more.
        $this->travel(5)->minutes();
        $this->actingAs($admin)->post("/studio/messages/{$inquiry->id}/answered")->assertRedirect();
        $this->assertTrue(now()->subMinutes(5)->equalTo($inquiry->refresh()->handled_at));

        $this->actingAs($admin)->get('/studio/messages')->assertInertia(fn (Assert $page) => $page->where('waiting', 0)->where('inquiries.0.handled', true));
        $this->actingAs($admin)->get('/studio')->assertInertia(fn (Assert $page) => $page->where('messages.waiting', 0));

        $this->actingAs($admin)->post("/studio/messages/{$inquiry->id}/not-answered")->assertRedirect("/studio/messages/{$inquiry->id}");
        $this->assertNull($inquiry->refresh()->handled_at);
        $this->actingAs($admin)->post("/studio/messages/{$inquiry->id}/not-answered")->assertRedirect();

        $entries = ActivityLogEntry::query()->orderBy('id')->get();
        $this->assertSame([ActivityAction::InquiryHandled, ActivityAction::InquiryReopened], $entries->pluck('action')->all());

        foreach ($entries as $entry) {
            $this->assertSame($admin->id, $entry->user_id);
            $this->assertSame('Inquiry', $entry->subject_type);
            $this->assertSame($inquiry->id, $entry->subject_id);
            $this->assertSame('Message from Vera Visitor', $entry->summary);
            $this->assertStringNotContainsString('SECRETMESSAGEWORDS', $entry->summary);
            $this->assertStringNotContainsString('vera@example.test', $entry->summary);
        }

        // The log's line leads to the message.
        $this->actingAs($admin)->get('/studio/activity')->assertInertia(fn (Assert $page) => $page
            ->where('entries.0.actionLabel', 'Marked a message as not answered')
            ->where('entries.0.url', route('studio.inquiries.show', $inquiry->id))
            ->where('entries.1.actionLabel', 'Marked a message as answered')
        );
    }

    /**
     * Two people press "Mark as answered" at the same moment: the second
     * request read the message while it was still waiting. The change is
     * one conditional update, so it is made and logged once.
     */
    public function test_marking_is_made_and_logged_once_when_someone_else_marked_it_a_moment_before(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = $this->administrator();
        $inquiry = Inquiry::factory()->create();
        $first = now()->subSeconds(2);

        // The other person's request lands between this one reading the
        // message and writing to it.
        Inquiry::retrieved(function (Inquiry $read) use ($first): void {
            DB::table('inquiries')->where('id', $read->id)->whereNull('handled_at')->update(['handled_at' => $first]);
        });

        $this->actingAs($admin)->post("/studio/messages/{$inquiry->id}/answered")->assertRedirect("/studio/messages/{$inquiry->id}");
        Inquiry::flushEventListeners();

        $this->assertSame($first->toDateTimeString(), DB::table('inquiries')->where('id', $inquiry->id)->value('handled_at'), 'the first mark stands');
        $this->assertSame(0, ActivityLogEntry::query()->count(), 'the second request logs nothing');

        // And the same the other way round.
        Inquiry::retrieved(function (Inquiry $read): void {
            DB::table('inquiries')->where('id', $read->id)->update(['handled_at' => null]);
        });

        $this->actingAs($admin)->post("/studio/messages/{$inquiry->id}/not-answered")->assertRedirect();
        Inquiry::flushEventListeners();

        $this->assertNull($inquiry->refresh()->handled_at);
        $this->assertSame(0, ActivityLogEntry::query()->count());
    }

    public function test_marking_never_changes_what_the_visitor_wrote(): void
    {
        $inquiry = Inquiry::factory()->create(['name' => 'Vera', 'email' => 'vera@example.test', 'message' => 'As typed']);
        $before = (array) DB::table('inquiries')->where('id', $inquiry->id)->first(['name', 'email', 'message', 'artwork_id', 'created_at']);

        $this->actingAs($this->administrator())->post("/studio/messages/{$inquiry->id}/answered", ['name' => 'Changed', 'message' => 'Changed', 'email' => 'changed@example.test']);

        $this->assertSame($before, (array) DB::table('inquiries')->where('id', $inquiry->id)->first(['name', 'email', 'message', 'artwork_id', 'created_at']));
    }

    // Nothing is deleted --------------------------------------------------------------

    public function test_a_message_cannot_be_deleted_and_no_route_tries(): void
    {
        $inquiry = Inquiry::factory()->create();
        $admin = $this->administrator();

        $this->actingAs($admin)->delete("/studio/messages/{$inquiry->id}")->assertStatus(405);
        $this->actingAs($admin)->put("/studio/messages/{$inquiry->id}")->assertStatus(405);
        $this->actingAs($admin)->patch("/studio/messages/{$inquiry->id}")->assertStatus(405);
        $this->assertDatabaseHas('inquiries', ['id' => $inquiry->id]);

        $this->expectException(LogicException::class);
        $inquiry->delete();
    }

    public function test_a_message_outlives_the_piece_it_was_about(): void
    {
        $piece = Artwork::factory()->published()->create();
        $inquiry = Inquiry::factory()->create(['artwork_id' => $piece->id]);

        // Pieces are only ever trashed; if a row did go, the message stays.
        DB::table('artworks')->where('id', $piece->id)->delete();

        $this->assertNull($inquiry->refresh()->artwork_id);
    }

    // Home -------------------------------------------------------------------------

    public function test_home_counts_only_messages_waiting_for_an_answer(): void
    {
        Inquiry::factory()->count(3)->create();
        Inquiry::factory()->count(2)->handled()->create();

        $this->actingAs($this->administrator())->get('/studio')->assertInertia(fn (Assert $page) => $page->where('messages.waiting', 3));
    }
}
