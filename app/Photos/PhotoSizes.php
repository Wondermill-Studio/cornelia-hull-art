<?php

namespace App\Photos;

use App\Enums\SizesState;
use App\Models\Photograph;
use App\Photos\Conversion\ConversionFailed;
use App\Photos\Conversion\PhotoConverter;
use App\Photos\Upload\FileSniffer;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Makes a photograph's web sizes and records them: reads the source, has
 * PhotoConverter write the sizes into a scratch folder, puts them on the
 * derivatives disk, records their true pixel sizes, and asks PhotoPublisher
 * to bring the public copies into line.
 *
 * Making the sizes of a photograph that already has some (regenerating)
 * never takes it off the site: it keeps its sizes, and its public address,
 * while it waits; the new sizes then replace the old ones in place. If the
 * new ones cannot be made, it keeps the old ones and the studio says so.
 *
 * It does not decide when this runs: the queued job App\Jobs\GeneratePhotoSizes
 * and the photos: commands call it. The source is only ever read.
 */
final class PhotoSizes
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
    public function generate(Photograph $photo): void
    {
        if (! $this->sources->exists($photo)) {
            throw new ConversionFailed('missing');
        }

        $temp = Storage::disk((string) config('photos.disks.temp'));
        $folder = 'conversions/'.$photo->id.'-'.Str::lower(Str::random(10));
        $temp->makeDirectory($folder);

        try {
            $result = $this->converter->convert(
                $this->sources->localPath($photo),
                $this->kindOf($photo),
                $temp->path($folder),
            );

            foreach ($result->sizes as $name => $size) {
                $this->derivatives->put($photo, $name, $size['path']);
            }
        } finally {
            $temp->deleteDirectory($folder);
        }

        $photo->forceFill([
            'width' => $result->width,
            'height' => $result->height,
            'sizes' => array_map(fn (array $size) => [
                'width' => $size['width'],
                'height' => $size['height'],
                'bytes' => $size['bytes'],
            ], $result->sizes),
            'sizes_state' => SizesState::Ready,
            'sizes_error' => null,
            'sizes_generated_at' => now(),
        ])->saveQuietly();

        // The public copies, if it is public, are replaced in place: same address.
        $this->publisher->refresh($photo);
    }

    /**
     * Records that the sizes could not be made, in her words. A photograph
     * that still has its earlier sizes, all of them on the disk, keeps them
     * (ready, with the reason recorded, and public if it was): a failed
     * attempt at new sizes takes nothing away. One with none is marked
     * failed and is not public. Returns whether earlier sizes were kept.
     */
    public function markFailed(Photograph $photo, string $reason): bool
    {
        $reason = in_array($reason, ['unreadable', 'too_big', 'missing', 'other'], true) ? $reason : 'other';
        $keeps = $photo->hasSizes() && $this->derivatives->complete($photo);

        $photo->forceFill([
            'sizes_state' => $keeps ? SizesState::Ready : SizesState::Failed,
            'sizes_error' => $reason,
        ])->saveQuietly();

        $this->publisher->sync($photo);

        return $keeps;
    }

    /**
     * Marks the sizes as waiting for the queue: "Preparing…" for a
     * photograph without sizes; "regenerating" for one that has them,
     * which keeps them meanwhile.
     */
    public function markPending(Photograph $photo): void
    {
        $photo->forceFill([
            'sizes_state' => $photo->hasSizes() ? SizesState::Regenerating : SizesState::Pending,
            'sizes_error' => null,
            'sizes_attempts' => 0,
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
