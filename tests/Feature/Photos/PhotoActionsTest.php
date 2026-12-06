<?php

namespace Tests\Feature\Photos;

use App\Enums\ActivityAction;
use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Exceptions\PermanentDeletionException;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\Conversion\ConversionFailed;
use App\Photos\Conversion\ConversionOptions;
use App\Photos\Conversion\ConversionResult;
use App\Photos\Conversion\PhotoConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * The studio's photo actions (plan section 6, "What each action does"),
 * through their routes, and the preservation table: every row asserted by
 * the source's checksum before and after (D-039).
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

        $this->actingAs($this->editor)->deleteJson($this->url("/{$photo->id}"), ['lock_version' => $this->version()])->assertOk();
        $this->assertTrue($photo->refresh()->trashed());
        $this->assertSourcesUntouched($before, $photos, 'Removing a photo');

        $this->actingAs($this->editor)->postJson($this->url("/{$photo->id}/restore"), ['lock_version' => $this->version()])->assertOk();
        $this->assertSourcesUntouched($before, $photos, 'Restoring a photo');

        $replacement = $this->upload($this->editor, $this->piece);
        $photos[] = $replacement;
        $before = $this->checksums($photos);
        $this->actingAs($this->editor)->postJson($this->url("/{$photo->id}/replace"), ['lock_version' => $this->version(), 'replacement_id' => $replacement->id])->assertOk();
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

        $this->actingAs($this->editor)->deleteJson($this->url("/{$photo->id}"), ['lock_version' => $version])
            ->assertOk()
            ->assertJsonPath('outcome', 'saved')
            ->assertJsonPath('lock_version', $version + 1)
            ->assertJsonCount(0, 'photos')
            ->assertJsonPath('removed.0.id', $photo->id);

        $this->assertSoftDeleted('photographs', ['id' => $photo->id]);
        $this->assertTrue($this->originals()->exists($photo->source_path));
        $this->assertTrue($this->derivativesDisk()->exists("{$photo->id}/full.webp"));

        $entry = ActivityLogEntry::query()->latest('id')->firstOrFail();
        $this->assertSame(ActivityAction::PhotoRemoved, $entry->action);
        $this->assertStringContainsString('(Front)', $entry->summary);

        // Removing it again changes nothing.
        $this->actingAs($this->editor)->deleteJson($this->url("/{$photo->id}"), ['lock_version' => $version + 1])->assertStatus(422);
        $this->assertSame($version + 1, $this->version());
    }

    public function test_restore_puts_a_removed_photo_back_at_the_end(): void
    {
        $a = $this->upload($this->editor, $this->piece);
        $b = $this->upload($this->editor, $this->piece);
        $a->delete();

        $this->actingAs($this->editor)->postJson($this->url("/{$a->id}/restore"), ['lock_version' => $this->version()])
            ->assertOk()
            ->assertJsonPath('photos.0.id', $b->id)
            ->assertJsonPath('photos.1.id', $a->id);

        $this->assertFalse($a->refresh()->trashed());
        $this->assertSame(ActivityAction::PhotoRestored, ActivityLogEntry::query()->latest('id')->firstOrFail()->action);

        // Restoring one that is not removed is refused.
        $this->actingAs($this->editor)->postJson($this->url("/{$a->id}/restore"), ['lock_version' => $this->version()])->assertStatus(422);
    }

    public function test_replace_takes_the_old_ones_place_label_alt_text_and_state(): void
    {
        $first = $this->upload($this->editor, $this->piece);
        $old = $this->upload($this->editor, $this->piece);
        $last = $this->upload($this->editor, $this->piece);
        $old->forceFill(['label' => 'Reverse', 'alt_text' => 'The back of the stone'])->save();
        $new = $this->upload($this->editor, $this->piece);
        $new->forceFill(['state' => PhotoState::Staged])->save();

        $this->actingAs($this->editor)->postJson($this->url("/{$old->id}/replace"), ['lock_version' => $this->version(), 'replacement_id' => $new->id])
            ->assertOk()
            ->assertJsonPath('photos.0.id', $first->id)
            ->assertJsonPath('photos.1.id', $new->id)
            ->assertJsonPath('photos.2.id', $last->id)
            ->assertJsonPath('removed.0.id', $old->id)
            ->assertJsonPath('removed.0.replaced_by_id', $new->id);

        $new->refresh();
        $this->assertSame(['Reverse', 'The back of the stone', PhotoState::Live, 1], [$new->label, $new->alt_text, $new->state, $new->position]);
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

        foreach ([$old->id, $elsewhere->id, $removed->id, 999999] as $replacement) {
            $this->actingAs($this->editor)->postJson($this->url("/{$old->id}/replace"), ['lock_version' => $version, 'replacement_id' => $replacement])
                ->assertStatus(422);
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
            $this->actingAs($this->editor)->putJson($this->url('/order'), ['lock_version' => $version, 'order' => $wrong])->assertStatus(422);
        }

        $this->actingAs($this->editor)->putJson($this->url('/order'), ['lock_version' => $version, 'order' => [$c->id, $a->id, $b->id]])
            ->assertOk()
            ->assertJsonPath('photos.0.id', $c->id)
            ->assertJsonPath('photos.2.id', $b->id);
    }

    public function test_label_and_alt_text_are_set_tidied_and_limited(): void
    {
        $photo = $this->upload($this->editor, $this->piece);

        $this->actingAs($this->editor)->putJson($this->url("/{$photo->id}"), ['lock_version' => $this->version(), 'label' => "  Face \n 2 ", 'alt_text' => 'A hare on a grey stone'])
            ->assertOk()
            ->assertJsonPath('photos.0.label', 'Face 2')
            ->assertJsonPath('photos.0.alt_text', 'A hare on a grey stone');

        $this->actingAs($this->editor)->putJson($this->url("/{$photo->id}"), ['lock_version' => $this->version(), 'label' => '', 'alt_text' => null])
            ->assertOk()
            ->assertJsonPath('photos.0.label', null);

        $this->actingAs($this->editor)->putJson($this->url("/{$photo->id}"), ['lock_version' => $this->version(), 'label' => str_repeat('x', 101), 'alt_text' => 'ok'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['label']);
    }

    public function test_a_stale_version_changes_nothing_and_says_so(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $stale = $this->version();
        $this->piece->refresh()->forceFill(['title' => 'Changed in another tab'])->saveIfVersion($stale);

        foreach ([
            ['deleteJson', "/{$photo->id}", []],
            ['putJson', "/{$photo->id}", ['label' => 'Front', 'alt_text' => 'x']],
            ['putJson', '/order', ['order' => [$photo->id]]],
        ] as [$method, $path, $body]) {
            $this->actingAs($this->editor)->{$method}($this->url($path), ['lock_version' => $stale, ...$body])
                ->assertStatus(409)
                ->assertJsonPath('outcome', 'conflict')
                ->assertJsonPath('lock_version', $stale + 1);
        }

        $this->assertFalse($photo->refresh()->trashed());
        $this->assertNull($photo->label);
        $this->assertSame($stale + 1, $this->version());
    }

    public function test_a_change_for_someone_else_is_refused_unread(): void
    {
        $photo = $this->upload($this->editor, $this->piece);

        $this->actingAs($this->editor)
            ->withHeaders(['X-Studio-User' => (string) ($this->editor->id + 1000)])
            ->deleteJson($this->url("/{$photo->id}"), ['lock_version' => $this->version()])
            ->assertForbidden()
            ->assertJsonPath('outcome', 'other_user');

        $this->assertFalse($photo->refresh()->trashed());
    }

    public function test_a_photograph_of_another_piece_or_kind_is_not_found_here(): void
    {
        $elsewhere = $this->upload($this->editor, Artwork::factory()->create());
        $page = Page::factory()->create();
        $picture = $this->upload($this->editor, $page);

        $this->actingAs($this->editor)->getJson($this->url("/{$elsewhere->id}"))->assertNotFound();
        $this->actingAs($this->editor)->deleteJson($this->url("/{$elsewhere->id}"), ['lock_version' => $this->version()])->assertNotFound();
        $this->actingAs($this->editor)->getJson($this->url("/{$picture->id}/source"))->assertNotFound();
        $this->actingAs($this->editor)->getJson("/studio/pages/{$page->id}/photos/{$elsewhere->id}/source")->assertNotFound();

        $this->assertFalse($elsewhere->refresh()->trashed());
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
