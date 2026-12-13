<?php

namespace App\Support\Studio;

use App\Enums\Availability;
use App\Enums\PhotoState;
use App\Enums\SalesMethod;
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
     * (the studio's private address), its collection, whether it is for
     * sale, whether she marked it as featured, and whether she chose its
     * front and reverse for "Turn it over" (D-297). Details are given only
     * when known: a piece that is shown only
     * says nothing of selling, and a price she keeps on record for it is not
     * listed as if it were asked. Expects `category` and `photographs`
     * loaded.
     *
     * @return array<string, mixed>
     */
    public static function forList(Artwork $artwork): array
    {
        $forSale = self::isForSale($artwork);

        return [
            ...self::from($artwork),
            'collection' => $artwork->category?->singular,
            'availability' => $forSale ? $artwork->availability->label() : null,
            'price' => $forSale && $artwork->price_cents !== null ? '$'.ArtworkForm::dollars($artwork->price_cents) : null,
            // She marked it "Featured on homepage". It is shown there only
            // while it is on the site (PublicCatalog::featured()).
            'featured' => (bool) $artwork->is_featured,
            // It has a front and a reverse for the home page's "Turn it
            // over", which likewise shows it only while it is on the site.
            'turnItOver' => ArtworkForm::hasBothFaces($artwork->photographs),
            'cover' => $artwork->trashed() ? null : self::cover($artwork),
            'trashed' => $artwork->trashed(),
            'trashedAgo' => $artwork->deleted_at?->diffForHumans(),
            'trashedAt' => $artwork->deleted_at?->toIso8601String(),
        ];
    }

    /**
     * The editor's one question, answered from the two stored facts: a piece
     * is "For sale" when it is offered at a set price and is not marked not
     * for sale (so Available, On hold or Sold); anything else is "Shown only
     * / Not for sale". resources/js/components/studio/artwork/offering.ts
     * holds the same rule for the form.
     */
    public static function isForSale(Artwork $artwork): bool
    {
        return $artwork->sales_method === SalesMethod::FixedPrice && $artwork->availability !== Availability::NotForSale;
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
            'url' => route('studio.artwork.photos.size', ['artwork' => $artwork->id, ...$photo->sizeRouteParameters('thumbnail')]),
            'width' => $size['width'],
            'height' => $size['height'],
        ];
    }
}
