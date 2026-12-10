<?php

namespace App\Console\Commands;

use App\Models\ArtworkThumbnail;
use App\Models\Photograph;
use App\Photos\DerivativeStore;
use App\Photos\PhotoDisks;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Removes what the photo pipeline leaves behind (plan section 6,
 * "Interrupted uploads and orphans"): files on the temp disk older than
 * photos.temp_lifetime_hours, and sizes on the derivatives disk that no
 * photograph owns, or that are no longer in configuration, or that were
 * left half-written. Authored thumbnails are kept by the same rule: the
 * folder of a piece that has a thumbnail, and in it the sizes in
 * configuration.
 *
 * It NEVER deletes anything on the originals disk: it only ever opens the
 * temp and derivatives disks, and refuses to run at all unless the photo
 * disks are kept apart (PhotoDisks: none is, contains, or lies inside
 * another). Scheduled daily.
 */
#[Signature('photos:clean-temp')]
#[Description('Remove old temporary photo files and stray generated sizes (never a source)')]
class CleanPhotoTemp extends Command
{
    public function handle(DerivativeStore $derivatives): int
    {
        PhotoDisks::assertSeparate();

        $temp = Storage::disk((string) config('photos.disks.temp'));
        $cutoff = now()->subHours(max(1, (int) config('photos.temp_lifetime_hours', 24)))->getTimestamp();
        $removed = 0;

        foreach ($temp->allFiles() as $file) {
            if ($temp->lastModified($file) < $cutoff) {
                $temp->delete($file);
                $removed++;
            }
        }

        foreach (array_reverse($temp->allDirectories()) as $directory) {
            if ($temp->files($directory) === [] && $temp->directories($directory) === []) {
                $temp->deleteDirectory($directory);
            }
        }

        $ids = array_flip(array_map(strval(...), Photograph::withTrashed()->pluck('id')->all()));
        $names = DerivativeStore::names();
        $strays = 0;

        foreach ($derivatives->folders() as $folder) {
            if (! isset($ids[$folder])) {
                $derivatives->deleteFolder($folder);
                $strays++;

                continue;
            }

            foreach ($derivatives->filesIn($folder) as $file) {
                $base = basename($file);
                $partial = str_contains($base, '.partial-');

                if (($partial && $derivatives->disk()->lastModified($file) < $cutoff)
                    || (! $partial && ! in_array(basename($base, '.webp'), $names, true))) {
                    $derivatives->deleteFile($file);
                    $strays++;
                }
            }
        }

        // Authored thumbnails: `thumbnails/{artwork id}/{size}.webp`.
        $pieces = array_flip(array_map(strval(...), ArtworkThumbnail::query()->pluck('artwork_id')->all()));
        $thumbnailNames = DerivativeStore::thumbnailNames();

        foreach ($derivatives->looseThumbnailFiles() as $file) {
            $derivatives->deleteFile($file);
            $strays++;
        }

        foreach ($derivatives->thumbnailFolders() as $folder) {
            if (! isset($pieces[basename($folder)])) {
                $derivatives->deleteFolder($folder);
                $strays++;

                continue;
            }

            foreach ($derivatives->filesIn($folder) as $file) {
                $base = basename($file);
                $partial = str_contains($base, '.partial-');

                if (($partial && $derivatives->disk()->lastModified($file) < $cutoff)
                    || (! $partial && ! in_array(basename($base, '.webp'), $thumbnailNames, true))) {
                    $derivatives->deleteFile($file);
                    $strays++;
                }
            }
        }

        $this->line("Removed {$removed} temporary files and {$strays} stray sizes. The originals disk was not touched.");

        return self::SUCCESS;
    }
}
