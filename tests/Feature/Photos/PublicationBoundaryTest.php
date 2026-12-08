<?php

namespace Tests\Feature\Photos;

use App\Actions\Photos\RemovePhoto;
use App\Actions\Photos\ReplacePhoto;
use App\Actions\Photos\RestorePhoto;
use App\Actions\Photos\StagedPhotos;
use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Jobs\GeneratePhotoSizes;
use App\Models\Artwork;
use App\Models\Contracts\HasPhotographs;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\Conversion\ConversionFailed;
use App\Photos\Conversion\ConversionOptions;
use App\Photos\Conversion\ConversionResult;
use App\Photos\Conversion\PhotoConverter;
use App\Photos\PhotoPublisher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * The media boundary (D-076, D-081): a photograph's files are on the public
 * disk exactly when its piece or page is on the site and not in the trash,
 * the photograph is live (not staged, not removed), and its sizes exist.
 * Every combination is checked against the files actually on the public
 * disk; then each change that moves a photograph across the boundary.
 */
class PublicationBoundaryTest extends TestCase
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

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function matrix(): array
    {
        $owners = [
            'artwork draft' => false,
            'artwork on the site' => true,
            'artwork hidden' => false,
            'artwork on the site, in the trash' => false,
            'artwork draft, in the trash' => false,
            'page draft' => false,
            'page on the site' => true,
            'page on the site, in the trash' => false,
        ];
        $photos = [
            'live, ready' => true,
            'staged, ready' => false,
            'removed, ready' => false,
            'removed staged, ready' => false,
            'live, preparing' => false,
            'live, regenerating' => true,
            'live, failed' => false,
        ];
        $cases = [];

        foreach ($owners as $owner => $ownerOnSite) {
            foreach ($photos as $photo => $photoEligible) {
                $cases["{$owner} / {$photo}"] = [$owner, $photo, $ownerOnSite && $photoEligible];
            }
        }

        return $cases;
    }

    #[DataProvider('matrix')]
    public function test_a_photograph_is_public_exactly_when_the_rule_says(string $ownerState, string $photoState, bool $public): void
    {
        $owner = str_starts_with($ownerState, 'artwork') ? Artwork::factory()->create() : Page::factory()->create();
        // Uploaded to a draft, so live; its sizes are made at once.
        $photo = $this->upload($this->editor, $owner);
        $this->assertSame(SizesState::Ready, $photo->sizes_state);

        // A page's picture is placed in its main text.
        if ($owner instanceof Page) {
            $owner->forceFill(['body' => "<p>Words</p><figure data-photo=\"{$photo->id}\"></figure>"])->save();
        }

        match ($photoState) {
            'staged, ready' => $photo->forceFill(['state' => PhotoState::Staged])->save(),
            'removed, ready' => $photo->delete(),
            'removed staged, ready' => $photo->forceFill(['state' => PhotoState::Staged])->save() && $photo->delete(),
            'live, preparing' => $photo->forceFill(['sizes_state' => SizesState::Pending])->save(),
            'live, regenerating' => $photo->forceFill(['sizes_state' => SizesState::Regenerating])->save(),
            'live, failed' => $photo->forceFill(['sizes_state' => SizesState::Failed, 'sizes_error' => 'other'])->save(),
            default => null,
        };

        // The owner's own model events bring its photographs into line.
        match ($ownerState) {
            'artwork on the site', 'page on the site' => $owner->publish(),
            'artwork hidden' => $owner instanceof Artwork ? $owner->publish()->archive() : null,
            'artwork on the site, in the trash', 'page on the site, in the trash' => $owner->publish()->delete(),
            'artwork draft, in the trash' => $owner->delete(),
            default => null,
        };

        $publisher = app(PhotoPublisher::class);
        $this->assertSame($public, $publisher->shouldBePublic($photo->refresh()));

        // And the files say the same, after any sync and after reconcile.
        foreach (['as left by the events', 'after photos:reconcile'] as $moment) {
            if ($moment === 'after photos:reconcile') {
                $this->artisan('photos:reconcile')->run();
            }

            $files = $this->publicFiles();

            if ($public) {
                $token = $photo->refresh()->public_token;
                $this->assertEqualsCanonicalizing(
                    ["photos/{$token}/thumbnail.webp", "photos/{$token}/gallery.webp", "photos/{$token}/full.webp"],
                    $files,
                    $moment,
                );

                foreach (['thumbnail', 'gallery', 'full'] as $size) {
                    $this->assertSame(
                        $this->derivativesDisk()->get("{$photo->id}/{$size}.webp"),
                        $this->publicDisk()->get("photos/{$token}/{$size}.webp"),
                    );
                    $this->assertSame($this->publicDisk()->url("photos/{$token}/{$size}.webp"), $publisher->url($photo, $size));
                }
            } else {
                $this->assertSame([], $files, $moment);
                $this->assertNull($publisher->url($photo, 'full'));
            }
        }

        // Never a source or anything else of ours on the public disk.
        foreach ($this->publicDisk()->allFiles() as $file) {
            $this->assertStringEndsWith('.webp', $file);
            $this->assertStringNotContainsString($photo->checksum_sha256, (string) $this->publicDisk()->get($file));
        }
    }

    public function test_publishing_unpublishing_hiding_trashing_and_restoring_move_the_public_copies(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);
        $this->assertSame([], $this->publicFiles());

        $piece->publish();
        $this->assertCount(3, $this->publicFilesOf($photo));
        $first = $photo->refresh()->public_token;

        $piece->unpublish();
        $this->assertSame([], $this->publicFiles());
        $this->assertNotSame($first, $photo->refresh()->public_token, 'A withdrawn address must not come back.');

        $piece->publish();
        $second = $photo->refresh()->public_token;
        $this->assertCount(3, $this->publicFilesOf($photo));

        $piece->archive();
        $this->assertSame([], $this->publicFiles());

        $piece->publish();
        $this->assertCount(3, $this->publicFiles());

        $piece->delete();
        $this->assertSame([], $this->publicFiles());

        $piece->restore();
        // Comes back as it was, including on the site, under a new address.
        $this->assertCount(3, $this->publicFilesOf($photo));
        $this->assertNotContains($photo->refresh()->public_token, [$first, $second]);
    }

    public function test_a_change_inside_a_transaction_that_rolls_back_publishes_nothing(): void
    {
        $piece = Artwork::factory()->create();
        $this->upload($this->editor, $piece);

        try {
            DB::transaction(function () use ($piece): void {
                $piece->publish();

                throw new \RuntimeException('Something failed after publishing.');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame([], $this->publicFiles());
    }

    public function test_removing_restoring_and_replacing_a_photograph_of_a_piece_on_the_site(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);
        $piece->publish();
        $this->assertCount(3, $this->publicFilesOf($photo));

        $owner = $this->owner($piece);
        app(RemovePhoto::class)($owner, $owner->lock_version, $photo);
        $this->assertSame([], $this->publicFiles());

        $owner = $this->owner($piece);
        app(RestorePhoto::class)($owner, $owner->lock_version, $photo);
        $this->assertCount(3, $this->publicFilesOf($photo));

        // A replacement uploaded now is staged (the piece is on the site).
        $new = $this->upload($this->editor, $piece);
        $this->assertSame(PhotoState::Staged, $new->state);
        $this->assertCount(3, $this->publicFiles());
        $token = $photo->refresh()->public_token;

        // Asking for the replacement changes nothing public (D-067, D-127):
        // the old photo stays live and public, the new one staged.
        $owner = $this->owner($piece);
        app(ReplacePhoto::class)($owner, $owner->lock_version, $photo, $new);

        $this->assertFalse($photo->refresh()->trashed());
        $this->assertSame([PhotoState::Live, $new->id, $token], [$photo->state, $photo->replaced_by_id, $photo->public_token]);
        $this->assertSame(PhotoState::Staged, $new->refresh()->state);
        $this->assertCount(3, $this->publicFilesOf($photo));
        $this->assertCount(3, $this->publicFiles());

        // Her Save makes it.
        DB::transaction(fn () => app(StagedPhotos::class)->adopt($this->owner($piece), [$new->id]));

        $this->assertTrue($photo->refresh()->trashed());
        $this->assertSame([PhotoState::Live, 0], [$new->refresh()->state, $new->position]);
        $this->assertSame([], $this->publicFilesOf($photo));
        $this->assertCount(3, $this->publicFilesOf($new));
        $this->assertCount(3, $this->publicFiles());
    }

    public function test_discarding_a_staged_replacement_keeps_the_photo_it_would_have_replaced(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);
        $piece->publish();
        $new = $this->upload($this->editor, $piece);

        $owner = $this->owner($piece);
        app(ReplacePhoto::class)($owner, $owner->lock_version, $photo, $new);
        $this->assertSame($new->id, $photo->refresh()->replaced_by_id);

        DB::transaction(function () use ($piece): void {
            app(StagedPhotos::class)->discard($this->owner($piece));
            app(StagedPhotos::class)->adopt($this->owner($piece), []);
        });

        $this->assertFalse($photo->refresh()->trashed());
        $this->assertNull($photo->replaced_by_id);
        $this->assertTrue($new->refresh()->trashed());
        $this->assertCount(3, $this->publicFilesOf($photo));
        $this->assertSame([], $this->publicFilesOf($new));
    }

    public function test_a_photo_action_inside_a_transaction_that_rolls_back_publishes_nothing(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);
        $photo->delete();
        $piece->publish();
        $this->assertSame([], $this->publicFiles());

        try {
            DB::transaction(function () use ($piece, $photo): void {
                $owner = $this->owner($piece);
                app(RestorePhoto::class)($owner, $owner->lock_version, $photo);

                throw new \RuntimeException('Something failed after restoring.');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertTrue($photo->refresh()->trashed());
        $this->assertSame([], $this->publicFiles());
    }

    public function test_a_photograph_whose_first_sizes_failed_is_not_public(): void
    {
        $this->app->bind(PhotoConverter::class, fn () => new class(ConversionOptions::fromConfig()) extends PhotoConverter
        {
            public function convert(string $sourcePath, string $kind, string $directory): ConversionResult
            {
                throw new ConversionFailed('unreadable');
            }
        });
        $page = Page::factory()->create();
        $photo = $this->upload($this->editor, $page);
        $page->publish();

        $photo->refresh();
        $this->assertSame([SizesState::Failed, 'unreadable', null], [$photo->sizes_state, $photo->sizes_error, $photo->sizes]);
        $this->assertFalse(app(PhotoPublisher::class)->shouldBePublic($photo));
        $this->assertNull(app(PhotoPublisher::class)->url($photo, 'full'));

        $this->artisan('photos:reconcile')->run();
        $this->assertSame([], $this->publicFiles());
    }

    /**
     * Regenerating marks the sizes as being made again without touching the
     * public copies; the photograph stays public, at the same address, until
     * the new sizes replace the old ones (independent review of 6a83d6a).
     */
    public function test_regenerating_does_not_take_a_published_photograph_off_the_site(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);
        $piece->publish();
        $token = $photo->refresh()->public_token;
        $this->assertCount(3, $this->publicFilesOf($photo));

        Queue::fake();
        $this->artisan('photos:regenerate', ['--photo' => [$photo->id]])->assertSuccessful();
        Queue::assertPushed(GeneratePhotoSizes::class);

        // The old sizes are still there, still public, at the same address.
        $this->assertSame(SizesState::Regenerating, $photo->refresh()->sizes_state);
        $this->assertCount(3, $this->publicFilesOf($photo));
        $this->assertTrue(app(PhotoPublisher::class)->shouldBePublic($photo));
        $this->assertNotNull(app(PhotoPublisher::class)->url($photo, 'full'));

        $this->artisan('photos:reconcile')->run();
        $this->assertSame($token, $photo->refresh()->public_token, 'Reconcile withdrew a published photograph waiting for new sizes.');
        $this->assertCount(3, $this->publicFilesOf($photo));
    }

    public function test_new_sizes_replace_the_public_copies_in_place_and_no_address_changes(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);
        $piece->publish();
        $token = $photo->refresh()->public_token;
        $before = $this->publicDisk()->get("photos/{$token}/full.webp");

        config(['photos.webp_quality' => 30]);
        $this->artisan('photos:regenerate', ['--all' => true])->assertSuccessful();

        $this->assertSame([$token, SizesState::Ready], [$photo->refresh()->public_token, $photo->sizes_state]);
        $after = $this->publicDisk()->get("photos/{$token}/full.webp");
        $this->assertNotSame($before, $after, 'The public copy is still the old size.');
        $this->assertSame($this->derivativesDisk()->get("{$photo->id}/full.webp"), $after);
        $this->assertCount(3, $this->publicFiles(), 'Nothing is left half-written.');

        // New sizes of exactly the old length replace the old ones too.
        $same = str_repeat('x', strlen((string) $after));
        $this->derivativesDisk()->put("{$photo->id}/full.webp", $same);
        app(PhotoPublisher::class)->refresh($photo);
        $this->assertSame($same, $this->publicDisk()->get("photos/{$token}/full.webp"));
        $this->assertSame($token, $photo->refresh()->public_token);
    }

    public function test_a_failed_regeneration_keeps_the_sizes_it_had_on_the_site_and_says_so(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);
        $piece->publish();
        $token = $photo->refresh()->public_token;
        $sizes = $photo->sizes;

        $this->app->bind(PhotoConverter::class, fn () => new class(ConversionOptions::fromConfig()) extends PhotoConverter
        {
            public function convert(string $sourcePath, string $kind, string $directory): ConversionResult
            {
                throw new ConversionFailed('unreadable');
            }
        });

        // Queued (here run at once) and --now alike.
        $this->artisan('photos:regenerate', ['--photo' => [$photo->id]])->assertSuccessful();
        $photo->refresh();
        $this->assertSame([SizesState::Ready, 'unreadable', $sizes, $token], [$photo->sizes_state, $photo->sizes_error, $photo->sizes, $photo->public_token]);
        $this->assertCount(3, $this->publicFilesOf($photo));

        $this->artisan('photos:regenerate', ['--photo' => [$photo->id], '--now' => true])
            ->expectsOutputToContain('It keeps the sizes it had')
            ->assertFailed();
        $this->assertSame([SizesState::Ready, $token], [$photo->refresh()->sizes_state, $photo->public_token]);
        $this->assertCount(3, $this->publicFilesOf($photo));

        // The studio says so, and offers to try again.
        $this->actingAs($this->editor)->getJson("/studio/artwork/{$piece->id}/photos/{$photo->id}")
            ->assertJsonPath('photo.sizes_state', 'ready')
            ->assertJsonPath('photo.sizes_message', __('photos.kept.unreadable'))
            ->assertJsonPath('photo.sizes.full.width', $sizes['full']['width']);
    }

    public function test_the_studio_marks_a_photograph_whose_sizes_are_being_made_again(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);

        Queue::fake();
        $this->artisan('photos:regenerate', ['--photo' => [$photo->id]])->assertSuccessful();

        $this->actingAs($this->editor)->getJson("/studio/artwork/{$piece->id}/photos/{$photo->id}")
            ->assertJsonPath('photo.sizes_state', 'regenerating')
            ->assertJsonPath('photo.sizes_message', null)
            ->assertJsonPath('photo.sizes.full.width', $photo->sizes['full']['width']);
    }

    /**
     * Withdrawing deletes {public_directory}/{token}. If that folder is a
     * link (planted, or a deploy that links folders), the delete must not
     * follow it into what it points to (independent review of 6a83d6a).
     */
    public function test_withdrawing_never_follows_a_link_into_the_originals(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);
        $piece->publish();
        $token = $photo->refresh()->public_token;

        $folder = $this->publicDisk()->path("photos/{$token}");
        $this->publicDisk()->deleteDirectory("photos/{$token}");
        symlink(dirname($this->originals()->path($photo->source_path)), $folder);

        $piece->refresh()->unpublish();

        $this->assertTrue($this->originals()->exists($photo->source_path), 'Withdrawing deleted a source photograph through a link.');
        $this->assertFalse(is_link($folder), 'The link itself is removed.');
    }

    public function test_a_link_inside_a_public_folder_is_removed_not_followed(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);
        $piece->publish();
        $token = $photo->refresh()->public_token;
        $inside = $this->publicDisk()->path("photos/{$token}/sources");
        symlink(dirname($this->originals()->path($photo->source_path)), $inside);

        $piece->refresh()->unpublish();

        $this->assertTrue($this->originals()->exists($photo->source_path));
        $this->assertFalse(is_link($inside));
        $this->assertSame([], $this->publicFiles());
    }

    public function test_nothing_is_published_through_a_link(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);
        $target = dirname($this->originals()->path($photo->source_path));
        $this->publicDisk()->makeDirectory('photos');
        symlink($target, $this->publicDisk()->path("photos/{$photo->public_token}"));
        $before = scandir($target);

        $piece->publish();

        $this->assertSame($before, scandir($target), 'A size was written into what the link points to.');
        $this->assertTrue($this->originals()->exists($photo->source_path));
        $this->assertFalse(is_link($this->publicDisk()->path('photos/'.$photo->refresh()->public_token)));
        $this->assertCount(3, $this->publicFilesOf($photo));
    }

    public function test_folder_listings_are_off_whatever_modules_the_host_has(): void
    {
        $depth = 0;
        $unconditional = false;

        foreach (file(public_path('.htaccess'), FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            $depth += (int) str_starts_with($line, '<IfModule') - (int) str_starts_with($line, '</IfModule');
            $unconditional = $unconditional || ($depth === 0 && preg_match('/^Options\b.*-Indexes\b/i', $line) === 1);
        }

        $this->assertTrue($unconditional, 'public/.htaccess turns folder listings off only inside an <IfModule> block, or not at all.');
    }

    public function test_staged_photographs_become_public_only_when_adopted_and_discarding_keeps_them_private(): void
    {
        $page = Page::factory()->create();
        $page->publish();
        $kept = $this->upload($this->editor, $page);
        $dropped = $this->upload($this->editor, $page);
        $page->forceFill(['body' => "<figure data-photo=\"{$kept->id}\"></figure><figure data-photo=\"{$dropped->id}\"></figure>"])->save();
        $this->assertSame([], $this->publicFiles());

        DB::transaction(function () use ($page, $kept): void {
            app(StagedPhotos::class)->adopt($page, [$kept->id]);
            app(StagedPhotos::class)->discard($page);
        });

        $this->assertCount(3, $this->publicFilesOf($kept));
        $this->assertSame(PhotoState::Live, $kept->refresh()->state);
        $this->assertTrue($dropped->refresh()->trashed());
        $this->assertSame([], $this->publicFilesOf($dropped));
    }

    public function test_sizes_made_after_publication_are_published_when_ready(): void
    {
        $piece = Artwork::factory()->create();
        $photo = $this->upload($this->editor, $piece);
        $photo->forceFill(['sizes_state' => SizesState::Pending])->save();
        $piece->publish();
        $this->assertSame([], $this->publicFiles());

        $this->artisan('photos:regenerate', ['--photo' => [$photo->id], '--now' => true])->assertSuccessful();

        $this->assertCount(3, $this->publicFilesOf($photo));
    }

    public function test_the_private_disks_are_not_inside_anything_the_web_server_serves(): void
    {
        $served = [realpath(public_path()) ?: public_path(), realpath(storage_path('app/public')) ?: storage_path('app/public')];
        $config = config('filesystems.disks');

        foreach (['originals', 'derivatives', 'photo-temp'] as $disk) {
            $root = (string) $config[$disk]['root'];
            $this->assertArrayNotHasKey('url', $config[$disk], "{$disk} has a public address.");

            foreach ($served as $public) {
                $this->assertFalse(str_starts_with(rtrim($root, '/').'/', rtrim($public, '/').'/'), "{$disk} lies inside {$public}.");
            }
        }
    }

    /**
     * @return Model&HasPhotographs
     */
    private function owner(Model&HasPhotographs $owner): Model
    {
        return $owner->newQuery()->findOrFail($owner->getKey());
    }
}
