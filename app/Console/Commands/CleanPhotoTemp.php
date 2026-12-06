<?php

namespace App\Console\Commands;

use App\Models\Photograph;
use App\Photos\DerivativeStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Removes what the photo pipeline leaves behind (plan section 6,
 * "Interrupted uploads and orphans"): files on the temp disk older than
 * photos.temp_lifetime_hours, and sizes on the derivatives disk that no
 * photograph owns, or that are no longer in configuration, or that were
 * left half-written.
 *
 * It NEVER deletes anything on the originals disk: it only ever opens the
 * temp and derivatives disks, and refuses to run at all if either of them
 * is, contains, or lies inside the originals disk. Scheduled daily.
 */
#[Signature('photos:clean-temp')]
#[Description('Remove old temporary photo files and stray generated sizes (never a source)')]
class CleanPhotoTemp extends Command
{
    public function handle(DerivativeStore $derivatives): int
    {
        $this->refuseIfOriginalsCouldBeTouched();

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

        $this->line("Removed {$removed} temporary files and {$strays} stray sizes. The originals disk was not touched.");

        return self::SUCCESS;
    }

    private function refuseIfOriginalsCouldBeTouched(): void
    {
        $root = fn (string $disk): string => rtrim((string) (realpath(Storage::disk($disk)->path('')) ?: Storage::disk($disk)->path('')), '/').'/';
        $originals = $root((string) config('photos.disks.originals'));

        foreach (['temp', 'derivatives'] as $kind) {
            $other = $root((string) config("photos.disks.{$kind}"));

            if (str_starts_with($other, $originals) || str_starts_with($originals, $other)) {
                throw new RuntimeException("The {$kind} disk overlaps the originals disk; nothing was cleaned.");
            }
        }
    }
}
