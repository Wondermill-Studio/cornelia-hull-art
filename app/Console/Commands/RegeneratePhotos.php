<?php

namespace App\Console\Commands;

use App\Jobs\GeneratePhotoSizes;
use App\Jobs\GenerateThumbnail;
use App\Models\ArtworkThumbnail;
use App\Models\Photograph;
use App\Photos\Conversion\ConversionFailed;
use App\Photos\PhotoSizes;
use App\Photos\ThumbnailSizes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Makes the web sizes again (plan section 6) for one photograph, one piece,
 * one page, or everything; after changing the sizes in config/photos.php,
 * for instance. Reads the sources only. Safe to run repeatedly: a size is
 * replaced in one step, and a photograph that is public stays public at
 * the same address throughout, its public copies replaced in place by the
 * new sizes (PhotoPublisher). If new sizes cannot be made, a photograph
 * keeps the ones it had. Removed photographs are included, so one restored
 * later is ready at once.
 *
 * The authored thumbnails cut from those photographs are made again too
 * (of the pieces, with --artwork or --all), each published at a new
 * address when it is ready; until then the earlier one serves.
 *
 * Queued by default; --now makes them here and now, one after another.
 */
#[Signature('photos:regenerate
    {--photo=* : Photograph ids}
    {--artwork= : Every photograph of this piece (id)}
    {--page= : Every picture of this page (id)}
    {--all : Every photograph}
    {--now : Make them now instead of on the queue}')]
#[Description('Make the web sizes of photographs again')]
class RegeneratePhotos extends Command
{
    public function handle(PhotoSizes $sizes, ThumbnailSizes $thumbnailSizes): int
    {
        $query = Photograph::withTrashed()->orderBy('id');
        $photos = array_map(intval(...), (array) $this->option('photo'));

        match (true) {
            $photos !== [] => $query->whereKey($photos),
            $this->option('artwork') !== null => $query->where('artwork_id', (int) $this->option('artwork')),
            $this->option('page') !== null => $query->where('page_id', (int) $this->option('page')),
            (bool) $this->option('all') => $query,
            default => null,
        };

        if ($photos === [] && $this->option('artwork') === null && $this->option('page') === null && ! $this->option('all')) {
            $this->error('Say which photographs: --photo=ID, --artwork=ID, --page=ID or --all.');

            return self::INVALID;
        }

        $count = 0;
        $failed = 0;

        foreach ($query->lazyById(50) as $photo) {
            $count++;

            if (! $this->option('now')) {
                GeneratePhotoSizes::queueFor($photo);

                continue;
            }

            try {
                $sizes->generate($photo);
            } catch (ConversionFailed $exception) {
                $failed++;
                $kept = $sizes->markFailed($photo, $exception->reason);
                $this->error("Photograph {$photo->id}: ".OutputFormatter::escape((string) __('photos.'.($kept ? 'kept' : 'failed').'.'.$photo->sizes_error)));
            }
        }

        $thumbnails = ArtworkThumbnail::query()->orderBy('id');

        match (true) {
            $photos !== [] => $thumbnails->whereIn('photograph_id', $photos),
            $this->option('artwork') !== null => $thumbnails->where('artwork_id', (int) $this->option('artwork')),
            $this->option('page') !== null => $thumbnails->whereRaw('1 = 0'),
            default => null,
        };

        $made = 0;

        foreach ($thumbnails->lazyById(50) as $thumbnail) {
            $made++;

            if (! $this->option('now')) {
                GenerateThumbnail::queueFor($thumbnail);

                continue;
            }

            try {
                $thumbnailSizes->generate($thumbnail);
            } catch (ConversionFailed $exception) {
                $failed++;
                $kept = $thumbnailSizes->markFailed($thumbnail, $exception->reason);
                $this->error("The thumbnail of piece {$thumbnail->artwork_id}: ".OutputFormatter::escape((string) __('photos.thumbnail.'.($kept ? 'kept' : 'failed').'.'.$thumbnail->refresh()->render_error)));
            }
        }

        $this->line($this->option('now')
            ? "Made the sizes of {$count} photographs and {$made} thumbnails".($failed > 0 ? "; {$failed} failed." : '.')
            : "Asked for the sizes of {$count} photographs and {$made} thumbnails on the queue.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
