<?php

namespace App\Photos;

use App\Enums\SizesState;
use App\Jobs\GenerateThumbnail;
use App\Models\ArtworkThumbnail;
use App\Models\Photograph;
use App\Photos\Conversion\ConversionFailed;
use App\Photos\Conversion\PhotoConverter;
use App\Photos\Upload\FileSniffer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Makes a piece's authored thumbnail and records it
 * (docs/plans/thumbnail-authoring.md, section 3): reads the source
 * photograph, has PhotoConverter cut the crop at each width into a scratch
 * folder, puts the files on the derivatives disk, records what they were
 * made from (`rendered`), and asks PhotoPublisher to publish them at a new
 * address.
 *
 * A thumbnail that already has files keeps them, and its public address,
 * while new ones wait: a changed crop shows the earlier crop until the new
 * one is ready. If new ones cannot be made it keeps the earlier ones and
 * the studio says so; with none, lists show the cover.
 *
 * It does not decide when this runs: the queued job
 * App\Jobs\GenerateThumbnail and the photos: commands call it. The source
 * is only ever read.
 */
final class ThumbnailSizes
{
    public function __construct(
        private readonly SourceStore $sources,
        private readonly DerivativeStore $derivatives,
        private readonly PhotoPublisher $publisher,
        private readonly PhotoConverter $converter,
    ) {}

    /**
     * @throws ConversionFailed
     */
    public function generate(ArtworkThumbnail $thumbnail): void
    {
        // The definition as it stands now; it may move on while this runs.
        $definition = ArtworkThumbnail::query()->find($thumbnail->id);

        if ($definition === null) {
            return;
        }

        $source = Photograph::withTrashed()->find($definition->photograph_id);

        if ($source === null || $source->artwork_id !== $definition->artwork_id || ! $this->sources->exists($source)) {
            throw new ConversionFailed('missing');
        }

        $key = $definition->definitionKey();
        $crop = $definition->crop();
        $temp = Storage::disk((string) config('photos.disks.temp'));
        $folder = 'conversions/thumbnail-'.$definition->artwork_id.'-'.Str::lower(Str::random(10));
        $temp->makeDirectory($folder);

        try {
            $result = $this->converter->convertCrop(
                $this->sources->localPath($source),
                $this->kindOf($source),
                $temp->path($folder),
                $crop,
                DerivativeStore::thumbnailWidths(),
            );

            $again = DB::transaction(function () use ($definition, $source, $key, $crop, $result): ?bool {
                $fresh = ArtworkThumbnail::query()->lockForUpdate()->find($definition->id);

                // Removed while it was being made: nothing to keep.
                if ($fresh === null) {
                    return null;
                }

                foreach ($result->sizes as $name => $size) {
                    $this->derivatives->putThumbnail($fresh->artwork_id, $name, $size['path']);
                }

                // The definition changed meanwhile: these files are of the
                // earlier one, and serve until the next render replaces them.
                $current = $fresh->definitionKey() === $key;

                $fresh->forceFill([
                    'rendered' => [
                        'key' => $key,
                        'photograph_id' => $source->id,
                        'crop' => $crop->toArray(),
                        'sizes' => array_map(fn (array $size) => [
                            'width' => $size['width'],
                            'height' => $size['height'],
                            'bytes' => $size['bytes'],
                        ], $result->sizes),
                    ],
                    'render_state' => $current ? SizesState::Ready : SizesState::Regenerating,
                    'render_error' => null,
                    'rendered_at' => now(),
                ])->saveQuietly();

                return ! $current;
            });
        } finally {
            $temp->deleteDirectory($folder);
        }

        if ($again === null) {
            return;
        }

        // New files: a new address, so no cache shows the earlier crop.
        $this->publisher->renewThumbnail($definition->artwork_id);

        if ($again) {
            GenerateThumbnail::dispatch($definition->artwork_id);
        }
    }

    /**
     * Records that the thumbnail could not be made, in her words. One that
     * still has its earlier files keeps them (ready, with the reason
     * recorded); one with none is marked failed, and lists show the cover.
     * Returns whether earlier files were kept.
     */
    public function markFailed(ArtworkThumbnail $thumbnail, string $reason): bool
    {
        $reason = in_array($reason, ['unreadable', 'too_big', 'missing', 'other'], true) ? $reason : 'other';
        $keeps = $thumbnail->hasRender()
            && $this->derivatives->thumbnailComplete($thumbnail->artwork_id, array_keys($thumbnail->renderedSizes()));

        $thumbnail->forceFill([
            'render_state' => $keeps ? SizesState::Ready : SizesState::Failed,
            'render_error' => $reason,
        ])->saveQuietly();

        $this->publisher->syncThumbnail($thumbnail->artwork_id);

        return $keeps;
    }

    /**
     * Marks the thumbnail as waiting for the queue; one that has files
     * keeps them meanwhile.
     */
    public function markPending(ArtworkThumbnail $thumbnail): void
    {
        $thumbnail->forceFill([
            'render_state' => $thumbnail->hasRender() ? SizesState::Regenerating : SizesState::Pending,
            'render_error' => null,
            'render_attempts' => 0,
        ])->saveQuietly();
    }

    private function kindOf(Photograph $photo): string
    {
        return match ($photo->mime_type) {
            'image/jpeg' => FileSniffer::JPEG,
            'image/png' => FileSniffer::PNG,
            'image/webp' => FileSniffer::WEBP,
            default => throw new ConversionFailed('unreadable'),
        };
    }
}
