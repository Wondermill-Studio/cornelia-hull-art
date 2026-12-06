<?php

namespace App\Photos;

use App\Models\Artwork;
use App\Models\Contracts\HasPhotographs;
use App\Models\Page;
use App\Models\Photograph;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The publication boundary of D-076 and D-081: the one place that decides
 * whether a photograph is public, and the only code that writes to the
 * public disk's photo folder.
 *
 * A photograph is public exactly when all of these hold: its piece (or page)
 * is on the site and not in the trash; the photograph is live, neither
 * staged nor removed; and its sizes exist (plan section 6). Then copies of
 * its sizes sit on the public disk at `{public_directory}/{token}/{size}.webp`,
 * where `token` is a random 128-bit name stored on the photograph. Otherwise
 * no file of it is there.
 *
 * sync() brings one photograph into line with that rule, under a lock on
 * its row and from a fresh read, so two changes landing at once (the sizes
 * becoming ready while the piece is taken off the site) end in the right
 * state whatever their order. Every change that can affect the rule calls it
 * after its transaction commits: the piece's or page's own model events
 * (HasPhotographs), the photo actions, and the size generation.
 *
 * Withdrawing deletes only the public copies, which are regenerable, and
 * then draws a new token, so an address that was once public never serves
 * that photograph again, even if it comes back (a removed photo restored, a
 * piece put back on the site). The public copies are plain files, served
 * by the web server with long cache lifetimes (its configuration, not
 * ours); copies already downloaded or cached cannot be recalled.
 */
