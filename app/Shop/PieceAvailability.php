<?php

namespace App\Shop;

use App\Enums\Availability;
use App\Models\Artwork;

/**
 * Keeps a piece's availability in step with what the shop holds of it.
 *
 * There are two records and each has one job:
 *
 * - The reservation decides whether an original can be bought. It is what
 *   the shop checks under the piece's lock, and the database itself allows
 *   one held or taken reservation per original.
 * - `artworks.availability` is what the studio and the public pages read
 *   and show: Available, On hold, Sold. It stays the one place they look.
 *
 * The shop writes the second whenever it changes the first, in the same
 * transaction and under the piece's row lock, and only here: held puts an
 * available piece On hold; a released hold puts a piece that is On hold
 * back to Available; paid makes it Sold; a sold piece a person gives back
 * (givenBack()) is Available again. Nothing else sets "On hold", and
 * the studio's form refuses to change the availability of a piece while
 * the shop holds it or has sold it (App\Saving\ArtworkForm).
 *
 * Each change is an ordinary save of the piece, so its lock version moves
 * on: an editor that has the piece open is told it changed somewhere else
 * rather than saving its old availability over the shop's.
 */
final class PieceAvailability
{
    /**
     * A hold was written for the piece.
     *
     * @param  Artwork  $locked  The piece, read under its row lock in this transaction.
     */
    public static function held(Artwork $locked): void
    {
        self::set($locked, Availability::OnHold);
    }

    /** The hold was given up: the piece can be bought again, if it was only on hold. */
    public static function released(int $artworkId): void
    {
        $piece = self::lock($artworkId);

        if ($piece !== null && $piece->availability === Availability::OnHold) {
            self::set($piece, Availability::Available);
        }
    }

    /** The piece was paid for. */
    public static function sold(int $artworkId): void
    {
        $piece = self::lock($artworkId);

        if ($piece !== null) {
            self::set($piece, Availability::Sold);
        }
    }

    /**
     * A piece that was paid for is given back, by a person's decision in
     * the studio (App\Shop\Orders\PutBackOnSale): a piece the shop marked
     * Sold can be bought again. Anything else it says is left alone.
     *
     * @return bool Whether the piece is Available now.
     */
    public static function givenBack(int $artworkId): bool
    {
        $piece = self::lock($artworkId);

        if ($piece !== null && $piece->availability === Availability::Sold) {
            self::set($piece, Availability::Available);
        }

        return $piece !== null && $piece->availability === Availability::Available;
    }

    private static function lock(int $artworkId): ?Artwork
    {
        return Artwork::withTrashed()->whereKey($artworkId)->lockForUpdate()->first();
    }

    private static function set(Artwork $piece, Availability $availability): void
    {
        if ($piece->availability !== $availability) {
            $piece->availability = $availability;
            $piece->save();
        }
    }
}
