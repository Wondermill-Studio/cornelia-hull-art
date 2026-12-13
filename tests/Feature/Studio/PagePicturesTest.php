<?php

namespace Tests\Feature\Studio;

use App\Enums\PhotoState;
use App\Models\Artwork;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\User;
use App\Pages\PageBodyRenderer;
use App\Photos\PhotoPublisher;
use App\Saving\PageForm;
use App\Support\PictureNodes;
use App\Support\RichText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * Pictures in a page's main text (work package 9): stored by photograph
 * number only, accepted only when the photograph is the page's own, saved
 * on the same contract as a piece's photographs (D-129), and turned into
 * addresses only when shown (App\Pages\PageBodyRenderer).
 */
class PagePicturesTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
    }

    private static function figure(int $id): string
    {
        return '<figure data-photo="'.$id.'"></figure>';
    }

    /**
     * The whole state as the editor sends it: what is stored, with $changes.
     *
     * @param  array<string, mixed>  $changes
     * @return TestResponse<Response>
     */
    private function save(Page $page, array $changes): TestResponse
    {
        $page = Page::withTrashed()->findOrFail($page->id);

        return $this->actingAs($this->editor)->putJson("/studio/pages/{$page->id}", [
            'save_id' => (string) Str::uuid(),
            'lock_version' => $page->lock_version,
            'values' => [...app(PageForm::class)->values($page), ...$changes],
        ]);
    }

    /**
     * @param  list<int>  $ids
     * @return list<array{id: int, alt_text: string}>
     */
    private static function pictures(array $ids, string $alt = ''): array
    {
        return array_map(fn (int $id) => ['id' => $id, 'alt_text' => $alt], $ids);
    }

    private function storedBody(Page $page): ?string
    {
        $body = DB::table('pages')->where('id', $page->id)->value('body');

        return is_string($body) ? $body : null;
    }

    private function publishedPageWithPicture(string $alt = 'A grey stone with a painted fox'): array
    {
        $page = Page::factory()->create(['title' => 'Workshops', 'body' => '<p>Words</p>']);
        $photo = $this->upload($this->editor, $page);
        $this->save($page, [
            'body' => '<p>Words</p>'.self::figure($photo->id),
            'pictures' => self::pictures([$photo->id], $alt),
        ])->assertOk();
        $page->refresh()->publish();

        return [$page->refresh(), $photo->refresh()];
    }

    // ---- The node in the text ---------------------------------------------

    public function test_the_text_names_the_photograph_by_number_only(): void
    {
        $page = Page::factory()->create();
        $photo = $this->upload($this->editor, $page);

        $this->save($page, [
            'body' => '<p>Before</p>'.self::figure($photo->id).'<p>After</p>',
            'pictures' => self::pictures([$photo->id], 'A stone'),
        ])->assertOk()
            ->assertJsonPath('record.values.body', '<p>Before</p>'.self::figure($photo->id).'<p>After</p>')
            ->assertJsonPath('record.values.pictures', [['id' => $photo->id, 'alt_text' => 'A stone']]);

        $stored = (string) $this->storedBody($page);
        $this->assertSame('<p>Before</p><figure data-photo="'.$photo->id.'"></figure><p>After</p>', $stored);
        $this->assertStringNotContainsString('/', Str::between($stored, '<figure', '</figure>'));
        $this->assertStringNotContainsString($photo->public_token, $stored);
        $this->assertStringNotContainsString($photo->source_path, $stored);
        $this->assertSame('A stone', $photo->refresh()->alt_text);
    }

    public function test_saving_the_stored_text_again_changes_nothing_byte_for_byte(): void
    {
        $page = Page::factory()->create();
        $photo = $this->upload($this->editor, $page);
        $this->save($page, ['body' => '<h2>Hi</h2>'.self::figure($photo->id).'<p>a <strong>b</strong></p>', 'pictures' => self::pictures([$photo->id], 'x')])->assertOk();
        $before = DB::table('pages')->where('id', $page->id)->first();

        $this->save($page, [])->assertOk();

        $this->assertEquals($before, DB::table('pages')->where('id', $page->id)->first());
    }

    public function test_a_photograph_of_another_page_or_of_a_piece_is_refused_and_nothing_of_the_text_is_saved(): void
    {
        $page = Page::factory()->create(['body' => '<p>Mine</p>']);
        $other = Page::factory()->create();
        $theirs = $this->upload($this->editor, $other);
        $piece = Artwork::factory()->create();
        $pieces = $this->upload($this->editor, $piece);

        foreach ([$theirs->id, $pieces->id, 999_999] as $id) {
            $this->save($page, ['body' => '<p>Stolen</p>'.self::figure($id)])
                ->assertStatus(422)
                ->assertJsonPath('errors.body.0', 'A picture in the main text is not one of this page’s pictures. Take it out, then add it again with Add a picture.')
                ->assertJsonMissingPath('errors.title');

            $this->assertSame('<p>Mine</p>', $this->storedBody($page));
        }

        $this->save($page, ['body' => '<p>x</p>', 'pictures' => [['id' => $theirs->id, 'alt_text' => 'x']], 'removed_pictures' => [$pieces->id]])
            ->assertStatus(422)
            ->assertJsonPath('errors', [
                'pictures.0.id' => ['This picture is not one of this page’s pictures. Reload the page.'],
                'removed_pictures.0' => ['This picture is not one of this page’s pictures. Reload the page.'],
            ]);

        // Nothing of theirs was touched.
        $this->assertFalse($theirs->refresh()->trashed());
        $this->assertFalse($pieces->refresh()->trashed());
        $this->assertNull($theirs->alt_text);
    }

    public function test_the_model_itself_keeps_only_its_own_photographs_that_are_not_removed(): void
    {
        $page = Page::factory()->create();
        $mine = $this->upload($this->editor, $page);
        $removed = $this->upload($this->editor, $page);
        $removed->delete();
        $other = $this->upload($this->editor, Page::factory()->create());

        $page->body = self::figure($mine->id).self::figure($removed->id).self::figure($other->id).'<p>x</p>';
        $page->save();

        $this->assertSame(self::figure($mine->id).'<p>x</p>', $this->storedBody($page));
        $this->assertSame([$mine->id], PictureNodes::ids($page->body));

        // A page not yet stored has none of its own.
        $this->assertSame('<p>x</p>', (string) Page::make(['body' => self::figure($mine->id).'<p>x</p>'])->body);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function forged(): array
    {
        return [
            'extra attributes' => ['<figure data-photo="ID" class="x" style="width:9999px" onclick="steal()" id="y"></figure>', 'FIGURE'],
            'children' => ['<figure data-photo="ID"><img src="https://evil.test/a.jpg" onerror="steal()"><p>caption</p><script>1</script></figure>', 'FIGURE'],
            'upper case' => ['<FIGURE DATA-PHOTO="ID"></FIGURE>', 'FIGURE'],
            'address instead of a number' => ['<figure data-photo="https://evil.test/a.jpg"></figure>', ''],
            'site address instead of a number' => ['<figure data-photo="/storage/photos/abc/full.webp"></figure>', ''],
            'private path' => ['<figure data-photo="../originals/1/x.jpg"></figure>', ''],
            'number then more' => ['<figure data-photo="ID onerror=steal()"></figure>', ''],
            'number with letters' => ['<figure data-photo="IDabc"></figure>', ''],
            'negative or zero' => ['<figure data-photo="-ID"></figure><figure data-photo="0"></figure>', ''],
            'another attribute name' => ['<figure data-src="https://evil.test/a.jpg"></figure>', ''],
            'no number' => ['<figure></figure>', ''],
            'inside a list' => ['<ul><li><figure data-photo="ID"></figure></li></ul>', '<ul><li></li></ul>'],
            'inside a quote' => ['<blockquote><figure data-photo="ID"></figure></blockquote>', '<blockquote></blockquote>'],
            'inside another figure' => ['<figure><figure data-photo="ID"></figure></figure>', ''],
            'an image by address' => ['<img src="/storage/photos/abc/full.webp" alt="x">', ''],
            'a picture element' => ['<picture><source srcset="https://evil.test/a.jpg"><img src="https://evil.test/a.jpg"></picture>', ''],
            // The sanitizer closes it; what it held is dropped.
            'never closed' => ['<figure data-photo="ID"><p>tail', 'FIGURE'],
        ];
    }

    #[DataProvider('forged')]
    public function test_forged_or_smuggled_pictures_are_reduced_to_the_stored_form_or_dropped(string $sent, string $expected): void
    {
        $page = Page::factory()->create();
        $photo = $this->upload($this->editor, $page);
        $id = (string) $photo->id;

        $this->save($page, ['body' => '<p>Start</p>'.str_replace('ID', $id, $sent)])->assertOk();

        $stored = (string) $this->storedBody($page);
        $this->assertSame('<p>Start</p>'.str_replace('FIGURE', self::figure($photo->id), $expected), $stored);

        foreach (['evil', 'onerror', 'onclick', 'style', 'class', 'script', 'storage', 'originals', 'src', 'srcset'] as $word) {
            $this->assertStringNotContainsString($word, $stored, $word);
        }
    }

    public function test_the_same_reading_is_used_to_ask_and_to_keep(): void
    {
        $this->assertSame([12, 7], RichText::photoIds('<figure data-photo="12" class="x"></figure><p>a</p><FIGURE data-photo="7"></FIGURE><figure data-photo="12"></figure>'));
        $this->assertSame([], RichText::photoIds('<ul><li><figure data-photo="12"></figure></li></ul><figure data-photo="x12"></figure>'));
        $this->assertSame(['<p>a</p>', 12, '<p>b</p>', 7], PictureNodes::split('<p>a</p><figure data-photo="12"></figure><p>b</p><figure data-photo="7"></figure>'));
    }

    // ---- A draft: pictures are live at once and save themselves ----------

    public function test_on_a_draft_a_picture_is_live_at_once_and_saves_with_the_text(): void
    {
        $page = Page::factory()->create();
        $photo = $this->upload($this->editor, $page);
        $this->assertSame(PhotoState::Live, $photo->state);

        $this->save($page, ['body' => self::figure($photo->id), 'pictures' => self::pictures([$photo->id])])->assertOk();

        $this->assertSame(PhotoState::Live, $photo->refresh()->state);
        $this->assertFalse($photo->trashed());
        $this->assertSame([], $this->publicFiles(), 'a draft shows nothing in public');
    }

    public function test_a_picture_taken_out_of_the_saved_text_becomes_a_removed_picture_and_comes_back_when_put_back(): void
    {
        $page = Page::factory()->create();
        $photo = $this->upload($this->editor, $page);
        $checksum = $this->sourceChecksum($photo);
        $this->save($page, ['body' => '<p>a</p>'.self::figure($photo->id), 'pictures' => self::pictures([$photo->id], 'A stone')])->assertOk();

        $this->save($page, ['body' => '<p>a</p>', 'pictures' => []])
            ->assertOk()
            ->assertJsonPath('record.photo_details.photos', [])
            ->assertJsonPath('record.photo_details.removed.0.id', $photo->id);

        $this->assertTrue($photo->refresh()->trashed(), 'removed, recoverable');
        $this->assertNotNull(Photograph::withTrashed()->find($photo->id), 'never deleted');
        $this->assertSame($checksum, $this->sourceChecksum($photo), 'the source is untouched');

        // Put back: the text places it again.
        $this->save($page, ['body' => '<p>a</p>'.self::figure($photo->id), 'pictures' => self::pictures([$photo->id], 'A stone')])
            ->assertOk()
            ->assertJsonPath('record.values.body', '<p>a</p>'.self::figure($photo->id));

        $this->assertFalse($photo->refresh()->trashed());
        $this->assertSame('A stone', $photo->alt_text);
    }

    public function test_a_picture_removed_elsewhere_while_the_text_places_it_is_listed_and_saving_puts_it_back(): void
    {
        $page = Page::factory()->create();
        $photo = $this->upload($this->editor, $page);
        $this->save($page, ['body' => self::figure($photo->id), 'pictures' => self::pictures([$photo->id], 'A stone')])->assertOk();
        $photo->delete();

        $this->assertSame([['id' => $photo->id, 'alt_text' => 'A stone']], app(PageForm::class)->values($page->refresh())['pictures']);

        $this->save($page, [])->assertOk();
        $this->assertFalse($photo->refresh()->trashed());
    }

    public function test_a_picture_named_as_taken_out_is_removed_even_if_the_saved_text_never_had_it(): void
    {
        $page = Page::factory()->create(['body' => '<p>a</p>']);
        $placedAndTakenOut = $this->upload($this->editor, $page);

        $this->save($page, ['body' => '<p>a</p>', 'removed_pictures' => [$placedAndTakenOut->id]])->assertOk();

        $this->assertTrue($placedAndTakenOut->refresh()->trashed());
    }

    public function test_a_picture_that_arrived_while_a_save_was_on_its_way_is_left_alone_and_never_public(): void
    {
        $page = Page::factory()->create(['body' => '<p>a</p>']);
        $arriving = $this->upload($this->editor, $page);

        $this->save($page, ['body' => '<p>a b</p>'])->assertOk();

        $this->assertFalse($arriving->refresh()->trashed(), 'nothing is removed only because it is missing');
        $this->assertSame(PhotoState::Live, $arriving->state);

        // Even with the page on the site, a picture the text does not place is never public.
        $page->refresh()->publish();
        $this->assertFalse(app(PhotoPublisher::class)->shouldBePublic($arriving->refresh()));
        $this->assertSame([], $this->publicFiles());
    }

    public function test_a_refused_main_text_in_a_draft_leaves_every_picture_as_it_was(): void
    {
        $page = Page::factory()->create();
        $photo = $this->upload($this->editor, $page);
        $this->save($page, ['body' => self::figure($photo->id), 'pictures' => self::pictures([$photo->id])])->assertOk();

        $this->save($page, [
            'title' => 'Saved',
            'body' => str_repeat('<p>'.str_repeat('a', 1000).'</p>', PageForm::BODY_MAX / 1000 + 1),
            'removed_pictures' => [$photo->id],
        ])->assertStatus(422)->assertJsonPath('unsaved_fields', ['body']);

        $this->assertSame('Saved', $page->refresh()->title);
        $this->assertFalse($photo->refresh()->trashed());
        $this->assertSame(self::figure($photo->id), $this->storedBody($page));
    }

    // ---- A page on the site: staged until Save, Discard drops them -------

    public function test_on_a_page_on_the_site_an_added_picture_is_staged_and_public_only_after_save(): void
    {
        [$page, $first] = $this->publishedPageWithPicture();
        $this->assertCount(3, $this->publicFilesOf($first));

        $added = $this->upload($this->editor, $page);
        $this->assertSame(PhotoState::Staged, $added->state);
        $this->assertSame([], $this->publicFilesOf($added), 'private until Save');
        $this->assertNull(app(PhotoPublisher::class)->url($added, 'gallery'));

        // Save changes with it in the text: adopted, then public.
        $this->save($page, [
            'body' => '<p>Words</p>'.self::figure($first->id).self::figure($added->id),
            'pictures' => [['id' => $first->id, 'alt_text' => 'A grey stone with a painted fox'], ['id' => $added->id, 'alt_text' => 'The back of the stone']],
        ])->assertOk();

        $this->assertSame(PhotoState::Live, $added->refresh()->state);
        $this->assertCount(3, $this->publicFilesOf($added));
        $this->assertNotNull(app(PhotoPublisher::class)->url($added, 'gallery'));
    }

    public function test_a_page_on_the_site_cannot_be_saved_with_an_undescribed_picture(): void
    {
        [$page, $first] = $this->publishedPageWithPicture();
        $added = $this->upload($this->editor, $page);
        $before = DB::table('pages')->where('id', $page->id)->first();

        $this->save($page, [
            'body' => '<p>Words</p>'.self::figure($first->id).self::figure($added->id),
            'pictures' => [['id' => $first->id, 'alt_text' => 'A fox'], ['id' => $added->id, 'alt_text' => '']],
        ])->assertStatus(422)
            ->assertJsonPath('errors', ['pictures.1.alt_text' => ['Say what this picture shows, for people who cannot see it.']]);

        // And one that leaves a picture out of the list it must describe.
        $this->save($page, [
            'body' => '<p>Words</p>'.self::figure($first->id).self::figure($added->id),
            'pictures' => [['id' => $first->id, 'alt_text' => 'A fox']],
        ])->assertStatus(422)
            ->assertJsonPath('errors.pictures.0', 'The pictures could not be read. Reload the page.');

        $this->assertEquals($before, DB::table('pages')->where('id', $page->id)->first());
        $this->assertSame(PhotoState::Staged, $added->refresh()->state);
        $this->assertSame([], $this->publicFilesOf($added));
    }

    public function test_a_draft_cannot_go_on_the_site_until_every_picture_is_described(): void
    {
        $page = Page::factory()->create(['title' => 'Workshops']);
        $photo = $this->upload($this->editor, $page);
        $this->save($page, ['body' => '<p>Words</p>'.self::figure($photo->id), 'pictures' => self::pictures([$photo->id])])->assertOk();

        $this->actingAs($this->editor)
            ->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => $page->refresh()->lock_version])
            ->assertStatus(422)
            ->assertJsonPath('errors', ['pictures.0.alt_text' => ['Say what this picture shows, for people who cannot see it.']]);

        $this->save($page, ['pictures' => self::pictures([$photo->id], 'A fox asleep')])->assertOk();

        $this->actingAs($this->editor)
            ->postJson("/studio/pages/{$page->id}/publish", ['lock_version' => $page->refresh()->lock_version])
            ->assertOk();
        $this->assertCount(3, $this->publicFilesOf($photo));
    }

    public function test_discard_turns_added_pictures_into_removed_ones_and_leaves_the_public_page_as_it_was(): void
    {
        [$page, $first] = $this->publishedPageWithPicture();
        $publicBefore = $this->publicFiles();
        $rowBefore = DB::table('pages')->where('id', $page->id)->first();
        $added = $this->upload($this->editor, $page);
        $version = $page->refresh()->lock_version;

        $this->actingAs($this->editor)
            ->postJson("/studio/pages/{$page->id}/discard", ['lock_version' => $version])
            ->assertOk()
            ->assertJsonPath('record.photo_details.removed.0.id', $added->id)
            ->assertJsonPath('record.lock_version', $version + 1);

        $this->assertTrue($added->refresh()->trashed(), 'removed, still recoverable');
        $this->assertSame($publicBefore, $this->publicFiles());
        $this->assertSame($rowBefore->body, $this->storedBody($page));
        $this->assertFalse($first->refresh()->trashed());

        // Nothing waiting: nothing changes, not even the version.
        $this->actingAs($this->editor)
            ->postJson("/studio/pages/{$page->id}/discard", ['lock_version' => $version + 1])
            ->assertOk()
            ->assertJsonPath('record.lock_version', $version + 1);
    }

    public function test_on_a_page_on_the_site_a_picture_taken_out_stays_public_until_save_then_is_withdrawn(): void
    {
        [$page, $first] = $this->publishedPageWithPicture();
        $checksum = $this->sourceChecksum($first);

        // Taking it out happens in the editor only; the stored page is untouched until Save.
        $this->assertCount(3, $this->publicFilesOf($first));

        $this->save($page, ['body' => '<p>Words</p>', 'pictures' => []])->assertOk();

        $this->assertTrue($first->refresh()->trashed());
        $this->assertSame([], $this->publicFiles());
        $this->assertSame($checksum, $this->sourceChecksum($first));
    }

    public function test_replacing_a_picture_on_a_page_on_the_site_swaps_it_only_at_save(): void
    {
        [$page, $old] = $this->publishedPageWithPicture();
        $oldFiles = $this->publicFilesOf($old);
        $new = $this->upload($this->editor, $page, $this->samples->png(500, 300));

        $this->assertSame($oldFiles, $this->publicFilesOf($old), 'the old one is public until Save');
        $this->assertSame([], $this->publicFilesOf($new));

        $this->save($page, [
            'body' => '<p>Words</p>'.self::figure($new->id),
            'pictures' => self::pictures([$new->id], 'A grey stone with a painted fox'),
        ])->assertOk();

        $this->assertTrue($old->refresh()->trashed());
        $this->assertSame([], $this->publicFilesOf($old));
        $this->assertCount(3, $this->publicFilesOf($new));
        $this->assertSame('A grey stone with a painted fox', $new->refresh()->alt_text);
    }

    public function test_publication_follows_the_page(): void
    {
        [$page, $photo] = $this->publishedPageWithPicture();
        $this->assertCount(3, $this->publicFilesOf($photo));

        $page->unpublish();
        $this->assertSame([], $this->publicFiles(), 'taken off the site');

        $page->publish();
        $this->assertCount(3, $this->publicFilesOf($photo), 'back on the site');

        $page->delete();
        $this->assertSame([], $this->publicFiles(), 'in the trash');

        $page->restore();
        $this->assertCount(3, $this->publicFilesOf($photo), 'restored as it was');
    }

    // ---- Showing the text: PageBodyRenderer ------------------------------

    /**
     * D-133: a page on the site changes only at Save. The former remove
     * route is gone, so a picture cannot leave the page by a request of its
     * own (independent review of 7773a05).
     */
    public function test_no_separate_request_can_withdraw_a_picture_from_a_page_on_the_site(): void
    {
        $page = Page::factory()->create(['title' => 'About']);
        $photo = $this->upload($this->editor, $page);
        $photo->forceFill(['alt_text' => 'The studio'])->save();
        $page->refresh()->forceFill(['body' => '<p>Words</p>'.self::figure($photo->id)])->save();
        $page->refresh()->publish();
        $public = $this->publicFilesOf($photo);
        $this->assertNotSame([], $public);

        $this->actingAs($this->editor)
            ->deleteJson("/studio/pages/{$page->id}/photos/{$photo->id}", ['lock_version' => $page->refresh()->lock_version]);

        $this->assertFalse($photo->refresh()->trashed(), 'A picture left a page on the site without Save.');
        $this->assertSame($public, $this->publicFilesOf($photo), 'A picture left a page on the site without Save.');
    }

    public function test_the_site_shows_only_public_pictures_with_their_public_addresses(): void
    {
        [$page, $photo] = $this->publishedPageWithPicture();
        $staged = $this->upload($this->editor, $page);
        // A text that places a staged picture (as if saved outside the editor).
        $page->forceFill(['body' => '<p>Words</p>'.self::figure($photo->id).'<p>Between</p>'.self::figure($staged->id).'<p>End</p>'])->saveQuietly();
        $photo->refresh();

        $blocks = app(PageBodyRenderer::class)->forSite($page->refresh());

        $this->assertSame(['text', 'picture', 'text', 'text'], array_column($blocks, 'type'));
        $this->assertSame(['type' => 'text', 'html' => '<p>Words</p>'], $blocks[0]);
        $picture = $blocks[1];
        $public = app(PhotoPublisher::class);
        $sizes = (array) $photo->sizes;

        // Exactly these fields: no record number (no `photo`, no `id`).
        $this->assertSame([
            'type' => 'picture',
            'src' => $public->url($photo, 'gallery'),
            'srcset' => $public->url($photo, 'thumbnail').' '.$sizes['thumbnail']['width'].'w, '
                .$public->url($photo, 'gallery').' '.$sizes['gallery']['width'].'w'
                .($sizes['full']['width'] !== $sizes['gallery']['width'] ? ', '.$public->url($photo, 'full').' '.$sizes['full']['width'].'w' : ''),
            'width' => $sizes['full']['width'],
            'height' => $sizes['full']['height'],
            'alt' => 'A grey stone with a painted fox',
            'caption' => null,
        ], $picture);
        $this->assertStringContainsString('/'.PhotoPublisher::directory().'/'.$photo->public_token.'/', (string) $picture['src']);
        $this->assertStringNotContainsString('studio', json_encode($blocks, JSON_THROW_ON_ERROR));

        // Each public address is a file that is really there.
        foreach (['thumbnail', 'gallery', 'full'] as $size) {
            $this->assertTrue($this->publicDisk()->exists($public->publicPath($photo->public_token, $size)));
        }
    }

    public function test_the_site_shows_no_picture_of_a_page_that_is_not_on_the_site_or_one_that_was_removed(): void
    {
        [$page, $photo] = $this->publishedPageWithPicture();
        $renderer = app(PageBodyRenderer::class);

        $page->unpublish();
        $this->assertSame([['type' => 'text', 'html' => '<p>Words</p>']], $renderer->forSite($page->refresh()));

        $page->publish();
        $this->assertSame('picture', $renderer->forSite($page->refresh())[1]['type']);

        $photo->delete();
        $this->assertSame([['type' => 'text', 'html' => '<p>Words</p>']], $renderer->forSite($page->refresh()));
    }

    public function test_text_written_past_the_model_is_cleaned_again_when_shown(): void
    {
        [$page, $photo] = $this->publishedPageWithPicture();
        [, $foreign] = $this->publishedPageWithPicture('Another page\'s picture');
        // Straight to the table, past the cast: an import, a restored backup.
        DB::table('pages')->where('id', $page->id)->update(['body' => '<p>Words</p><script>steal()</script>'
            .'<p><img src="x" onerror="steal()">Hi <a href="javascript:steal()">go</a></p>'
            .'<figure data-photo="'.$foreign->id.'"></figure>'
            .self::figure($photo->id)
            .'<blockquote><figure data-photo="'.$photo->id.'" onmouseover="steal()"><img src="https://evil.test/a.jpg"></figure></blockquote>'
            .'<p>End</p>']);

        $renderer = app(PageBodyRenderer::class);

        foreach (['site' => $renderer->forSite($page->refresh()), 'studio' => $renderer->forStudio($page)] as $where => $blocks) {
            $this->assertSame(['text', 'picture', 'text'], array_column($blocks, 'type'), $where);
            $this->assertSame('<p>Words</p><p>Hi <a rel="noopener noreferrer">go</a></p>', $blocks[0]['html'], $where);
            $this->assertSame('<blockquote></blockquote><p>End</p>', $blocks[2]['html'], $where);
            $shown = json_encode($blocks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            foreach (['script', 'steal', 'onerror', 'onmouseover', 'javascript:', 'evil.test', 'figure', (string) $foreign->public_token] as $harm) {
                $this->assertStringNotContainsString($harm, $shown, "{$where}: {$harm}");
            }
        }
    }

    public function test_the_studio_shows_pictures_through_its_private_routes_only(): void
    {
        $page = Page::factory()->create();
        $photo = $this->upload($this->editor, $page);
        $this->save($page, ['body' => '<p>a</p>'.self::figure($photo->id), 'pictures' => self::pictures([$photo->id], 'A stone')])
            ->assertOk()
            ->assertJsonPath('record.preview.1.src', route('studio.pages.photos.size', ['page' => $page->id, ...$photo->refresh()->sizeRouteParameters('gallery')]));

        $blocks = app(PageBodyRenderer::class)->forStudio($page->refresh());
        $this->assertSame('picture', $blocks[1]['type']);
        $this->assertSame(['type', 'src', 'srcset', 'width', 'height', 'alt', 'caption'], array_keys($blocks[1]), 'The preview names no record either.');
        $this->assertStringContainsString("/studio/pages/{$page->id}/photos/{$photo->id}/sizes/", (string) $blocks[1]['srcset']);
        $this->assertStringNotContainsString($photo->refresh()->public_token, json_encode($blocks, JSON_THROW_ON_ERROR));
        $this->assertSame([], $this->publicFiles());

        // A draft page's pictures have no public address at all.
        $this->assertSame([['type' => 'text', 'html' => '<p>a</p>']], app(PageBodyRenderer::class)->forSite($page->refresh()));

        // And only signed-in staff can open the studio's address.
        auth()->logout();
        $this->getJson((string) $blocks[1]['src'])->assertUnauthorized();
    }
}
