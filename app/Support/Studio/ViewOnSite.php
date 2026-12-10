<?php

namespace App\Support\Studio;

use App\Enums\ListingStatus;
use App\Models\Artwork;
use App\Site\PublicCatalog;

/**
 * "View on site" for a piece in the studio: its public address when visitors
 * can see it, and otherwise why there is nothing to open.
 *
 * Whether a piece is public is PublicCatalog's rule (on the site, not in the
 * trash, with a photograph that can be shown); it is asked, not repeated
 * here. There is no preview of a piece that is not public: its address is
 * never given out, so nothing unpublished can be reached through this.
 */
final class ViewOnSite
{
    /**
     * @return array{url: string|null, reason: string|null}
     */
    public static function of(Artwork $artwork): array
    {
        if ($artwork->trashed()) {
            return self::unavailable('In the trash, so not on your site.');
        }

        if ($artwork->status === ListingStatus::Archived) {
            return self::unavailable('Hidden from your site.');
        }

        if ($artwork->status !== ListingStatus::Published || $artwork->slug === null) {
            return self::unavailable('Not on your site yet.');
        }

        if (! app(PublicCatalog::class)->pieces()->whereKey($artwork->id)->exists()) {
            return self::unavailable('Visitors cannot see it yet: it needs a photo that is ready.');
        }

        return ['url' => route('artwork.show', ['slug' => $artwork->slug]), 'reason' => null];
    }

    /**
     * @return array{url: null, reason: string}
     */
    private static function unavailable(string $reason): array
    {
        return ['url' => null, 'reason' => $reason];
    }
}
