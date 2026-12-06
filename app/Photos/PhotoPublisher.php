<?php

namespace App\Photos;

use App\Models\Artwork;
use App\Models\Contracts\HasPhotographs;
use App\Models\Page;
use App\Models\Photograph;
use App\Support\PictureNodes;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The publication boundary of D-076 and D-081: the one place that decides
 * whether a photograph is public, and the only code that writes to the
 * public disk's photo folder.
 *
 * A photograph is public exactly when all of these hold: its piece (or page)
 * is on the site and not in the trash; the photograph is live, neither
 * staged nor removed; its sizes exist (plan section 6); and, for a page's
 * picture, the page's saved main text places it (App\Support\PictureNodes).
 * Then copies of its sizes sit on the public disk at
 * `{public_directory}/{token}/{size}.webp`, where `token` is a random
 * 128-bit name stored on the photograph. Otherwise no file of it is there.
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
 *
 * New sizes of a photograph that is public (photos:regenerate) replace its
 * public copies in place, each in one step, at the same address: an address
 * changes only when the photograph leaves the site. A browser that cached
 * an old copy may show it until its cache lifetime ends.
 *
 * Nothing here deletes before PhotoDisks has checked that the disks are
 * kept apart, and nothing follows a link: a link where a photograph's
 * folder should be is removed itself, never what it points to, and nothing
 * is written through it.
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

        DB::afterCommit(fn () => self::safely(function () use ($isArtwork, $id): void {
            $fresh = $isArtwork
                ? Artwork::withTrashed()->whereKey($id)->first()
                : Page::withTrashed()->whereKey($id)->first();

            if ($fresh !== null) {
                app(self::class)->syncOwner($fresh);
            }
        }));
    }

    /**
     * Brings one photograph into line after the current transaction commits.
     */
    public static function syncAfterCommit(Photograph $photo): void
    {
        $id = $photo->id;

        DB::afterCommit(fn () => self::safely(fn () => app(self::class)->syncId($id)));
    }

    /**
     * Runs a sync after the change that asked for it was committed. That
     * change is stored whatever happens here, so a failure (a disk that
     * cannot be written) is reported rather than turning the answer into an
     * error; photos:reconcile, every hour, brings the copies into line.
     */
    private static function safely(Closure $sync): void
    {
        try {
            $sync();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function shouldBePublic(Photograph $photo): bool
    {
        if ($photo->trashed() || ! $photo->isLive() || ! $photo->hasSizes()) {
            return false;
        }

        $owner = $photo->owner();

        if ($owner === null || ! $owner->isOnSite()) {
            return false;
        }

        // A page shows only the pictures its saved text places: one added
        // and never placed, or taken out, is never public.
        return ! $owner instanceof Page || in_array($photo->id, PictureNodes::ids($owner->body), true);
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
     * After new sizes were made: if the photograph should be public, every
     * public copy is replaced by the new size, in place and at the same
     * address; otherwise it is withdrawn.
     */
    public function refresh(Photograph $photo): void
    {
        $this->syncId($photo->id, refresh: true);
    }

    /**
     * @return array{published: bool, restored: bool, withdrawn: bool}
     */
    public function syncId(int $id, bool $refresh = false): array
    {
        return DB::transaction(function () use ($id, $refresh): array {
            $photo = Photograph::withTrashed()->with(['artwork', 'page'])->lockForUpdate()->find($id);
            $outcome = ['published' => false, 'restored' => false, 'withdrawn' => false];

            if ($photo === null) {
                return $outcome;
            }

            $should = $this->shouldBePublic($photo);

            if ($should) {
                $outcome['restored'] = $this->publish($photo, $refresh);
                $outcome['published'] = true;
            } else {
                $outcome['withdrawn'] = $this->withdraw($photo);
            }

            return $outcome;
        });
    }

    /**
     * Every folder that should be there and nothing else: removes what
     * should not be public, restores what is missing. For photos:reconcile.
     *
     * Refuses to start unless the disks are kept apart (PhotoDisks). A
     * folder that looks unexpected is checked again against its photograph,
     * under the lock on its row, just before it is deleted: it may have
     * been published since the pass over the photographs.
     *
     * @return array{removed: list<string>, restored: list<int>, public: int}
     *
     * @throws RuntimeException if the disks are not kept apart
     */
    public function reconcile(): array
    {
        PhotoDisks::assertSeparate();

        $expected = [];
        $restored = [];

        foreach (Photograph::withTrashed()->orderBy('id')->pluck('id') as $id) {
            $outcome = $this->syncId((int) $id);

            if ($outcome['restored']) {
                $restored[] = (int) $id;
            }

            if ($outcome['published']) {
                $expected[(string) Photograph::withTrashed()->whereKey($id)->value('public_token')] = true;
            }
        }

        $removed = [];
        $root = $this->disk()->path(self::directory());
        $entries = is_dir($root) ? (scandir($root) ?: []) : [];

        foreach ($entries as $name) {
            if ($name === '.' || $name === '..' || isset($expected[$name])) {
                continue;
            }

            $path = self::directory().'/'.$name;

            if (is_dir($root.'/'.$name) && ! is_link($root.'/'.$name)) {
                if ($this->removeUnexpectedFolder($name)) {
                    $removed[] = $path;
                }

                continue;
            }

            // A loose file, or a link: removed itself, never what it points to.
            if (@unlink($root.'/'.$name)) {
                $removed[] = $path;
            }
        }

        return ['removed' => $removed, 'restored' => $restored, 'public' => count($expected)];
    }

    public function publicPath(string $token, string $size): string
    {
        return self::directory().'/'.$token.'/'.$size.'.webp';
    }

    /**
     * Copies each size that is missing or different, or every size when
     * $refresh (new sizes were made). Each copy is written beside the old
     * one and renamed over it, so a visitor gets the old file or the new
     * one, never half of one. Returns whether anything had to be copied.
     */
    private function publish(Photograph $photo, bool $refresh = false): bool
    {
        $disk = $this->disk();
        $names = DerivativeStore::names();
        $folder = self::directory().'/'.$photo->public_token;
        $copied = false;

        if (! $this->plainFolder($folder)) {
            return false;
        }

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

            if (! $refresh && $disk->exists($target) && $disk->size($target) === $this->derivatives->disk()->size($source)) {
                continue;
            }

            $partial = $target.'.partial-'.Str::lower(Str::random(8));
            $stream = $this->derivatives->disk()->readStream($source);

            try {
                $written = $disk->writeStream($partial, $stream) && $disk->move($partial, $target);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if (! $written) {
                Log::warning('A public copy of a photograph could not be written.', ['photograph' => $photo->id, 'size' => $name]);
                $disk->delete($partial);
            }

            $copied = true;
        }

        // Sizes no longer in configuration, and anything else.
        $strays = array_filter(
            $disk->files($folder),
            fn (string $file): bool => ! str_ends_with($file, '.webp') || ! in_array(basename($file, '.webp'), $names, true),
        );

        if ($strays !== []) {
            PhotoDisks::assertSeparate();
            $disk->delete(array_values($strays));
        }

        return $copied;
    }

    /**
     * Deletes the public copies, if there are any, and draws a new token.
     * Returns whether there was anything to delete.
     */
    private function withdraw(Photograph $photo): bool
    {
        $folder = self::directory().'/'.$photo->public_token;
        $path = $this->disk()->path($folder);

        if (! is_link($path) && ! is_dir($path)) {
            return false;
        }

        if (! $this->deleteFolder($folder)) {
            Log::error('The public copies of a photograph could not be withdrawn.', ['photograph' => $photo->id]);

            return false;
        }

        $photo->public_token = Photograph::newToken();
        $photo->saveQuietly();

        return true;
    }

    /**
     * For reconcile: deletes a folder no photograph should have, unless,
     * checked again under the lock on its photograph's row, it now should.
     */
    private function removeUnexpectedFolder(string $token): bool
    {
        return DB::transaction(function () use ($token): bool {
            $photo = Photograph::withTrashed()->with(['artwork', 'page'])->where('public_token', $token)->lockForUpdate()->first();

            if ($photo !== null && $this->shouldBePublic($photo)) {
                return false;
            }

            return $this->deleteFolder(self::directory().'/'.$token);
        });
    }

    /**
     * Deletes one photograph's folder on the public disk, after PhotoDisks
     * has checked the disks. A link there is removed itself, never followed;
     * a folder whose real path is not inside the public photo folder is left
     * alone. Inside the folder, a link is removed, not followed (Flysystem's
     * local adapter does not descend into links).
     */
    private function deleteFolder(string $folder): bool
    {
        PhotoDisks::assertSeparate();

        $disk = $this->disk();
        $path = $disk->path($folder);

        if (is_link($path)) {
            Log::error('A link was found where a photograph\'s public folder should be. The link was removed; what it points to was not touched.', ['folder' => $folder]);

            return @unlink($path);
        }

        $root = PhotoDisks::real($disk->path(self::directory()));
        $real = PhotoDisks::real($path);

        if ($real === $root || ! PhotoDisks::within($real, $root)) {
            Log::error('A public photo folder lies outside the public photo folder; it was left alone.', ['folder' => $folder]);

            return false;
        }

        return $disk->deleteDirectory($folder);
    }

    /**
     * Makes sure a photograph's folder is a plain folder inside the public
     * photo folder before anything is written into it: a link there is
     * removed (never followed).
     */
    private function plainFolder(string $folder): bool
    {
        $path = $this->disk()->path($folder);

        if (is_link($path) && ! $this->deleteFolder($folder)) {
            return false;
        }

        $root = PhotoDisks::real($this->disk()->path(self::directory()));

        if (! PhotoDisks::within(PhotoDisks::real($path), $root)) {
            Log::error('A public photo folder lies outside the public photo folder; nothing was written.', ['folder' => $folder]);

            return false;
        }

        return true;
    }
}
