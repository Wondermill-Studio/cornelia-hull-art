<?php

namespace App\Console\Commands;

use App\Enums\SizesState;
use App\Jobs\GeneratePhotoSizes;
use App\Jobs\GenerateThumbnail;
use App\Models\ArtworkThumbnail;
use App\Models\Photograph;
use App\Photos\DerivativeStore;
use App\Photos\PhotoPublisher;
use App\Photos\SourceStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Checks the photo disks against the photographs (plan section 6). Safe to
 * run any number of times; scheduled hourly and to be run after a deploy.
 *
 * - Public disk: brings every photograph into line (PhotoPublisher): removes
 *   any public file that should not be there, restores any that is missing.
 * - Sizes: asks again for sizes that are recorded but missing, and for
 *   photographs that have waited for theirs for over an hour.
 * - Thumbnails: asks again for an authored thumbnail whose files are
 *   missing, that is out of date with its definition, or that has waited
 *   for over an hour; one whose source photograph was removed waits.
 * - Sources: reports a photograph whose source is missing, and a file on
 *   the originals disk that no photograph names. It never deletes or moves
 *   anything there; a person decides.
 *
 * Fails (exit code 1) when a source is missing or unexplained.
 */
#[Signature('photos:reconcile')]
#[Description('Check the photo files against the photographs: fix the public copies, report problems with the sources')]
class ReconcilePhotos extends Command
{
    public function handle(PhotoPublisher $publisher, SourceStore $sources, DerivativeStore $derivatives): int
    {
        $public = $publisher->reconcile();
        $this->line(sprintf(
            'Public photos: %d in place, %d restored, %d removed that should not have been there.',
            $public['public'],
            count($public['restored']),
            count($public['removed']),
        ));

        foreach ($public['removed'] as $path) {
            $this->line('  removed from the public disk: '.OutputFormatter::escape($path));
        }

        $known = [];
        $missingSources = [];
        $asked = 0;

        foreach (Photograph::withTrashed()->orderBy('id')->lazyById(100) as $photo) {
            $known[$photo->source_path] = true;

            if (! $sources->exists($photo)) {
                $missingSources[] = $photo;

                continue;
            }

            $waiting = in_array($photo->sizes_state, [SizesState::Pending, SizesState::Regenerating], true);
            $stale = $waiting && $photo->updated_at?->lt(now()->subHour());
            $lost = $photo->hasSizes() && ! $derivatives->complete($photo);

            if ($stale || $lost) {
                GeneratePhotoSizes::queueFor($photo);
                $asked++;
            }
        }

        $this->line("Sizes asked for again: {$asked}.");

        $thumbnails = 0;

        foreach (ArtworkThumbnail::query()->with('photograph')->orderBy('id')->lazyById(100) as $thumbnail) {
            $source = $thumbnail->photograph;

            // Nothing to cut it from for now: it waits for the photograph.
            if ($source === null || $source->trashed() || ! $sources->exists($source)) {
                continue;
            }

            $waiting = in_array($thumbnail->render_state, [SizesState::Pending, SizesState::Regenerating], true);
            $stale = $waiting && $thumbnail->updated_at?->lt(now()->subHour());
            $lost = $thumbnail->hasRender() && ! $derivatives->thumbnailComplete($thumbnail->artwork_id, array_keys($thumbnail->renderedSizes()));
            $outdated = $thumbnail->render_state === SizesState::Ready && $thumbnail->render_error === null && ! $thumbnail->isCurrent();

            if ($stale || $lost || $outdated) {
                GenerateThumbnail::queueFor($thumbnail);
                $thumbnails++;
            }
        }

        $this->line("Thumbnails asked for again: {$thumbnails}.");

        foreach ($missingSources as $photo) {
            $this->error('Photograph '.$photo->id.' ('.OutputFormatter::escape($photo->original_name).'): its source file is missing from the originals disk.');
        }

        $unexplained = array_values(array_filter($sources->allPaths(), fn (string $path) => ! isset($known[$path]) && ! str_starts_with(basename($path), '.')));

        foreach ($unexplained as $path) {
            $this->warn('On the originals disk but in no photograph (left alone; for a person to look at): '.OutputFormatter::escape($path));
        }

        return $missingSources === [] && $unexplained === [] ? self::SUCCESS : self::FAILURE;
    }
}
