<?php

namespace Tests\Feature\Studio;

use App\Enums\ActivityAction;
use App\Enums\PageStatus;
use App\Models\Page;
use App\Models\User;
use App\Saving\PageForm;
use App\Saving\RecordSaver;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The save contract (D-082, plan section 7) as the page editor uses it:
 * the envelope, every kind of answer, idempotent save ids, the version
 * check, draft and publish validation, and publishing as its own action.
 */
class PageSaveTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->editor = User::factory()->editor()->create();
    }

    /**
     * @param  array<string, mixed>  $values
     * @return TestResponse<Response>
     */
    private function saveAs(?User $user, Page $page, array $values, ?int $lockVersion = null, ?string $saveId = null): TestResponse
    {
        if ($user !== null) {
            $this->actingAs($user);
        }

        return $this->putJson("/studio/pages/{$page->id}", [
            'save_id' => $saveId ?? (string) Str::uuid(),
            'lock_version' => $lockVersion ?? $page->lock_version,
            'values' => $values,
        ]);
    }

    /**
     * The whole state as the editor sends it: what is stored, with $changes.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function values(Page $page, array $changes): array
    {
        return [...app(PageForm::class)->values(Page::withTrashed()->findOrFail($page->id)), ...$changes];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Page $page): array
    {
        return (array) DB::table('pages')->where('id', $page->id)->first();
    }

    public function test_the_editor_receives_the_stored_state_and_its_version(): void
    {
        $page = Page::factory()->create(['title' => 'About me', 'intro' => null, 'body' => '<p>Hello</p>', 'meta_description' => null]);

        $this->actingAs($this->editor)
            ->get("/studio/pages/{$page->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $inertia) => $inertia
                ->component('studio/pages/edit')
                ->where('page.id', $page->id)
                ->where('page.lock_version', 0)
                ->where('page.values', ['title' => 'About me', 'intro' => '', 'body' => '<p>Hello</p>', 'meta_description' => '', 'pictures' => [], 'removed_pictures' => []])
                ->where('page.status', 'draft')
                ->where('page.status_label', 'Draft')
                ->where('page.slug', null)
                ->where('page.isSystem', false)
                ->where('limits.title', 120)
                ->where('limits.body', PageForm::BODY_MAX)
                ->where('limits.metaDescription', PageForm::META_DESCRIPTION_MAX)
                ->where('page.photo_details', ['photos' => [], 'removed' => []])
                ->where('page.preview', [['type' => 'text', 'html' => '<p>Hello</p>']]));
    }

    public function test_a_save_stores_the_whole_state_and_answers_with_the_cleaned_values_and_new_version(): void
    {
        $page = Page::factory()->create(['title' => 'Old', 'intro' => 'Old intro', 'body' => null, 'meta_description' => null]);
        $saveId = (string) Str::uuid();

        $this->saveAs($this->editor, $page, $this->values($page, ['title' => '  New title  ', 'intro' => '']), saveId: $saveId)
            ->assertOk()
            ->assertExactJson([
                'outcome' => 'saved',
                'record' => [
                    'lock_version' => 1,
                    'values' => ['title' => 'New title', 'intro' => '', 'body' => '', 'meta_description' => '', 'pictures' => [], 'removed_pictures' => []],
                    'status' => 'draft',
                    'status_label' => 'Draft',
                    'slug' => null,
                    'photo_details' => ['photos' => [], 'removed' => []],
                    'preview' => [],
                ],
            ]);

        $row = $this->row($page);
        $this->assertSame('New title', $row['title']);
        $this->assertNull($row['intro']);
        $this->assertSame(1, (int) $row['lock_version']);
        $this->assertSame($saveId, $row['last_save_id']);
    }

    public function test_a_save_with_a_save_id_already_applied_is_answered_as_saved_and_not_applied_twice(): void
    {
        $page = Page::factory()->create(['title' => 'Start']);
        $saveId = (string) Str::uuid();

        $this->saveAs($this->editor, $page, $this->values($page, ['title' => 'Once', 'intro' => '']), 0, $saveId)->assertOk();
        $after = $this->row($page);
        $this->travel(5)->minutes();

        // The same save again, as a queue sends it when the first answer
        // was lost: same id, same version.
        $this->saveAs($this->editor, $page, $this->values($page, ['title' => 'Once', 'intro' => '']), 0, $saveId)
            ->assertOk()
            ->assertJsonPath('outcome', 'saved')
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('record.lock_version', 1)
            ->assertJsonPath('record.values.title', 'Once');

        $this->assertSame($after, $this->row($page), 'Nothing was written the second time.');
    }

    public function test_an_upper_case_save_id_is_the_same_save(): void
    {
        $page = Page::factory()->create(['title' => 'Start']);
        $saveId = (string) Str::uuid();

        $this->saveAs($this->editor, $page, $this->values($page, ['title' => 'Once', 'intro' => '']), 0, $saveId)->assertOk();
        $this->saveAs($this->editor, $page, $this->values($page, ['title' => 'Once', 'intro' => '']), 0, Str::upper($saveId))
            ->assertOk()
            ->assertJsonPath('replayed', true);
    }

    public function test_a_save_based_on_an_old_version_writes_nothing_and_answers_with_the_current_state(): void
    {
        $page = Page::factory()->create(['title' => 'Start', 'intro' => 'Intro', 'body' => null, 'meta_description' => null]);
        $this->saveAs($this->editor, $page, $this->values($page, ['title' => 'From the other tab', 'intro' => 'Intro']), 0)->assertOk();
        $before = $this->row($page);

        $this->saveAs($this->editor, $page, $this->values($page, ['title' => 'From this tab', 'intro' => 'Mine']), 0)
            ->assertStatus(409)
            ->assertExactJson([
                'outcome' => 'conflict',
                'message' => 'This was changed somewhere else.',
                'record' => [
                    'lock_version' => 1,
                    'values' => ['title' => 'From the other tab', 'intro' => 'Intro', 'body' => '', 'meta_description' => '', 'pictures' => [], 'removed_pictures' => []],
                    'status' => 'draft',
                    'status_label' => 'Draft',
                    'slug' => null,
                    'photo_details' => ['photos' => [], 'removed' => []],
                    'preview' => [],
                ],
            ]);

        $this->assertSame($before, $this->row($page));
    }

    public function test_an_old_save_id_after_a_newer_save_is_a_conflict_not_a_replay(): void
    {
        $page = Page::factory()->create(['title' => 'Start']);
        $first = (string) Str::uuid();

        $this->saveAs($this->editor, $page, $this->values($page, ['title' => 'First', 'intro' => '']), 0, $first)->assertOk();
        $this->saveAs($this->editor, $page, $this->values($page, ['title' => 'Second', 'intro' => '']), 1)->assertOk();

        $this->saveAs($this->editor, $page, $this->values($page, ['title' => 'First', 'intro' => '']), 0, $first)->assertStatus(409);
        $this->assertSame('Second', $page->fresh()?->title);
    }

    public function test_a_draft_saves_its_valid_fields_and_says_which_were_not_saved(): void
    {
        $page = Page::factory()->create(['title' => 'Kept title', 'intro' => 'Old intro', 'body' => null, 'meta_description' => null]);
        $tooLong = str_repeat('a', 121);

        $this->saveAs($this->editor, $page, $this->values($page, ['title' => $tooLong, 'intro' => 'New intro']))
            ->assertStatus(422)
            ->assertExactJson([
                'outcome' => 'invalid',
                'message' => 'Some of this was saved. Check the highlighted fields.',
                'errors' => ['title' => ['Keep the title to 120 characters or fewer.']],
                'saved_fields' => ['intro', 'body', 'meta_description', 'pictures', 'removed_pictures'],
                'unsaved_fields' => ['title'],
                'record' => [
                    'lock_version' => 1,
                    'values' => ['title' => 'Kept title', 'intro' => 'New intro', 'body' => '', 'meta_description' => '', 'pictures' => [], 'removed_pictures' => []],
                    'status' => 'draft',
                    'status_label' => 'Draft',
                    'slug' => null,
                    'photo_details' => ['photos' => [], 'removed' => []],
                    'preview' => [],
                ],
            ]);

        $this->assertSame('Kept title', $page->fresh()?->title);
        $this->assertSame('New intro', $page->fresh()?->intro);
    }

    public function test_a_draft_may_be_saved_without_a_title(): void
    {
        $page = Page::factory()->create(['title' => 'Something']);

        $this->saveAs($this->editor, $page, $this->values($page, ['title' => '', 'intro' => 'Only an intro']))
            ->assertOk()
            ->assertJsonPath('record.values.title', '');

        $this->assertSame('', DB::table('pages')->where('id', $page->id)->value('title'));
    }

    public function test_a_page_on_the_site_is_saved_whole_or_not_at_all_at_publish_level(): void
    {
        $page = Page::factory()->published()->create(['title' => 'On the site', 'intro' => 'Old']);
        $page->refresh();
        $before = $this->row($page);

        $this->saveAs($this->editor, $page, $this->values($page, ['title' => '', 'intro' => 'A valid new intro']))
            ->assertStatus(422)
            ->assertJsonPath('outcome', 'invalid')
            ->assertJsonPath('errors.title.0', 'Give the page a title.')
            ->assertJsonPath('saved_fields', [])
            ->assertJsonPath('unsaved_fields', ['title', 'intro', 'body', 'meta_description', 'pictures', 'removed_pictures'])
            ->assertJsonPath('record.values.intro', 'Old');

        $this->assertSame($before, $this->row($page));
    }

    public function test_a_replayed_save_that_was_partly_refused_is_answered_the_same_way(): void
    {
        $page = Page::factory()->create(['title' => 'Kept', 'intro' => 'Old']);
        $saveId = (string) Str::uuid();
        $values = ['title' => str_repeat('b', 200), 'intro' => 'New'];

        $first = $this->saveAs($this->editor, $page, $this->values($page, $values), 0, $saveId)->assertStatus(422);
        $after = $this->row($page);

        $this->saveAs($this->editor, $page, $this->values($page, $values), 0, $saveId)
            ->assertStatus(422)
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('saved_fields', $first->json('saved_fields'))
            ->assertJsonPath('errors', $first->json('errors'));

        $this->assertSame($after, $this->row($page));
    }

    public function test_a_save_that_changes_nothing_writes_nothing(): void
    {
        $page = Page::factory()->create(['title' => 'Same', 'intro' => 'Same intro']);
        $before = $this->row($page);

        $this->saveAs($this->editor, $page, $this->values($page, ['title' => 'Same', 'intro' => 'Same intro']))
            ->assertOk()
            ->assertJsonPath('record.lock_version', 0);

        $this->assertSame($before, $this->row($page));
    }

    public function test_every_field_must_be_sent(): void
    {
        $page = Page::factory()->create(['title' => 'Kept', 'intro' => 'Old']);

        $this->saveAs($this->editor, $page, ['intro' => 'New'])
            ->assertStatus(422)
            ->assertJsonPath('errors.title.0', 'This was missing from the save.')
            ->assertJsonPath('saved_fields', ['intro']);

        $this->assertSame('Kept', $page->fresh()?->title);
    }

    public function test_a_save_that_cannot_be_read_changes_nothing(): void
    {
        $page = Page::factory()->create();
        $before = $this->row($page);

        $this->actingAs($this->editor)
            ->putJson("/studio/pages/{$page->id}", ['values' => ['title' => 'X', 'intro' => '']])
            ->assertStatus(422)
            ->assertJsonPath('outcome', 'invalid')
            ->assertJsonValidationErrors(['save_id', 'lock_version']);

        $this->assertSame($before, $this->row($page));
    }

    public function test_a_save_never_publishes_or_changes_anything_but_the_editable_fields(): void
    {
        $page = Page::factory()->create(['title' => 'Draft']);

        $this->actingAs($this->editor)->putJson("/studio/pages/{$page->id}", [
            'save_id' => (string) Str::uuid(),
            'lock_version' => 0,
            'values' => [...$this->values($page, ['title' => 'Draft']), 'status' => 'published', 'slug' => 'stolen', 'is_system' => true],
            'status' => 'published',
        ])->assertOk();

        $page->refresh();
        $this->assertSame(PageStatus::Draft, $page->status);
        $this->assertNotSame('stolen', $page->slug);
        $this->assertFalse($page->is_system);
    }

    public function test_publishing_checks_the_saved_state_not_what_the_request_carries(): void
    {
        $page = Page::factory()->create(['title' => '']);

        $this->actingAs($this->editor)
            ->postJson("/studio/pages/{$page->id}/publish", [
                'lock_version' => 0,
                'values' => ['title' => 'Smuggled in', 'intro' => ''],
            ])
            ->assertStatus(422)
            ->assertJsonPath('outcome', 'invalid')
            ->assertJsonPath('message', 'The page can’t go on the site yet.')
            ->assertJsonPath('errors.title.0', 'Give the page a title.');

        $page->refresh();
        $this->assertSame(PageStatus::Draft, $page->status);
        $this->assertSame('', $page->title);
        $this->assertSame(0, $this->activityCount(ActivityAction::Published));
    }

    public function test_publishing_and_taking_off_the_site_are_their_own_actions_with_the_version_check(): void
    {
        $page = Page::factory()->create(['title' => 'Workshops']);

        $this->actingAs($this->editor)
            ->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => 3])
            ->assertStatus(409)
            ->assertJsonPath('outcome', 'conflict');
        $this->assertSame(PageStatus::Draft, $page->fresh()?->status);

        $this->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => 0])
            ->assertOk()
            ->assertJsonPath('outcome', 'saved')
            ->assertJsonPath('record.status', 'published')
            ->assertJsonPath('record.status_label', 'On the site')
            ->assertJsonPath('record.lock_version', 1);
        $this->assertSame(1, $this->activityCount(ActivityAction::Published));

        // Asking again changes nothing and logs nothing.
        $this->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => 1])
            ->assertOk()
            ->assertJsonPath('record.lock_version', 1);
        $this->assertSame(1, $this->activityCount(ActivityAction::Published));

        $this->postJson("/studio/pages/{$page->id}/unpublish", ['lock_version' => 1])
            ->assertOk()
            ->assertJsonPath('record.status', 'draft')
            ->assertJsonPath('record.lock_version', 2);
        $this->assertSame(1, $this->activityCount(ActivityAction::Unpublished));
        $this->assertSame(PageStatus::Draft, $page->fresh()?->status);
    }

    public function test_a_page_in_the_trash_cannot_be_edited_or_saved(): void
    {
        $page = Page::factory()->trashed()->create();

        $this->actingAs($this->editor)->get("/studio/pages/{$page->id}/edit")->assertNotFound();
        $this->saveAs(null, $page, $this->values($page, ['title' => 'X', 'intro' => '']))->assertNotFound();
    }

    public function test_signed_out_a_save_is_refused_as_json_401_never_a_redirect(): void
    {
        $page = Page::factory()->create(['title' => 'Kept']);

        $this->saveAs(null, $page, $this->values($page, ['title' => 'X', 'intro' => '']))
            ->assertStatus(401)
            ->assertJsonStructure(['message']);

        $this->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => 0])->assertStatus(401);
        $this->assertSame('Kept', $page->fresh()?->title);
    }

    public function test_an_expired_session_with_its_form_token_is_answered_as_signed_out_not_419(): void
    {
        $this->enforceFormTokens();
        $page = Page::factory()->create(['title' => 'Kept']);

        // No session, no token: what a save sends after the session expired.
        $this->putJson("/studio/pages/{$page->id}", [
            'save_id' => (string) Str::uuid(),
            'lock_version' => 0,
            'values' => ['title' => 'X', 'intro' => ''],
        ])
            ->assertStatus(401)
            ->assertExactJson(['outcome' => 'signed_out', 'message' => 'You have been signed out.']);

        $this->assertSame('Kept', $page->fresh()?->title);
    }

    public function test_a_stale_form_token_while_signed_in_stays_419_and_the_session_check_renews_it(): void
    {
        $this->enforceFormTokens();
        $page = Page::factory()->create(['title' => 'Kept']);

        $this->actingAs($this->editor)
            ->putJson("/studio/pages/{$page->id}", [
                'save_id' => (string) Str::uuid(),
                'lock_version' => 0,
                'values' => ['title' => 'X', 'intro' => ''],
            ], ['X-CSRF-TOKEN' => 'stale'])
            ->assertStatus(419);

        $this->getJson('/studio/session')
            ->assertOk()
            ->assertExactJson(['user_id' => $this->editor->id])
            ->assertCookie('XSRF-TOKEN');

        // A same-origin fetch from the studio passes the forgery check.
        $this->putJson("/studio/pages/{$page->id}", [
            'save_id' => (string) Str::uuid(),
            'lock_version' => 0,
            'values' => $this->values($page, ['title' => 'Saved']),
        ], ['Sec-Fetch-Site' => 'same-origin'])->assertOk();
    }

    public function test_the_session_check_answers_401_when_signed_out(): void
    {
        $this->getJson('/studio/session')->assertStatus(401);
    }

    /**
     * She was signed out, and someone else signed in in the new tab. A save
     * her editor sends now carries the other person's session; it names her
     * (X-Studio-User), so it is refused before anything is read.
     */
    public function test_a_save_or_change_for_someone_other_than_who_is_signed_in_is_refused_unread(): void
    {
        $page = Page::factory()->create(['title' => 'Kept']);
        $someoneElse = User::factory()->editor()->create();
        $theirs = [RecordSaver::USER_HEADER => (string) $this->editor->id];

        $this->actingAs($someoneElse)
            ->putJson("/studio/pages/{$page->id}", [
                'save_id' => (string) Str::uuid(),
                'lock_version' => 0,
                'values' => $this->values($page, ['title' => 'Written as someone else']),
            ], $theirs)
            ->assertStatus(403)
            ->assertExactJson(['outcome' => 'other_user', 'message' => 'Someone else is signed in now.']);

        $this->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => 0], $theirs)
            ->assertStatus(403)
            ->assertJsonPath('outcome', 'other_user');

        $this->assertSame('Kept', $page->fresh()?->title);
        $this->assertSame(PageStatus::Draft, $page->fresh()?->status);
        $this->assertSame(0, $page->fresh()?->lock_version);
        $this->assertSame(0, DB::table('activity_log')->count());

        // Named rightly, it saves.
        $this->actingAs($this->editor)
            ->putJson("/studio/pages/{$page->id}", [
                'save_id' => (string) Str::uuid(),
                'lock_version' => 0,
                'values' => $this->values($page, ['title' => 'Hers']),
            ], $theirs)
            ->assertOk();
        $this->assertSame('Hers', $page->fresh()?->title);
    }

    public function test_the_sign_in_tab_says_when_someone_else_signed_in_instead(): void
    {
        $someoneElse = User::factory()->editor()->create();

        $this->actingAs($someoneElse)
            ->get('/studio/signed-in-again?for='.$this->editor->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/signed-in-again')
                ->where('someoneElse', true)
                ->where('expectedUserId', $this->editor->id));

        $this->actingAs($this->editor)
            ->get('/studio/signed-in-again?for='.$this->editor->id)
            ->assertInertia(fn (Assert $page) => $page->where('someoneElse', false));

        foreach (['', '?for=', '?for=abc', '?for=0', '?for[]=1'] as $query) {
            $this->get('/studio/signed-in-again'.$query)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('someoneElse', false)->where('expectedUserId', null));
        }
    }

    public function test_signed_out_the_sign_in_tab_goes_to_the_sign_in_form_and_comes_back_for_her(): void
    {
        $this->get('/studio/signed-in-again?for='.$this->editor->id)->assertRedirect(route('login'));

        $this->assertSame(url('/studio/signed-in-again?for='.$this->editor->id), session('url.intended'));
    }

    public function test_only_people_who_manage_pages_can_save_and_nothing_changes_otherwise(): void
    {
        $page = Page::factory()->create(['title' => 'Kept']);
        $before = $this->row($page);
        $noRole = User::factory()->create();

        $this->saveAs($noRole, $page, $this->values($page, ['title' => 'X', 'intro' => '']))->assertForbidden();
        $this->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => 0])->assertForbidden();
        $this->postJson("/studio/pages/{$page->id}/unpublish", ['lock_version' => 0])->assertForbidden();

        $disabled = User::factory()->editor()->disabled()->create();
        $this->saveAs($disabled, $page, $this->values($page, ['title' => 'X', 'intro' => '']))->assertStatus(401);

        $this->assertSame($before, $this->row($page));

        foreach ([User::factory()->owner()->create(), User::factory()->administrator()->create(), $this->editor] as $allowed) {
            $page->refresh();
            $this->saveAs($allowed, $page, $this->values($page, ['title' => "By {$allowed->id}", 'intro' => '']))->assertOk();
        }
    }

    public function test_the_list_leads_to_each_page_and_names_an_untitled_one(): void
    {
        $untitled = Page::factory()->create(['title' => '']);

        $this->actingAs($this->editor)
            ->get('/studio/pages')
            ->assertInertia(fn (Assert $inertia) => $inertia
                ->where('pages.0.id', $untitled->id)
                ->where('pages.0.title', 'Untitled page')
                ->where('pages.0.hasTitle', false));
    }

    private function activityCount(ActivityAction $action): int
    {
        return DB::table('activity_log')->where('action', $action->value)->count();
    }

    /**
     * Turns the form-token (CSRF) check back on: Laravel skips it in tests.
     */
    private function enforceFormTokens(): void
    {
        $this->app->instance(
            PreventRequestForgery::class,
            new class($this->app, $this->app['encrypter']) extends PreventRequestForgery
            {
                protected function runningUnitTests()
                {
                    return false;
                }
            },
        );
    }
}
