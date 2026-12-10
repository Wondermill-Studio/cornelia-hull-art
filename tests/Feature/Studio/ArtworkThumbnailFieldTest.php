<?php

namespace Tests\Feature\Studio;

use App\Enums\ActivityAction;
use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\ArtworkThumbnail;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\PhotoPublisher;
use App\Saving\ArtworkForm;
use App\Site\PublicCatalog;
use App\Site\PublicPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * The `thumbnail` field of a piece's save (App\Saving\ArtworkForm;
 * docs/plans/thumbnail-authoring.md, sections 2 and 3): a definition that
 * travels with the piece's own save, so a draft saves it at once and a
 * piece on the site changes only at Save, under the same version check;
 * and what becomes of it when its source photograph is staged, replaced,
 * removed or restored.
 */
class ArtworkThumbnailFieldTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private const CROP = ['x' => 0.1, 'y' => 0.2, 'width' => 0.5, 'height' => 0.5];

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return TestResponse<Response>
     */
    private function save(Artwork $piece, array $changes, ?int $lockVersion = null): TestResponse
    {
        return $this->actingAs($this->editor)->putJson("/studio/artwork/{$piece->id}", [
            'save_id' => (string) Str::uuid(),
            'lock_version' => $lockVersion ?? (int) Artwork::query()->whereKey($piece->id)->value('lock_version'),
            'values' => [...app(ArtworkForm::class)->values(Artwork::query()->findOrFail($piece->id)), ...$changes],
        ]);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function definition(Photograph $photo, array $changes = []): array
    {
        return ['photo_id' => $photo->id, 'crop' => self::CROP, 'preset' => 'square', 'mask' => null, 'hides_source' => false, ...$changes];
    }

    /**
     * @return array{id: int, label: string, alt_text: string, replaces: int|null}
     */
    private function item(Photograph $photo, ?int $replaces = null): array
    {
        return ['id' => $photo->id, 'label' => $photo->label ?? '', 'alt_text' => 'A fox asleep on a round stone', 'replaces' => $replaces];
    }

    /** A piece with one prepared, described photograph, 1200 by 800. */
    private function piece(bool $onSite = false): Artwork
    {
        $piece = Artwork::factory()->create(['title' => 'Sleeping fox']);
        $this->upload($this->editor, $piece, $this->samples->jpeg(1200, 800))->forceFill(['alt_text' => 'A fox asleep on a round stone'])->save();

        if ($onSite) {
            $piece->publish();
        }

        return $piece->refresh();
    }

    private function thumbnail(Artwork $piece): ?ArtworkThumbnail
    {
        return ArtworkThumbnail::query()->where('artwork_id', $piece->id)->first();
    }

    /** The tile's picture on the site: "T" or the cover's label. */
    private function onSite(Artwork $piece): ?string
    {
        $loaded = app(PublicCatalog::class)->piece((string) $piece->refresh()->slug);
        $image = $loaded !== null ? app(PublicPresenter::class)->thumbnail($loaded) : null;

        return match (true) {
            $image === null => null,
            $image->authored === true => 'T',
            default => 'cover',
        };
    }

    public function test_a_draft_saves_its_thumbnail_and_the_files_are_made(): void
    {
        $piece = $this->piece();
        $photo = $piece->photographs()->firstOrFail();
        $this->assertNull(app(ArtworkForm::class)->values($piece)['thumbnail']);

        $this->save($piece, ['thumbnail' => $this->definition($photo, ['mask' => ['type' => 'ellipse'], 'hides_source' => true])])
            ->assertOk()
            ->assertJsonPath('record.values.thumbnail', $this->definition($photo, ['mask' => ['type' => 'ellipse'], 'hides_source' => true]))
            ->assertJsonPath('record.thumbnail_state.state', 'ready')
            ->assertJsonPath('record.thumbnail_state.message', null);

        $thumbnail = $this->thumbnail($piece);
        $this->assertNotNull($thumbnail);
        $this->assertSame(self::CROP, $thumbnail->crop()->toArray());
        $this->assertTrue($thumbnail->isCurrent());
        // 0.5 of 1200 by 0.5 of 800.
        $this->assertSame(['width' => 600, 'height' => 400], $thumbnail->renderedSizes()['large']);
        $this->assertCount(3, $this->derivativesDisk()->allFiles("thumbnails/{$piece->id}"));
        // A draft: made, and not public.
        $this->assertSame([], $this->publicFiles());
        $this->assertSame(0, DB::table('activity_log')->where('action', ActivityAction::Changed->value)->count());
    }

    public function test_saving_the_same_thumbnail_again_changes_nothing(): void
    {
        $piece = $this->piece();
        $photo = $piece->photographs()->firstOrFail();
        $this->save($piece, ['thumbnail' => $this->definition($photo)])->assertOk();
        $version = (int) $piece->refresh()->lock_version;
        $renderedAt = $this->thumbnail($piece)?->rendered_at;

        $this->travel(1)->minutes();
        // As the editor echoes it, with a hair of rounding.
        $this->save($piece, ['thumbnail' => $this->definition($photo, ['crop' => ['x' => 0.1000001, 'y' => 0.2, 'width' => 0.5, 'height' => 0.4999999]])])->assertOk();

        $this->assertSame($version, (int) $piece->refresh()->lock_version);
        $this->assertTrue($renderedAt?->eq($this->thumbnail($piece)?->rendered_at));

        // A mask alone is a change, but makes no new file.
        $this->save($piece, ['thumbnail' => $this->definition($photo, ['mask' => ['type' => 'ellipse']])])->assertOk();
        $this->assertSame($version + 1, (int) $piece->refresh()->lock_version);
        $this->assertTrue($renderedAt?->eq($this->thumbnail($piece)?->rendered_at));
    }

    public function test_a_piece_on_the_site_changes_only_at_save_and_the_save_is_logged(): void
    {
        $piece = $this->piece(onSite: true);
        $photo = $piece->photographs()->firstOrFail();
        $this->assertSame('cover', $this->onSite($piece));

        // Nothing but a save writes it: the routes for the thumbnail read, or try again.
        $this->actingAs($this->editor)->getJson("/studio/artwork/{$piece->id}/thumbnail")
            ->assertOk()->assertJsonPath('thumbnail_state.state', 'none');
        $this->postJson("/studio/artwork/{$piece->id}/thumbnail/try-again")->assertStatus(422);
        $this->assertNull($this->thumbnail($piece));
        $this->assertSame('cover', $this->onSite($piece));

        $this->save($piece, ['thumbnail' => $this->definition($photo)])->assertOk();

        $this->assertSame('T', $this->onSite($piece));
        $thumbnail = $this->thumbnail($piece);
        $this->assertCount(3, $this->publicDisk()->allFiles('photos/'.$thumbnail?->public_token));
        $this->assertSame(1, DB::table('activity_log')->where('action', ActivityAction::Changed->value)->count());

        // A save refused at publish level changes nothing of it.
        $this->save($piece, ['title' => '', 'thumbnail' => $this->definition($photo, ['hides_source' => true])])->assertStatus(422);
        $this->assertFalse($this->thumbnail($piece)?->hides_source);
    }

    public function test_a_save_based_on_an_older_version_is_refused_and_writes_nothing(): void
    {
        $piece = $this->piece(onSite: true);
        $photo = $piece->photographs()->firstOrFail();
        $stale = (int) $piece->lock_version;
        $this->save($piece, ['summary' => 'Changed in another tab'])->assertOk();

        $this->save($piece, ['thumbnail' => $this->definition($photo)], $stale)
            ->assertStatus(409)
            ->assertJsonPath('outcome', 'conflict')
            ->assertJsonPath('record.values.thumbnail', null);

        $this->assertNull($this->thumbnail($piece));
    }

    public function test_null_removes_the_thumbnail_and_its_files_and_the_cover_comes_back(): void
    {
        $piece = $this->piece(onSite: true);
        $photo = $piece->photographs()->firstOrFail();
        $this->save($piece, ['thumbnail' => $this->definition($photo)])->assertOk();
        $token = (string) $this->thumbnail($piece)?->public_token;
        $this->assertSame('T', $this->onSite($piece));

        $this->save($piece, ['thumbnail' => null])
            ->assertOk()
            ->assertJsonPath('record.values.thumbnail', null)
            ->assertJsonPath('record.thumbnail_state.state', 'none');

        $this->assertNull($this->thumbnail($piece));
        $this->assertSame('cover', $this->onSite($piece));
        $this->assertFalse($this->publicDisk()->exists("photos/{$token}"));
        $this->assertSame([], $this->derivativesDisk()->allFiles('thumbnails'));
        // The photograph and its source are as they were.
        $this->assertCount(3, $this->publicFilesOf($photo));
        $this->assertSame($photo->checksum_sha256, $this->sourceChecksum($photo));
        $this->assertSame(2, DB::table('activity_log')->where('action', ActivityAction::Changed->value)->count());
    }

    public function test_a_photo_added_to_a_piece_on_the_site_can_be_its_thumbnail_from_the_same_save(): void
    {
        $piece = $this->piece(onSite: true);
        $cover = $piece->photographs()->firstOrFail();
        $added = $this->upload($this->editor, $piece->refresh(), $this->samples->jpeg(900, 900));
        $this->assertSame(PhotoState::Staged, $added->refresh()->state);

        $this->save($piece, [
            'photos' => [$this->item($cover), $this->item($added)],
            'thumbnail' => $this->definition($added, ['hides_source' => true]),
        ])->assertOk();

        $this->assertSame(PhotoState::Live, $added->refresh()->state);
        $this->assertSame('T', $this->onSite($piece));
        $this->assertSame($added->id, $this->thumbnail($piece)?->renderedPhotographId());
        $loaded = app(PublicCatalog::class)->piece((string) $piece->slug);
        $this->assertCount(1, app(PublicPresenter::class)->detail($loaded)->views, 'the hidden source is left out of the page');
        // Hidden from the sequence only: its whole-image files stay published.
        $this->assertCount(3, $this->publicFilesOf($added));
    }

    public function test_a_staged_source_saved_without_adopting_it_stays_private(): void
    {
        $piece = $this->piece(onSite: true);
        $added = $this->upload($this->editor, $piece->refresh());

        // The thumbnail names it, but the photo list of this save does not.
        $this->save($piece, ['thumbnail' => $this->definition($added)])->assertOk();

        $thumbnail = $this->thumbnail($piece);
        $this->assertTrue($thumbnail?->isCurrent(), 'made, privately');
        $this->assertSame('cover', $this->onSite($piece));
        $this->assertFalse(app(PhotoPublisher::class)->thumbnailShouldBePublic($thumbnail));
        $this->assertFalse($this->publicDisk()->exists('photos/'.$thumbnail->public_token));
    }

    public function test_removing_the_source_leaves_the_definition_dormant_and_restoring_it_wakes_it(): void
    {
        $piece = $this->piece(onSite: true);
        $source = $piece->photographs()->firstOrFail();
        $other = $this->upload($this->editor, $piece->refresh());
        $this->save($piece, ['photos' => [$this->item($source), $this->item($other)], 'thumbnail' => $this->definition($source)])->assertOk();
        $token = (string) $this->thumbnail($piece)?->public_token;
        $this->assertSame('T', $this->onSite($piece));

        $this->save($piece, ['photos' => [$this->item($other)], 'removed_photos' => [$source->id]])
            ->assertOk()
            ->assertJsonPath('record.values.thumbnail.photo_id', $source->id);

        $this->assertTrue($source->refresh()->trashed());
        $this->assertSame('cover', $this->onSite($piece));
        $this->assertFalse($this->publicDisk()->exists("photos/{$token}"));
        $this->assertSame(SizesState::Ready, $this->thumbnail($piece)?->render_state);

        // The piece can still be taken off and put back on the site: a
        // dormant definition is not an error.
        $this->postJson("/studio/artwork/{$piece->id}/unpublish", ['lock_version' => $piece->refresh()->lock_version])->assertOk();
        $this->postJson("/studio/artwork/{$piece->id}/publish", ['lock_version' => $piece->refresh()->lock_version])->assertOk();
        $this->assertSame('cover', $this->onSite($piece));

        $this->save($piece, ['photos' => [$this->item($other), $this->item($source)], 'removed_photos' => []])->assertOk();

        $this->assertFalse($source->refresh()->trashed());
        $this->assertSame('T', $this->onSite($piece));
        $this->assertNotSame($token, $this->thumbnail($piece)?->public_token);
    }

    public function test_replacing_the_source_moves_the_thumbnail_when_the_editor_says_so_and_the_old_crop_is_never_public_again(): void
    {
        $piece = $this->piece(onSite: true);
        $old = $piece->photographs()->firstOrFail();
        $this->save($piece, ['thumbnail' => $this->definition($old)])->assertOk();
        $token = (string) $this->thumbnail($piece)?->public_token;
        $new = $this->upload($this->editor, $piece->refresh(), $this->samples->jpeg(1000, 1000));

        // Before Save nothing on the site has changed.
        $this->assertSame('T', $this->onSite($piece));
        $this->assertTrue($this->publicDisk()->exists("photos/{$token}/large.webp"));

        $this->save($piece, [
            'photos' => [$this->item($new, replaces: $old->id)],
            'thumbnail' => $this->definition($new, ['crop' => ['x' => 0.0, 'y' => 0.0, 'width' => 0.5, 'height' => 0.5]]),
        ])->assertOk();

        $this->assertTrue($old->refresh()->trashed());
        $thumbnail = $this->thumbnail($piece);
        $this->assertSame($new->id, $thumbnail?->renderedPhotographId());
        $this->assertSame(['width' => 500, 'height' => 500], $thumbnail->renderedSizes()['large']);
        $this->assertSame('T', $this->onSite($piece));
        $this->assertFalse($this->publicDisk()->exists("photos/{$token}"), 'the crop of the replaced photograph is withdrawn');
        // Both sources are untouched.
        $this->assertSame($old->checksum_sha256, $this->sourceChecksum($old));
        $this->assertSame($new->checksum_sha256, $this->sourceChecksum($new));
    }

    public function test_replacing_the_source_without_moving_the_thumbnail_leaves_it_dormant(): void
    {
        $piece = $this->piece(onSite: true);
        $old = $piece->photographs()->firstOrFail();
        $this->save($piece, ['thumbnail' => $this->definition($old)])->assertOk();
        $token = (string) $this->thumbnail($piece)?->public_token;
        $new = $this->upload($this->editor, $piece->refresh());

        $this->save($piece, ['photos' => [$this->item($new, replaces: $old->id)]])->assertOk();

        $this->assertSame($old->id, $this->thumbnail($piece)?->photograph_id);
        $this->assertSame('cover', $this->onSite($piece));
        $this->assertFalse($this->publicDisk()->exists("photos/{$token}"));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unreadable(): array
    {
        $ok = ['photo_id' => 'PHOTO', 'crop' => self::CROP, 'preset' => 'square', 'mask' => null, 'hides_source' => false];

        return [
            'not a definition' => ['a thumbnail'],
            'no photograph' => [[...$ok, 'photo_id' => null]],
            'a photograph of another piece' => [[...$ok, 'photo_id' => 'OTHER']],
            'no crop' => [[...$ok, 'crop' => null]],
            'a crop past the edge' => [[...$ok, 'crop' => ['x' => 0.6, 'y' => 0.0, 'width' => 0.5, 'height' => 0.5]]],
            'a negative corner' => [[...$ok, 'crop' => ['x' => -0.1, 'y' => 0.0, 'width' => 0.5, 'height' => 0.5]]],
            'a sliver' => [[...$ok, 'crop' => ['x' => 0.0, 'y' => 0.0, 'width' => 0.001, 'height' => 0.5]]],
            'a crop that is not numbers' => [[...$ok, 'crop' => ['x' => 'left', 'y' => 0.0, 'width' => 0.5, 'height' => 0.5]]],
            'a crop with more in it' => [[...$ok, 'crop' => [...self::CROP, 'rotate' => 90]]],
            'an unknown preset' => [[...$ok, 'preset' => 'golden']],
            'an unknown mask' => [[...$ok, 'mask' => ['type' => 'star']]],
            'a mask with more in it' => [[...$ok, 'mask' => ['type' => 'ellipse', 'path' => 'M0 0']]],
            'hiding that is not yes or no' => [[...$ok, 'hides_source' => 'perhaps']],
            'more in it' => [[...$ok, 'source_path' => '/etc/passwd']],
        ];
    }

    #[DataProvider('unreadable')]
    public function test_a_thumbnail_that_cannot_be_read_is_refused(mixed $sent): void
    {
        $other = Artwork::factory()->create();
        $foreign = $this->upload($this->editor, $other);

        foreach ([false, true] as $onSite) {
            $piece = $this->piece($onSite);
            $photo = $piece->photographs()->firstOrFail();
            $value = is_array($sent) ? [...$sent, 'photo_id' => match ($sent['photo_id']) {
                'PHOTO' => $photo->id,
                'OTHER' => $foreign->id,
                default => $sent['photo_id'],
            }] : $sent;

            $response = $this->save($piece, ['summary' => 'Saved beside it', 'thumbnail' => $value])
                ->assertStatus(422)
                ->assertJsonPath('outcome', 'invalid');

            $this->assertContains('thumbnail', $response->json('unsaved_fields'));
            $this->assertStringContainsString('thumbnail', implode(' ', array_keys((array) $response->json('errors'))));
            $this->assertNull($this->thumbnail($piece));
            // A draft still saves its other fields; a piece on the site saves nothing.
            $this->assertSame(! $onSite, $piece->refresh()->summary === 'Saved beside it');
        }
    }

    public function test_try_again_makes_a_failed_thumbnail_again(): void
    {
        $piece = $this->piece();
        $photo = $piece->photographs()->firstOrFail();
        $this->originals()->move($photo->source_path, 'moved-away.jpg');

        $this->save($piece, ['thumbnail' => $this->definition($photo)])
            ->assertOk()
            ->assertJsonPath('record.thumbnail_state.state', 'failed')
            ->assertJsonPath('record.thumbnail_state.message', __('photos.thumbnail.failed.missing'));

        $this->originals()->move('moved-away.jpg', $photo->source_path);

        $this->actingAs(User::factory()->create())->postJson("/studio/artwork/{$piece->id}/thumbnail/try-again")->assertForbidden();
        $this->actingAs($this->editor)->postJson("/studio/artwork/{$piece->id}/thumbnail/try-again")
            ->assertOk()
            ->assertJsonPath('thumbnail_state.state', 'ready')
            ->assertJsonPath('thumbnail_state.message', null);
        $this->getJson("/studio/artwork/{$piece->id}/thumbnail")->assertOk()->assertJsonPath('thumbnail_state.state', 'ready');
        $this->postJson("/studio/artwork/{$piece->id}/thumbnail/try-again")->assertStatus(422);
    }
}