final class PhotoPublisher
{
    public function __construct(private readonly DerivativeStore $derivatives) {}

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('photos.disks.public'));
    }

    public static function directory(): string
    {
        return trim((string) config('photos.public_directory', 'photos'), '/');
    }

    /**
     * After the current transaction commits (at once if there is none), brings
     * every photograph of the piece or page into line. Called by the
     * HasPhotographs model events.
     */
    public static function syncOwnerAfterCommit(Model $owner): void
    {
        if (! $owner instanceof HasPhotographs) {
            return;
        }

        $isArtwork = $owner instanceof Artwork;
        $id = (int) $owner->getKey();

        DB::afterCommit(function () use ($isArtwork, $id): void {
            $fresh = $isArtwork
                ? Artwork::withTrashed()->whereKey($id)->first()
                : Page::withTrashed()->whereKey($id)->first();

            if ($fresh !== null) {
                app(self::class)->syncOwner($fresh);
            }
        });
    }

    /**
     * Brings one photograph into line after the current transaction commits.
     */
    public static function syncAfterCommit(Photograph $photo): void
    {
        $id = $photo->id;

        DB::afterCommit(fn () => app(self::class)->syncId($id));
    }

    public function shouldBePublic(Photograph $photo): bool
    {
        if ($photo->trashed() || ! $photo->isLive() || ! $photo->hasSizes()) {
            return false;
        }

        $owner = $photo->owner();

        return $owner !== null && $owner->isOnSite();
    }

    /**
     * The public address of one size, or null when the photograph is not
     * public. For Phase 4's pages.
     */
    public function url(Photograph $photo, string $size): ?string
    {
        if (! $this->shouldBePublic($photo) || ! in_array($size, DerivativeStore::names(), true)) {
            return null;
        }

        return $this->disk()->url($this->publicPath($photo->public_token, $size));
    }

    public function syncOwner(Model&HasPhotographs $owner): void
    {
        $column = $owner instanceof Artwork ? 'artwork_id' : 'page_id';

        foreach (Photograph::withTrashed()->where($column, $owner->getKey())->pluck('id') as $id) {
            $this->syncId((int) $id);
        }
    }

    public function sync(Photograph $photo): void
    {
        $this->syncId($photo->id);
    }

    /**
     * Withdraws the photograph's public copies (drawing a new token) and then
     * publishes it again if it should be public: for new sizes, so that
     * browsers holding the old files in their cache fetch the new ones.
     */
    public function republish(Photograph $photo): void
    {
        $this->syncId($photo->id, renew: true);
    }

    /**
     * @return array{published: bool, restored: bool, withdrawn: bool}
     */
    public function syncId(int $id, bool $renew = false): array
    {
        return DB::transaction(function () use ($id, $renew): array {
            $photo = Photograph::withTrashed()->with(['artwork', 'page'])->lockForUpdate()->find($id);
            $outcome = ['published' => false, 'restored' => false, 'withdrawn' => false];

            if ($photo === null) {
                return $outcome;
            }

            $should = $this->shouldBePublic($photo);

            if ($renew || ! $should) {
                $outcome['withdrawn'] = $this->withdraw($photo);
            }

            if ($should) {
                $outcome['restored'] = $this->publish($photo);
                $outcome['published'] = true;
            }

            return $outcome;
        });
    }

    /**
     * Every folder that should be there and nothing else: removes what
     * should not be public, restores what is missing. For photos:reconcile.
     *
     * @return array{removed: list<string>, restored: list<int>, public: int}
     */
    public function reconcile(): array
    {
        $disk = $this->disk();
        $expected = [];
        $restored = [];

        foreach (Photograph::withTrashed()->pluck('id') as $id) {
            $outcome = $this->syncId((int) $id);

            if ($outcome['restored']) {
                $restored[] = (int) $id;
            }

            if ($outcome['published']) {
                $expected[(string) Photograph::withTrashed()->whereKey($id)->value('public_token')] = true;
            }
        }

        $removed = [];

        foreach ($disk->directories(self::directory()) as $folder) {
            if (! isset($expected[basename($folder)])) {
                $disk->deleteDirectory($folder);
                $removed[] = $folder;
            }
        }

        foreach ($disk->files(self::directory()) as $file) {
            $disk->delete($file);
            $removed[] = $file;
        }

        return ['removed' => $removed, 'restored' => $restored, 'public' => count($expected)];
    }

    public function publicPath(string $token, string $size): string
    {
        return self::directory().'/'.$token.'/'.$size.'.webp';
    }

    /**
     * Copies each size that is missing or different. Returns whether
     * anything had to be copied.
     */
    private function publish(Photograph $photo): bool
    {
        $disk = $this->disk();
        $names = DerivativeStore::names();
        $copied = false;

        foreach ($names as $name) {
            $target = $this->publicPath($photo->public_token, $name);
            $source = $this->derivatives->path($photo, $name);

            if (! $this->derivatives->disk()->exists($source)) {
                Log::warning('A photograph that should be public is missing one of its sizes; photos:reconcile will ask for it again.', [
                    'photograph' => $photo->id,
                    'size' => $name,
                ]);

                continue;
            }

            if ($disk->exists($target) && $disk->size($target) === $this->derivatives->disk()->size($source)) {
                continue;
            }

            $stream = $this->derivatives->disk()->readStream($source);

            try {
                if (! $disk->writeStream($target, $stream)) {
                    Log::warning('A public copy of a photograph could not be written.', ['photograph' => $photo->id, 'size' => $name]);
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $copied = true;
        }

        // Sizes no longer in configuration.
        $folder = self::directory().'/'.$photo->public_token;

        foreach ($disk->files($folder) as $file) {
            if (! in_array(basename($file, '.webp'), $names, true) || ! str_ends_with($file, '.webp')) {
                $disk->delete($file);
            }
        }

        return $copied;
    }

    /**
     * Deletes the public copies, if there are any, and draws a new token.
     * Returns whether there was anything to delete.
     */
    private function withdraw(Photograph $photo): bool
    {
        $disk = $this->disk();
        $folder = self::directory().'/'.$photo->public_token;

        if (! $disk->directoryExists($folder)) {
            return false;
        }

        if (! $disk->deleteDirectory($folder)) {
            Log::error('The public copies of a photograph could not be withdrawn.', ['photograph' => $photo->id]);

            return false;
        }

        $photo->public_token = Photograph::newToken();
        $photo->saveQuietly();

        return true;
    }
}
