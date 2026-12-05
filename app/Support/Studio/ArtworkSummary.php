<?php

namespace App\Support\Studio;

use App\Models\Artwork;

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
}
