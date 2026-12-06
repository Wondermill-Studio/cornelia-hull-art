<?php

namespace Tests\Feature\Photos;

use App\Actions\Photos\RemovePhoto;
use App\Actions\Photos\ReplacePhoto;
use App\Actions\Photos\RestorePhoto;
use App\Actions\Photos\StagedPhotos;
use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\Contracts\HasPhotographs;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\PhotoPublisher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

        match ($photoState) {
            'staged, ready' => $photo->forceFill(['state' => PhotoState::Staged])->save(),
            'removed, ready' => $photo->delete(),
            'removed staged, ready' => $photo->forceFill(['state' => PhotoState::Staged])->save() && $photo->delete(),
            'live, preparing' => $photo->forceFill(['sizes_state' => SizesState::Pending])->save(),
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

        $owner = $this->owner($piece);
        app(ReplacePhoto::class)($owner, $owner->lock_version, $photo, $new);

        $this->assertSame([], $this->publicFilesOf($photo));
        $this->assertCount(3, $this->publicFilesOf($new));
        $this->assertCount(3, $this->publicFiles());
    }

    public function test_staged_photographs_become_public_only_when_adopted_and_discarding_keeps_them_private(): void
    {
        $page = Page::factory()->create();
        $page->publish();
        $kept = $this->upload($this->editor, $page);
        $dropped = $this->upload($this->editor, $page);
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
