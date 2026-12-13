<?php

namespace Tests\Support\Photos;

use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\ArtworkThumbnail;
use App\Models\Photograph;
use App\Photos\Thumbnails\ThumbnailCrop;

/**
 * Authored thumbnails for tests: the row as the piece's save would write
 * it, with or without a render recorded (no files: for tests that need
 * the files, App\Photos\ThumbnailSizes makes them from an uploaded
 * synthetic photograph).
 */
trait AuthorsThumbnails
{
    /**
     * @param  array{x: float, y: float, width: float, height: float}|null  $crop
     * @param  array<string, mixed>  $attributes
     */
    protected function thumbnailOf(Artwork $piece, Photograph $source, ?array $crop = null, array $attributes = []): ArtworkThumbnail
    {
        $crop = ThumbnailCrop::fromArray($crop ?? ['x' => 0.25, 'y' => 0.25, 'width' => 0.5, 'height' => 0.5]);
        $thumbnail = ArtworkThumbnail::query()->where('artwork_id', $piece->id)->first() ?? new ArtworkThumbnail;

        $thumbnail->forceFill([
            'artwork_id' => $piece->id,
            'photograph_id' => $source->id,
            'crop_x' => $crop->x,
            'crop_y' => $crop->y,
            'crop_width' => $crop->width,
            'crop_height' => $crop->height,
            ...$attributes,
        ])->save();

        return $thumbnail->refresh();
    }

    /**
     * Records a render of the definition as it stands, 960 by 720 at its
     * largest, without making a file.
     */
    protected function recordRender(ArtworkThumbnail $thumbnail, ?Photograph $of = null): ArtworkThumbnail
    {
        $thumbnail->forceFill([
            'rendered' => [
                'key' => $of === null ? $thumbnail->definitionKey() : 'an-earlier-definition',
                'photograph_id' => ($of ?? $thumbnail->photograph)?->id,
                'crop' => $thumbnail->crop()->toArray(),
                'sizes' => [
                    'small' => ['width' => 320, 'height' => 240, 'bytes' => 1000],
                    'medium' => ['width' => 640, 'height' => 480, 'bytes' => 3000],
                    'large' => ['width' => 960, 'height' => 720, 'bytes' => 6000],
                ],
            ],
            'render_state' => SizesState::Ready,
            'rendered_at' => now(),
        ])->save();

        return $thumbnail->refresh();
    }
}
