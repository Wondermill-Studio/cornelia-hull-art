<?php

namespace App\Support\Studio;

use App\Enums\Availability;
use App\Enums\PhotoState;
use App\Models\Artwork;
use App\Models\Photograph;
use App\Saving\ArtworkForm;

/**
 * One piece as the studio's lists show it (Home's drafts, the Artwork list).
 * A piece saved before it has a title is shown as "Untitled piece".
 */
final class ArtworkSummary
{
    public const UNTITLED = 'Untitled piece';

    /**
     * @return array{id: int, title: string, hasTitle: bool, status: string, statusLabel: string, changedAgo: string|null, changedAt: string|null}
     */
    public static function from(Artwork $artwork): array
    {
        return [
            'id' => $artwork->id,
            'title' => $artwork->title !== '' ? $artwork->title : self::UNTITLED,
            'hasTitle' => $artwork->title !== '',
            'status' => $artwork->status->value,
            'statusLabel' => $artwork->status->label(),
            'changedAgo' => $artwork->updated_at?->diffForHumans(),
            'changedAt' => $artwork->updated_at?->toIso8601String(),
        ];
    }

    /**
     * A row of the Artwork list: the summary, with its cover's small size
     * (the studio's private address), its collection and whether it is for
     * sale. Details are given only when known. Expects `category` and
     * `photographs` loaded.
     *
     * @return array<string, mixed>
     */
    public static function forList(Artwork $artwork): array
    {
        return [
            ...self::from($artwork),
            'collection' => $artwork->category?->singular,
            'availability' => $artwork->availability === Availability::NotForSale ? null : $artwork->availability->label(),
            'price' => $artwork->price_cents !== null ? '$'.ArtworkForm::dollars($artwork->price_cents) : null,
            'cover' => $artwork->trashed() ? null : self::cover($artwork),
            'trashed' => $artwork->trashed(),
            'trashedAgo' => $artwork->deleted_at?->diffForHumans(),
            'trashedAt' => $artwork->deleted_at?->toIso8601String(),
        ];
    }

    /**
     * The first photograph of the piece that is part of it and has sizes.
     *
     * @return array{url: string, width: int, height: int}|null
     */
    private static function cover(Artwork $artwork): ?array
    {
        $photo = $artwork->photographs->first(fn (Photograph $photo) => $photo->state === PhotoState::Live && $photo->hasSizes());
        $size = $photo !== null ? ($photo->sizes['thumbnail'] ?? null) : null;

        if ($photo === null || $size === null) {
            return null;
        }

        return [
            'url' => route('studio.artwork.photos.size', ['artwork' => $artwork->id, 'photo' => $photo->id, 'size' => 'thumbnail']),
            'width' => $size['width'],
            'height' => $size['height'],
        ];
    }
}
