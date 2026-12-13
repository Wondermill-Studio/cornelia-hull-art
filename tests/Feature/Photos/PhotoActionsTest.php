<?php

namespace Tests\Feature\Photos;

use App\Actions\Photos\DescribePhoto;
use App\Actions\Photos\PhotoActionRefused;
use App\Actions\Photos\RemovePhoto;
use App\Actions\Photos\ReorderPhotos;
use App\Actions\Photos\ReplacePhoto;
use App\Actions\Photos\RestorePhoto;
use App\Enums\ActivityAction;
use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Exceptions\PermanentDeletionException;
use App\Models\Exceptions\StaleVersionException;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\Conversion\ConversionFailed;
use App\Photos\Conversion\ConversionOptions;
use App\Photos\Conversion\ConversionResult;
use App\Photos\Conversion\PhotoConverter;
use App\Saving\ArtworkForm;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * The studio's photo actions (plan section 6, "What each action does") and
 * the preservation table: every row asserted by the source's checksum before
 * and after (D-039). The actions are reached only through the piece's or
 * page's save (D-129, D-133); no photo route of their own changes a
 * photograph (independent review of 7773a05).
 */
class PhotoActionsTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private User $editor;

    private Artwork $piece;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
        $this->piece = Artwork::factory()->create();
    }

    private function version(): int
    {
        return (int) Artwork::withTrashed()->whereKey($this->piece->id)->value('lock_version');
    }

    private function url(string $path = ''): string
    {
        return "/studio/artwork/{$this->piece->id}/photos".$path;
    }

    /**
     * The piece's save, with the values as stored changed by $change.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $change
     */
    private function save(Closure $change): TestResponse
    {
        $values = $change(app(ArtworkForm::class)->values($this->piece->refresh()));

        return $this->actingAs($this->editor)->putJson("/studio/artwork/{$this->piece->id}", [
            'save_id' => (string) Str::uuid(), 'lock_version' => $this->version(), 'values' => $values,
        ]);
    }

    /**
     * @param  list<Photograph>  $photos
     * @return array<int, string|null>
     */
    private function checksums(array $photos): array
    {
        $sums = [];

        foreach ($photos as $photo) {
            $sums[$photo->id] = $this->sourceChecksum($photo->refresh());
        }

        return $sums;
    }

    /**
     * @param  array<int, string|null>  $before
     * @param  list<Photograph>  $photos
     */
    private function assertSourcesUntouched(array $before, array $photos, string $action): void
    {
        $this->assertSame($before, $this->checksums($photos), "{$action} changed a source photograph.");

        foreach ($photos as $photo) {
            $this->assertSame($photo->checksum_sha256, $before[$photo->id], "{$action}: the stored checksum no longer matches.");
            $this->assertNotNull(Photograph::withTrashed()->find($photo->id), "{$action} deleted a photograph's row.");
        }
    }

    public function test_every_row_of_the_preservation_table_leaves_the_source_as_uploaded(): void
    {
        $photo = $this->upload($this->editor, $this->piece, $this->samples->jpegWithMetadata());
        $other = $this->upload($this->editor, $this->piece);
        $photos = [$photo, $other];
        $before = $this->checksums($photos);
        $this->assertSame([$photo->checksum_sha256, $other->checksum_sha256], array_values($before), 'Upload: stored once, as sent.');

        $this->artisan('photos:regenerate', ['--photo' => [$photo->id], '--now' => true])->assertSuccessful();
        $this->assertSourcesUntouched($before, $photos, 'Regenerating sizes');

        $this->artisan('photos:regenerate', ['--all' => true])->assertSuccessful();
        $this->assertSourcesUntouched($before, $photos, 'Regenerating every size on the queue');

        // Removing, restoring and replacing travel in the piece's save.
        $this->save(fn (array $values) => [
            ...$values,
            'photos' => array_values(array_filter($values['photos'], fn (array $item) => $item['id'] !== $photo->id)),
            'removed_photos' => [$photo->id],
        ])->assertOk();
        $this->assertTrue($photo->refresh()->trashed());
        $this->assertSourcesUntouched($before, $photos, 'Removing a photo');

        $this->save(fn (array $values) => [
            ...$values,
            'photos' => [...$values['photos'], ['id' => $photo->id, 'label' => '', 'alt_text' => '', 'replaces' => null]],
        ])->assertOk();
        $this->assertFalse($photo->refresh()->trashed());
        $this->assertSourcesUntouched($before, $photos, 'Restoring a photo');

        $replacement = $this->upload($this->editor, $this->piece);
        $photos[] = $replacement;
        $before = $this->checksums($photos);
        $this->save(fn (array $values) => [
            ...$values,
            'photos' => array_values(array_map(
                fn (array $item) => $item['id'] === $photo->id ? [...$item, 'id' => $replacement->id, 'replaces' => $photo->id] : $item,
                array_filter($values['photos'], fn (array $item) => $item['id'] !== $replacement->id),
            )),
        ])->assertOk();
        $this->assertTrue($photo->refresh()->trashed());
        $this->assertSame($replacement->id, $photo->replaced_by_id);
        $this->assertSourcesUntouched($before, $photos, 'Replacing a photo');

        $this->piece->refresh()->publish();
        $this->piece->delete();
        $this->assertSourcesUntouched($before, $photos, 'Moving the piece to the trash');

        $this->piece->restore();
        $this->assertSourcesUntouched($before, $photos, 'Restoring the piece');

        foreach (['photos:reconcile', 'photos:verify', 'photos:clean-temp'] as $command) {
            $this->artisan($command)->run();
            $this->assertSourcesUntouched($before, $photos, $command);
        }

        // Permanent deletion is not available.
        $this->expectException(PermanentDeletionException::class);
        $photo->forceDelete();
    }

    public function test_the_list_shows_photos_in_order_and_removed_ones_apart(): void
    {
        $a = $this->upload($this->editor, $this->piece);
        $b = $this->upload($this->editor, $this->piece);
        $b->delete();

        $this->actingAs($this->editor)->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('lock_version', $this->version())
            ->assertJsonPath('photos.0.id', $a->id)
            ->assertJsonPath('photos.0.sizes_state', 'ready')
            ->assertJsonPath('photos.0.sizes.thumbnail.width', 480)
            ->assertJsonCount(1, 'photos')
            ->assertJsonPath('removed.0.id', $b->id)
            ->assertJsonPath('removed.0.standing', 'removed');
    }

    public function test_remove_is_a_soft_delete_and_is_logged(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $photo->forceFill(['label' => 'Front'])->save();
        $version = $this->version();

        app(RemovePhoto::class)($this->piece, $version, $photo);

        $this->assertSame($version + 1, $this->version());
        $this->assertSoftDeleted('photographs', ['id' => $photo->id]);
        $this->assertTrue($this->originals()->exists($photo->source_path));
        $this->assertTrue($this->derivativesDisk()->exists("{$photo->id}/full.webp"));
        $this->actingAs($this->editor)->getJson($this->url())
            ->assertJsonCount(0, 'photos')
            ->assertJsonPath('removed.0.id', $photo->id);

        $entry = ActivityLogEntry::query()->latest('id')->firstOrFail();
        $this->assertSame(ActivityAction::PhotoRemoved, $entry->action);
        $this->assertStringContainsString('(Front)', $entry->summary);

        // Removing it again changes nothing.
        $this->assertRefused(fn () => app(RemovePhoto::class)($this->piece, $version + 1, $photo));
        $this->assertSame($version + 1, $this->version());
    }

    public function test_restore_puts_a_removed_photo_back_at_the_end(): void
    {
        $a = $this->upload($this->editor, $this->piece);
        $b = $this->upload($this->editor, $this->piece);
        $a->delete();

        app(RestorePhoto::class)($this->piece, $this->version(), $a);

        $this->actingAs($this->editor)->getJson($this->url())
            ->assertJsonPath('photos.0.id', $b->id)
            ->assertJsonPath('photos.1.id', $a->id);
        $this->assertFalse($a->refresh()->trashed());
        $this->assertSame(ActivityAction::PhotoRestored, ActivityLogEntry::query()->latest('id')->firstOrFail()->action);

        // Restoring one that is not removed is refused.
        $this->assertRefused(fn () => app(RestorePhoto::class)($this->piece, $this->version(), $a));
    }

    public function test_replace_takes_the_old_ones_place_label_alt_text_and_state(): void
    {
        $first = $this->upload($this->editor, $this->piece);
        $old = $this->upload($this->editor, $this->piece);
        $last = $this->upload($this->editor, $this->piece);
        $old->forceFill(['label' => 'Reverse', 'alt_text' => 'The back of the stone', 'caption' => 'Signed on the back'])->save();
        $new = $this->upload($this->editor, $this->piece);
        $new->forceFill(['state' => PhotoState::Staged])->save();

        app(ReplacePhoto::class)($this->piece, $this->version(), $old, $new);

        $this->actingAs($this->editor)->getJson($this->url())
            ->assertJsonPath('photos.0.id', $first->id)
            ->assertJsonPath('photos.1.id', $new->id)
            ->assertJsonPath('photos.2.id', $last->id)
            ->assertJsonPath('removed.0.id', $old->id)
            ->assertJsonPath('removed.0.replaced_by_id', $new->id);

        $new->refresh();
        $this->assertSame(['Reverse', 'The back of the stone', PhotoState::Live, 1], [$new->label, $new->alt_text, $new->state, $new->position]);
        $this->assertSame('Signed on the back', $new->caption, 'the caption visitors were shown goes with the place');
        $this->assertTrue($old->refresh()->trashed());
        $this->assertSame($new->id, $old->replaced_by_id);
        $this->assertSame(ActivityAction::PhotoReplaced, ActivityLogEntry::query()->latest('id')->firstOrFail()->action);
    }

    public function test_replace_refuses_what_makes_no_sense(): void
    {
        $old = $this->upload($this->editor, $this->piece);
        $elsewhere = $this->upload($this->editor, Artwork::factory()->create());
        $removed = $this->upload($this->editor, $this->piece);
        $removed->delete();
        $version = $this->version();

        foreach ([$old, $elsewhere, $removed->refresh()] as $replacement) {
            $this->assertRefused(fn () => app(ReplacePhoto::class)($this->piece, $version, $old, $replacement), (string) $replacement->id);
        }

        $this->assertSame($version, $this->version());
        $this->assertFalse($old->refresh()->trashed());
    }

    public function test_reorder_needs_every_photo_once(): void
    {
        $a = $this->upload($this->editor, $this->piece);
        $b = $this->upload($this->editor, $this->piece);
        $c = $this->upload($this->editor, $this->piece);
        $version = $this->version();

        foreach ([[$a->id, $b->id], [$a->id, $b->id, $c->id, 999], [$a->id, $a->id, $b->id]] as $wrong) {
            $this->assertRefused(fn () => app(ReorderPhotos::class)($this->piece, $version, $wrong), implode(',', $wrong));
        }

        app(ReorderPhotos::class)($this->piece, $version, [$c->id, $a->id, $b->id]);

        $this->actingAs($this->editor)->getJson($this->url())
            ->assertJsonPath('photos.0.id', $c->id)
            ->assertJsonPath('photos.2.id', $b->id);
    }

    public function test_label_and_alt_text_are_set_and_tidied(): void
    {
        $photo = $this->upload($this->editor, $this->piece);

        app(DescribePhoto::class)($this->piece, $this->version(), $photo, "  Face \n 2 ", 'A hare on a grey stone');
        $this->assertSame(['Face 2', 'A hare on a grey stone'], [$photo->refresh()->label, $photo->alt_text]);

        app(DescribePhoto::class)($this->piece, $this->version(), $photo, '', null);
        $this->assertSame([null, null], [$photo->refresh()->label, $photo->alt_text]);
    }

    public function test_the_caption_is_kept_unless_one_is_given(): void
    {
        $photo = $this->upload($this->editor, $this->piece);

        app(DescribePhoto::class)($this->piece, $this->version(), $photo, 'crop 2', 'A hare', "  Seen from \n the left ");
        $this->assertSame(['crop 2', 'Seen from the left'], [$photo->refresh()->label, $photo->caption]);

        // Relabelled and described again without a caption: it stays.
        app(DescribePhoto::class)($this->piece, $this->version(), $photo, 'keeper', 'A hare on a stone');
        $this->assertSame(['keeper', 'Seen from the left'], [$photo->refresh()->label, $photo->caption]);

        // Given as nothing: it goes, and the label does not.
        app(DescribePhoto::class)($this->piece, $this->version(), $photo, 'keeper', 'A hare on a stone', '');
        $this->assertSame(['keeper', null], [$photo->refresh()->label, $photo->caption]);
    }

    public function test_a_stale_version_changes_nothing(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $stale = $this->version();
        $this->piece->refresh()->forceFill(['title' => 'Changed in another tab'])->saveIfVersion($stale);

        foreach ([
            fn () => app(RemovePhoto::class)($this->piece, $stale, $photo),
            fn () => app(DescribePhoto::class)($this->piece, $stale, $photo, 'Front', 'x'),
            fn () => app(ReorderPhotos::class)($this->piece, $stale, [$photo->id]),
        ] as $change) {
            try {
                $change();
                $this->fail('A change based on an old version was made.');
            } catch (StaleVersionException) {
                // Refused, as it should be.
            }
        }

        $this->assertFalse($photo->refresh()->trashed());
        $this->assertNull($photo->label);
        $this->assertSame($stale + 1, $this->version());
    }

    /**
     * D-129, D-133: no photo route changes a photograph on its own. The only
     * photo routes that write are the upload ticket and "try again" (the
     * sizes made again); arranging, describing, removing, restoring and
     * replacing travel in the piece's or page's save. A route added here
     * must not let a piece or page on the site change outside its Save.
     */
    public function test_the_only_photo_routes_that_write_are_the_ticket_and_try_again(): void
    {
        $writing = collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => str_contains($route->uri(), '/photos'))
            ->flatMap(fn (Route $route) => array_map(
                fn (string $method) => "{$method} {$route->uri()}",
                array_values(array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS'])),
            ))
            ->sort()->values()->all();

        $this->assertSame([
            'POST studio/artwork/{artwork}/photos/tickets',
            'POST studio/artwork/{artwork}/photos/{photo}/try-again',
            'POST studio/made-to-order/{series}/photos/tickets',
            'POST studio/made-to-order/{series}/photos/{photo}/try-again',
            'POST studio/pages/{page}/photos/tickets',
            'POST studio/pages/{page}/photos/{photo}/try-again',
            'POST uploads/photos',
        ], $writing);
    }

    public function test_the_former_change_routes_are_not_found(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $version = $this->version();

        foreach ([
            ['deleteJson', "/{$photo->id}", []],
            ['putJson', "/{$photo->id}", ['label' => 'Front', 'alt_text' => 'x']],
            ['putJson', '/order', ['order' => [$photo->id]]],
            ['postJson', "/{$photo->id}/restore", []],
            ['postJson', "/{$photo->id}/replace", ['replacement_id' => $photo->id]],
        ] as [$method, $path, $body]) {
            $status = $this->actingAs($this->editor)->{$method}($this->url($path), ['lock_version' => $version, ...$body])->status();
            $this->assertContains($status, [404, 405], "{$method} {$path} answered {$status}.");
        }

        $this->assertFalse($photo->refresh()->trashed());
        $this->assertNull($photo->label);
        $this->assertSame($version, $this->version());
    }

    /** A piece on the site with one described photograph. */
    private function publishedPiece(): Artwork
    {
        $piece = Artwork::factory()->create(['title' => 'Sleeping fox']);
        $photo = $this->upload($this->editor, $piece);
        $photo->forceFill(['alt_text' => 'A fox asleep on a round stone'])->save();
        $piece->refresh()->publish();

        return $piece->refresh();
    }

    private function versionOf(Artwork $piece): int
    {
        return (int) Artwork::withTrashed()->whereKey($piece->id)->value('lock_version');
    }

    /**
     * D-129: a piece on the site changes only at Save. The former remove
     * route is gone, so it cannot strip the piece of its only photograph
     * (independent review of 7773a05).
     */
    public function test_no_separate_request_can_strip_a_piece_on_the_site_of_its_only_photo(): void
    {
        $piece = $this->publishedPiece();
        $cover = $piece->photographs()->firstOrFail();
        $public = $this->publicFilesOf($cover);
        $this->assertNotSame([], $public);

        $this->actingAs($this->editor)
            ->deleteJson("/studio/artwork/{$piece->id}/photos/{$cover->id}", ['lock_version' => $this->versionOf($piece)]);

        $this->assertFalse($cover->refresh()->trashed(), 'A published piece lost its only photograph without Save.');
        $this->assertSame($public, $this->publicFilesOf($cover), 'Public copies were withdrawn without Save.');
    }

    public function test_no_separate_request_can_blank_the_alt_text_of_a_photo_on_the_site(): void
    {
        $piece = $this->publishedPiece();
        $cover = $piece->photographs()->firstOrFail();

        $this->actingAs($this->editor)
            ->putJson("/studio/artwork/{$piece->id}/photos/{$cover->id}", [
                'lock_version' => $this->versionOf($piece), 'label' => null, 'alt_text' => null,
            ]);

        $this->assertSame('A fox asleep on a round stone', $cover->refresh()->alt_text, 'Publish-level rule bypassed outside Save.');
    }

    public function test_no_separate_request_puts_a_removed_photo_back_on_the_site_without_save(): void
    {
        $piece = $this->publishedPiece();
        $cover = $piece->photographs()->firstOrFail();
        $second = $this->upload($this->editor, $piece);
        $values = app(ArtworkForm::class)->values($piece->refresh());
        // Adopt the second photo with Save, then remove it with Save.
        $values['photos'][] = ['id' => $second->id, 'label' => '', 'alt_text' => 'Detail', 'replaces' => null];
        $this->actingAs($this->editor)->putJson("/studio/artwork/{$piece->id}", ['save_id' => (string) Str::uuid(), 'lock_version' => $this->versionOf($piece), 'values' => $values])->assertOk();
        $values = app(ArtworkForm::class)->values($piece->refresh());
        $values['photos'] = [['id' => $cover->id, 'label' => '', 'alt_text' => 'A fox asleep on a round stone', 'replaces' => null]];
        $values['removed_photos'] = [$second->id];
        $this->putJson("/studio/artwork/{$piece->id}", ['save_id' => (string) Str::uuid(), 'lock_version' => $this->versionOf($piece), 'values' => $values])->assertOk();
        $this->assertTrue($second->refresh()->trashed());
        $this->assertSame([], $this->publicFilesOf($second));

        $this->postJson("/studio/artwork/{$piece->id}/photos/{$second->id}/restore", ['lock_version' => $this->versionOf($piece)]);

        $this->assertSame([], $this->publicFilesOf($second), 'A removed photo went public again without Save.');
    }

    public function test_a_change_for_someone_else_is_refused_unread(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $this->derivativesDisk()->deleteDirectory((string) $photo->id);
        $photo->forceFill(['sizes_state' => SizesState::Failed, 'sizes_error' => 'too_big', 'sizes' => null])->save();

        $this->actingAs($this->editor)
            ->withHeaders(['X-Studio-User' => (string) ($this->editor->id + 1000)])
            ->postJson($this->url("/{$photo->id}/try-again"))
            ->assertForbidden()
            ->assertJsonPath('outcome', 'other_user');

        $this->assertSame(SizesState::Failed, $photo->refresh()->sizes_state);
    }

    public function test_a_photograph_of_another_piece_or_kind_is_not_found_here(): void
    {
        $elsewhere = $this->upload($this->editor, Artwork::factory()->create());
        $page = Page::factory()->create();
        $picture = $this->upload($this->editor, $page);

        $this->actingAs($this->editor)->getJson($this->url("/{$elsewhere->id}"))->assertNotFound();
        $this->actingAs($this->editor)->postJson($this->url("/{$elsewhere->id}/try-again"))->assertNotFound();
        $this->actingAs($this->editor)->getJson($this->url("/{$picture->id}/source"))->assertNotFound();
        $this->actingAs($this->editor)->getJson("/studio/pages/{$page->id}/photos/{$elsewhere->id}/source")->assertNotFound();

        $this->assertFalse($elsewhere->refresh()->trashed());
    }

    private function assertRefused(Closure $change, string $case = ''): void
    {
        try {
            $change();
            $this->fail("The action was not refused {$case}.");
        } catch (PhotoActionRefused) {
            // Refused, as it should be.
        }
    }

    public function test_try_again_after_a_failure_makes_the_sizes(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $this->derivativesDisk()->deleteDirectory((string) $photo->id);
        $photo->forceFill(['sizes_state' => SizesState::Failed, 'sizes_error' => 'too_big', 'sizes' => null])->save();

        $this->actingAs($this->editor)->getJson($this->url("/{$photo->id}"))
            ->assertJsonPath('photo.sizes_state', 'failed')
            ->assertJsonPath('photo.sizes_message', __('photos.failed.too_big'));

        $this->actingAs($this->editor)->postJson($this->url("/{$photo->id}/try-again"))
            ->assertOk()
            ->assertJsonPath('photo.sizes_state', 'ready');

        $this->assertTrue($this->derivativesDisk()->exists("{$photo->id}/full.webp"));

        // Only a failed one can be tried again.
        $this->actingAs($this->editor)->postJson($this->url("/{$photo->id}/try-again"))->assertStatus(422);
    }

    public function test_a_failing_conversion_is_tried_a_bounded_number_of_times_then_shown_as_failed(): void
    {
        config(['queue.default' => 'database', 'photos.generation.backoff_seconds' => [0, 0], 'photos.generation.tries' => 3]);
        $photo = $this->upload($this->editor, $this->piece);
        $this->assertSame(SizesState::Pending, $photo->refresh()->sizes_state);

        // Every attempt runs out of memory.
        $this->app->bind(PhotoConverter::class, fn () => new class(ConversionOptions::fromConfig()) extends PhotoConverter
        {
            public function convert(string $sourcePath, string $kind, string $directory): ConversionResult
            {
                throw new ConversionFailed('too_big');
            }
        });

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->artisan('queue:work', ['--once' => true, '--stop-when-empty' => true])->run();
            $photo->refresh();
            $this->assertSame($attempt, $photo->sizes_attempts);
            $this->assertSame($attempt < 3 ? SizesState::Pending : SizesState::Failed, $photo->sizes_state, "after attempt {$attempt}");
        }

        $this->assertSame('too_big', $photo->sizes_error);
        $this->assertSame(0, DB::table('jobs')->count(), 'It is not tried again.');
        $this->assertTrue($this->originals()->exists($photo->source_path));
    }

    public function test_generation_gives_up_visibly_and_the_source_is_safe(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $before = $this->sourceChecksum($photo);
        $sizes = $photo->sizes;

        // A source that cannot be read: generation fails at once, permanently.
        $broken = Photograph::query()->findOrFail($photo->id);
        $broken->forceFill(['mime_type' => 'image/png'])->save();
        $this->artisan('photos:regenerate', ['--photo' => [$photo->id]])->assertSuccessful();

        // It had sizes, so it keeps them, and the studio says why and offers Try again.
        $photo->refresh();
        $this->assertSame([SizesState::Ready, 'unreadable', $sizes], [$photo->sizes_state, $photo->sizes_error, $photo->sizes]);
        $this->actingAs($this->editor)->getJson($this->url("/{$photo->id}"))
            ->assertJsonPath('photo.sizes_message', __('photos.kept.unreadable'));
        $this->actingAs($this->editor)->postJson($this->url("/{$photo->id}/try-again"))->assertOk();

        // Without sizes to keep, it is marked failed.
        $this->derivativesDisk()->deleteDirectory((string) $photo->id);
        $this->artisan('photos:regenerate', ['--photo' => [$photo->id]])->assertSuccessful();
        $photo->refresh();
        $this->assertSame([SizesState::Failed, 'unreadable'], [$photo->sizes_state, $photo->sizes_error]);

        $this->assertSame($before, $this->sourceChecksum($photo));
        $this->assertTrue(Storage::disk('originals')->exists($photo->source_path));
    }

    /**
     * TrashesNeverDeletes refuses the model's forceDelete(), and its query
     * builder refuses the builder's (independent review of 6a83d6a).
     */
    public function test_no_way_of_force_deleting_a_photograph_row(): void
    {
        $photo = $this->upload($this->editor, Artwork::factory()->create());

        try {
            Photograph::query()->whereKey($photo->id)->forceDelete();
            $this->fail('The query builder force-deleted a photograph row.');
        } catch (PermanentDeletionException) {
            // Refused: as it should be.
        }

        $this->assertNotNull(Photograph::withTrashed()->find($photo->id), 'The query builder deleted a photograph row for good.');
    }
}
