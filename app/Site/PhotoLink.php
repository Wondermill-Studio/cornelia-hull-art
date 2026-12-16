<?php

namespace App\Site;

use App\Models\Artwork;
use App\Models\Photograph;

/**
 * A link to one photograph on its piece's page: the piece's own address
 * with `?photo=` and the photograph's key. The page then opens with that
 * view on show. Any other link to the piece is as it always was.
 *
 * The key names the photograph itself, not its place in her order, and
 * stays the same when photographs are moved, when its sizes are made again
 * and when the piece leaves the site and comes back (its files' folder
 * does not: PhotoPublisher draws a new one). It is made from the row's
 * number, which is never sent to a public page itself. One that names no
 * view of the piece (removed, replaced, left out, mistyped) is ignored.
 */
final class PhotoLink
{
    public const PARAMETER = 'photo';

    public static function key(Photograph $photo): string
    {
        return substr(hash_hmac('sha256', 'photo-link:'.$photo->id, (string) config('app.key')), 0, 12);
    }

    public static function href(Artwork $piece, Photograph $photo): string
    {
        return route('artwork.show', ['slug' => $piece->slug, self::PARAMETER => self::key($photo)], absolute: false);
    }

    /**
     * Which of these photographs the key names, by its place among them;
     * null for none.
     *
     * @param  list<Photograph>  $photos
     */
    public static function find(mixed $key, array $photos): ?int
    {
        if (! is_string($key) || $key === '') {
            return null;
        }

        foreach ($photos as $at => $photo) {
            if (hash_equals(self::key($photo), $key)) {
                return $at;
            }
        }

        return null;
    }
}
