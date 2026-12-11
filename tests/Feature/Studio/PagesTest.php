<?php

namespace Tests\Feature\Studio;

use App\Enums\ActivityAction;
use App\Enums\PageStatus;
use App\Models\Page;
use App\Models\User;
use App\Saving\PageForm;
use App\Support\RichText;
use Database\Seeders\PageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Pages in the studio (work package 9): the main text through the save
 * contract at both levels, its server-side cleaning and limit, the
 * description for search engines, adding a page, the trash, the system
 * pages, addresses made on first publication, and the activity log. Every
 * request goes to the real endpoint, as anyone could send it, not through
 * the editor.
 */
class PagesTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->editor = User::factory()->editor()->create();
        $this->actingAs($this->editor);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return TestResponse<Response>
     */
    private function save(Page $page, array $changes, ?int $lockVersion = null): TestResponse
    {
        $page = Page::withTrashed()->findOrFail($page->id);

        return $this->putJson("/studio/pages/{$page->id}", [
            'save_id' => (string) Str::uuid(),
            'lock_version' => $lockVersion ?? $page->lock_version,
            'values' => [...app(PageForm::class)->values($page), ...$changes],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Page $page): array
    {
        return (array) DB::table('pages')->where('id', $page->id)->first();
    }

    private function activity(ActivityAction $action): int
    {
        return DB::table('activity_log')->where('action', $action->value)->count();
    }

    // ---- The main text through the save contract ---------------------------

    public function test_a_draft_saves_its_main_text_and_answers_with_the_cleaned_text(): void
    {
        $page = Page::factory()->create(['body' => null]);
        $html = '<h2>My work</h2><p>I paint <strong>stones</strong> and <em>small</em> things. <a href="https://example.com" target="_blank">See more</a></p><ul><li><p>Foxes</p></li></ul><ol><li><p>One</p></li></ol><blockquote><p>A quote</p></blockquote>';

        $response = $this->save($page, ['body' => $html])->assertOk();

        $stored = $this->row($page)['body'];
        $this->assertSame(RichText::clean($html, pictures: false), $stored);
        $this->assertSame($stored, $response->json('record.values.body'));
        $this->assertStringContainsString('<a href="https://example.com" target="_blank" rel="noopener noreferrer">See more</a>', (string) $stored);
        $this->assertSame(1, $response->json('record.lock_version'));
    }

    public function test_saving_the_stored_main_text_again_changes_nothing_byte_for_byte(): void
    {
        $page = Page::factory()->create(['body' => null]);
        $this->save($page, ['body' => '<p>Hello <a href="mailto:me@example.com">write</a> &amp; <strong>more</strong></p><p></p><h3>Sub</h3>'])->assertOk();
        $before = $this->row($page);

        // What the editor received is sent back, as a reload and a save would.
        $this->save($page, ['body' => $before['body']])
            ->assertOk()
            ->assertJsonPath('record.lock_version', $before['lock_version']);

        $this->assertSame($before, $this->row($page));
    }

    public function test_an_empty_main_text_is_stored_as_none(): void
    {
        $page = Page::factory()->create(['body' => '<p>Something</p>']);

        $this->save($page, ['body' => ''])->assertOk()->assertJsonPath('record.values.body', '');

        $this->assertNull($this->row($page)['body']);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function hostile(): array
    {
        return [
            'script' => ['<p>Hi</p><script>steal()</script>', ['<script', 'steal']],
            'event handler' => ['<p onclick="steal()">Hi</p>', ['onclick', 'steal']],
            'javascript link' => ['<p><a href="javascript:steal()">go</a></p>', ['javascript:']],
            'scheme-relative link' => ['<p><a href="//evil.test/x">go</a></p>', ['evil.test']],
            'iframe and style' => ['<iframe src="https://evil.test"></iframe><style>*{display:none}</style><p>ok</p>', ['<iframe', '<style', 'evil.test']],
            'svg' => ['<svg onload="steal()"><script>1</script></svg><p>ok</p>', ['<svg', 'onload']],
            'picture, not allowed in pages yet' => ['<p>ok</p><img src="/storage/a.webp" onerror="steal()">', ['<img', 'onerror']],
            'data picture' => ['<p>ok</p><img src="data:image/png;base64,AAAA">', ['<img', 'data:']],
            'unknown element and attributes' => ['<p style="color:red" class="x" id="y">ok</p><marquee>m</marquee>', ['style=', 'class=', 'id=', 'marquee']],
        ];
    }

    /**
     * @param  list<string>  $absent
     */
    #[DataProvider('hostile')]
    public function test_hostile_main_text_sent_to_the_endpoint_is_cleaned_before_it_is_stored(string $html, array $absent): void
    {
        $page = Page::factory()->create(['body' => null]);

        $response = $this->save($page, ['body' => $html])->assertOk();

        $stored = (string) $this->row($page)['body'];
        foreach ($absent as $text) {
            $this->assertStringNotContainsString($text, $stored);
            $this->assertStringNotContainsString($text, (string) $response->json('record.values.body'));
        }
        $this->assertSame(RichText::clean($html, pictures: false), $stored);
    }

    public function test_the_main_text_must_be_text(): void
    {
        $page = Page::factory()->create(['body' => '<p>Kept</p>']);

        $this->save($page, ['body' => ['<p>an array</p>']])
            ->assertStatus(422)
            ->assertJsonPath('errors.body.0', 'The main text must be words.');

        $this->assertSame('<p>Kept</p>', $this->row($page)['body']);
    }

    // ---- The limit -------------------------------------------------------

    public function test_the_main_text_limit_holds_on_the_server_counting_what_a_reader_sees(): void
    {
        $page = Page::factory()->create(['title' => 'Kept', 'body' => '<p>Kept</p>']);
        $max = PageForm::BODY_MAX;

        // Exactly at the limit, with markup that does not count.
        $atLimit = '<p><strong>'.str_repeat('a', $max - 10).'</strong></p><h2>'.str_repeat('b', 10).'</h2>';
        $this->save($page, ['body' => $atLimit])->assertOk();
        $this->assertSame($atLimit, $this->row($page)['body']);

        // One more is refused in a draft; the other fields are still saved.
        $over = '<p>'.str_repeat('c', $max + 1).'</p>';
        $this->save($page, ['title' => 'New title', 'body' => $over])
            ->assertStatus(422)
            ->assertJsonPath('errors.body.0', 'Keep the main text to 20,000 characters or fewer.')
            ->assertJsonPath('saved_fields', ['title', 'intro', 'meta_description', 'pictures', 'removed_pictures'])
            ->assertJsonPath('unsaved_fields', ['body']);

        $this->assertSame($atLimit, $this->row($page)['body']);
        $this->assertSame('New title', $this->row($page)['title']);
    }

    public function test_the_limit_counts_entities_once_and_ignores_what_the_cleaning_removes(): void
    {
        $page = Page::factory()->create(['body' => null]);
        $max = PageForm::BODY_MAX;

        $this->save($page, ['body' => '<p>'.str_repeat('&amp;', $max).'</p>'])->assertOk();
        $this->save($page, ['body' => '<p>'.str_repeat('&lt;', $max + 1).'</p>'])->assertStatus(422);
        $this->save($page, ['body' => '<p>ok</p><script>'.str_repeat('x', $max * 2).'</script>'])->assertOk();

        $this->assertSame('<p>ok</p>', $this->row($page)['body']);
    }

    public function test_an_oversized_main_text_is_refused_before_it_is_cleaned_or_counted(): void
    {
        $page = Page::factory()->create(['body' => '<p>Kept</p>']);

        // Little text, a great deal of markup.
        $markup = str_repeat('<p><strong><em></em></strong></p>', intdiv(PageForm::BODY_MARKUP_MAX, 30) + 1);

        $this->save($page, ['body' => $markup])
            ->assertStatus(422)
            ->assertJsonPath('errors.body', ['The main text is too long to save. Keep it to 20,000 characters or fewer.']);

        $this->assertSame('<p>Kept</p>', $this->row($page)['body']);
    }

    public function test_a_page_on_the_site_with_an_over_long_main_text_is_refused_whole(): void
    {
        $page = Page::factory()->published()->create(['title' => 'On the site', 'body' => '<p>Kept</p>']);
        $before = $this->row($page);

        $this->save($page, ['title' => 'Changed', 'body' => '<p>'.str_repeat('d', PageForm::BODY_MAX + 1).'</p>'])
            ->assertStatus(422)
            ->assertJsonPath('saved_fields', []);

        $this->assertSame($before, $this->row($page));
    }

    // ---- Publish level ----------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function noWords(): array
    {
        return [
            'nothing' => [''],
            'an empty line' => ['<p></p>'],
            'spaces' => ['<p>   </p><p>&nbsp;</p>'],
            'only markup the cleaning removes' => ['<script>words()</script><img src="https://example.com/a.jpg">'],
        ];
    }

    #[DataProvider('noWords')]
    public function test_a_page_without_words_in_its_main_text_cannot_go_on_the_site(string $body): void
    {
        $page = Page::factory()->create(['title' => 'Workshops', 'body' => null]);
        $this->save($page, ['body' => $body])->assertOk();

        $this->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => $page->fresh()?->lock_version])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The page can’t go on the site yet.')
            ->assertJsonPath('errors.body.0', 'Write something in the main text before the page goes on the site.');

        $this->assertSame(PageStatus::Draft, $page->fresh()?->status);
        $this->assertSame(0, $this->activity(ActivityAction::Published));
    }

    public function test_the_empty_about_page_as_seeded_cannot_go_on_the_site_and_says_why_for_each_field(): void
    {
        $this->seed(PageSeeder::class);
        $about = Page::query()->where('slug', 'about')->firstOrFail();

        $this->postJson("/studio/pages/{$about->id}/publish", ['lock_version' => $about->lock_version])
            ->assertStatus(422)
            ->assertJsonPath('errors.body.0', 'Write something in the main text before the page goes on the site.')
            ->assertJsonMissingPath('errors.title');

        $this->save($about, ['body' => '<p>I paint stones.</p>'])->assertOk();
        $this->postJson("/studio/pages/{$about->id}/publish", ['lock_version' => $about->fresh()?->lock_version])
            ->assertOk()
            ->assertJsonPath('record.status', 'published')
            ->assertJsonPath('record.slug', 'about');
    }

    public function test_a_page_on_the_site_cannot_be_saved_with_its_main_text_emptied(): void
    {
        $page = Page::factory()->published()->create(['title' => 'On the site', 'body' => '<p>Words</p>']);
        $before = $this->row($page);

        $this->save($page, ['body' => '<p></p>'])
            ->assertStatus(422)
            ->assertJsonPath('errors.body.0', 'Write something in the main text before the page goes on the site.');

        $this->assertSame($before, $this->row($page));
    }

    public function test_a_page_on_the_site_saves_its_main_text_when_asked(): void
    {
        $page = Page::factory()->published()->create(['title' => 'On the site', 'body' => '<p>Old</p>']);

        $this->save($page, ['body' => '<p>New</p><script>x()</script>'])
            ->assertOk()
            ->assertJsonPath('record.values.body', '<p>New</p>')
            ->assertJsonPath('record.status', 'published');

        $this->assertSame('<p>New</p>', $this->row($page)['body']);
    }

    // ---- The description for search engines -------------------------------

    public function test_the_description_for_search_engines_is_optional_and_limited(): void
    {
        $page = Page::factory()->create(['meta_description' => null]);

        $this->save($page, ['meta_description' => 'Painted stones from the lake shore.'])->assertOk();
        $this->assertSame('Painted stones from the lake shore.', $this->row($page)['meta_description']);

        $this->save($page, ['meta_description' => str_repeat('e', PageForm::META_DESCRIPTION_MAX + 1)])
            ->assertStatus(422)
            ->assertJsonPath('errors.meta_description.0', 'Keep the description for search engines to 160 characters or fewer.');

        $this->save($page, ['meta_description' => ''])->assertOk();
        $this->assertNull($this->row($page)['meta_description']);
    }

    // ---- Adding a page and its address --------------------------------------

    public function test_add_a_page_makes_an_untitled_draft_at_once_and_opens_it(): void
    {
        $response = $this->post('/studio/pages');

        $page = Page::query()->latest('id')->firstOrFail();
        $response->assertRedirect("/studio/pages/{$page->id}/edit");
        $this->assertSame('', $page->title);
        $this->assertNull($page->slug);
        $this->assertSame(PageStatus::Draft, $page->status);
        $this->assertFalse($page->is_system);

        $entry = DB::table('activity_log')->where('action', 'created')->sole();
        $this->assertSame($this->editor->id, $entry->user_id);
        $this->assertSame('Page', $entry->subject_type);
        $this->assertSame($page->id, $entry->subject_id);
        $this->assertSame('Untitled page', $entry->summary);

        $this->get('/studio/pages')->assertInertia(fn (Assert $inertia) => $inertia
            ->where('pages.0.id', $page->id)
            ->where('pages.0.title', 'Untitled page')
            ->where('pages.0.hasTitle', false));
    }

    public function test_a_new_page_gets_its_address_from_its_title_when_first_put_on_the_site_and_keeps_it(): void
    {
        Page::factory()->create(['title' => 'Workshops'])->publish();
        $this->post('/studio/pages');
        $page = Page::query()->latest('id')->firstOrFail();

        $this->save($page, ['title' => 'Workshops', 'body' => '<p>Saturdays.</p>'])->assertOk();
        $this->assertNull($this->row($page)['slug'], 'a draft has no address yet');

        $this->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => $page->fresh()?->lock_version])
            ->assertOk()
            ->assertJsonPath('record.slug', 'workshops-2');

        $this->postJson("/studio/pages/{$page->id}/unpublish", ['lock_version' => $page->fresh()?->lock_version])->assertOk();
        $this->save($page, ['title' => 'Classes'])->assertOk();
        $this->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => $page->fresh()?->lock_version])
            ->assertOk()
            ->assertJsonPath('record.slug', 'workshops-2');

        $this->assertSame('workshops-2', $this->row($page)['slug']);
    }

    // ---- Trash ---------------------------------------------------------------

    public function test_move_to_trash_keeps_the_page_and_logs_it(): void
    {
        $page = Page::factory()->published()->create(['title' => 'Workshops']);

        $this->delete("/studio/pages/{$page->id}")->assertRedirect('/studio/pages');

        $trashed = Page::withTrashed()->findOrFail($page->id);
        $this->assertTrue($trashed->trashed());
        $this->assertSame(PageStatus::Published, $trashed->status, 'it keeps its status, so Undo puts it back as it was');
        $this->assertSame(0, Page::published()->count(), 'the site never reads a page in the trash');
        $this->assertSame(1, $this->activity(ActivityAction::Trashed));

        $this->get("/studio/pages/{$page->id}/edit")->assertNotFound();
        $this->get('/studio/pages')->assertInertia(fn (Assert $inertia) => $inertia
            ->has('pages', 0)
            ->where('trashCount', 1));
        $this->get('/studio/pages/trash')->assertInertia(fn (Assert $inertia) => $inertia
            ->component('studio/pages/trash')
            ->has('pages', 1)
            ->where('pages.0.id', $page->id)
            ->where('pages.0.title', 'Workshops')
            ->where('pages.0.status', 'published'));
    }

    public function test_restore_brings_a_page_back_as_it_was_and_logs_it(): void
    {
        $page = Page::factory()->published()->create(['title' => 'Workshops']);
        $this->delete("/studio/pages/{$page->id}");

        $this->from('/studio/pages/trash')
            ->post("/studio/pages/{$page->id}/restore")
            ->assertRedirect('/studio/pages/trash');

        $restored = Page::query()->findOrFail($page->id);
        $this->assertSame(PageStatus::Published, $restored->status);
        $this->assertSame(1, Page::published()->count());
        $this->assertSame(1, $this->activity(ActivityAction::Restored));
        $this->get("/studio/pages/{$page->id}/edit")->assertOk();
    }

    public function test_restoring_a_page_that_is_not_in_the_trash_changes_nothing(): void
    {
        $page = Page::factory()->create();
        $before = $this->row($page);

        $this->from('/studio/pages')->post("/studio/pages/{$page->id}/restore")->assertRedirect('/studio/pages');

        $this->assertSame($before, $this->row($page));
        $this->assertSame(0, $this->activity(ActivityAction::Restored));
    }

    public function test_a_page_in_the_trash_cannot_be_trashed_again_or_published(): void
    {
        $page = Page::factory()->trashed()->create();

        $this->delete("/studio/pages/{$page->id}")->assertNotFound();
        $this->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => $page->lock_version])->assertNotFound();
    }

    public function test_the_system_pages_cannot_be_trashed_and_their_addresses_are_fixed(): void
    {
        $this->seed(PageSeeder::class);

        foreach (['about', 'contact'] as $slug) {
            $page = Page::query()->where('slug', $slug)->firstOrFail();
            $before = $this->row($page);

            $this->delete("/studio/pages/{$page->id}")->assertForbidden();

            $this->assertSame($before, $this->row($page));
        }

        $this->assertSame(0, $this->activity(ActivityAction::Trashed));
        $this->get('/studio/pages')->assertInertia(fn (Assert $inertia) => $inertia
            ->where('pages.0.title', 'About')
            ->where('pages.0.isSystem', true)
            ->where('pages.1.title', 'Commissions')
            ->where('pages.1.isSystem', true)
            ->where('pages.2.title', 'Contact')
            ->where('pages.2.isSystem', true));
    }

    public function test_edit_my_about_page_leads_to_the_about_editor(): void
    {
        $this->get('/studio/pages/about')->assertRedirect('/studio/pages');

        $this->seed(PageSeeder::class);
        $about = Page::query()->where('slug', 'about')->firstOrFail();

        $this->get('/studio/pages/about')->assertRedirect("/studio/pages/{$about->id}/edit");
        $this->get("/studio/pages/{$about->id}/edit")->assertInertia(fn (Assert $inertia) => $inertia
            ->where('page.isSystem', true)
            ->where('page.slug', 'about'));
    }

    // ---- The activity log ------------------------------------------------

    public function test_the_activity_log_names_the_page_and_never_holds_its_words(): void
    {
        $this->post('/studio/pages');
        $page = Page::query()->latest('id')->firstOrFail();
        $secret = 'A private sentence that must not be logged';
        $this->save($page, ['title' => 'Workshops', 'intro' => $secret, 'body' => "<p>{$secret}</p>", 'meta_description' => $secret])->assertOk();

        $this->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => $page->fresh()?->lock_version])->assertOk();
        $this->postJson("/studio/pages/{$page->id}/unpublish", ['lock_version' => $page->fresh()?->lock_version])->assertOk();
        $this->delete("/studio/pages/{$page->id}");
        $this->post("/studio/pages/{$page->id}/restore");

        $entries = DB::table('activity_log')->orderBy('id')->get();
        $this->assertSame(['created', 'published', 'unpublished', 'trashed', 'restored'], $entries->pluck('action')->all());
        $this->assertSame(['Untitled page', 'Workshops', 'Workshops', 'Workshops', 'Workshops'], $entries->pluck('summary')->all());
        $this->assertTrue($entries->every(fn (object $entry) => $entry->subject_type === 'Page' && $entry->subject_id === $page->id && $entry->user_id === $this->editor->id));
        $this->assertStringNotContainsString('private sentence', $entries->toJson());
    }
}
