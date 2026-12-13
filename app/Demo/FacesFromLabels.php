<?php

namespace App\Demo;

use App\Enums\PhotoFace;
use App\Enums\PhotoState;
use App\Models\Artwork;
use App\Models\Photograph;

/**
 * Gives a demonstration piece its front and reverse for the home page's
 * "Turn it over" (D-297), as she would choose them in the studio: the
 * photograph labelled "Reverse", and the one labelled "Front" or else the
 * first of the others. Only for pieces the demonstration commands make;
 * on the site itself a label does nothing.
 */
final class FacesFromLabels
{
    /** Whether the piece has both sides afterwards. A piece that has any is left alone. */
    public static function apply(Artwork $piece): bool
    {
        $photos = Photograph::query()->where('artwork_id', $piece->id)->where('state', PhotoState::Live)->inOrder()->get();

        if ($photos->contains(fn (Photograph $photo) => $photo->face !== null)) {
            return $photos->contains('face', PhotoFace::Front) && $photos->contains('face', PhotoFace::Reverse);
        }

        $labelled = fn (Photograph $photo, string $word): bool => mb_strtolower(trim((string) $photo->label)) === $word;
        $reverse = $photos->first(fn (Photograph $photo) => $labelled($photo, 'reverse'));
        $others = $photos->reject(fn (Photograph $photo) => $labelled($photo, 'reverse'));
        $front = $others->first(fn (Photograph $photo) => $labelled($photo, 'front')) ?? $others->first();

        if ($reverse === null || $front === null) {
            return false;
        }

        $front->forceFill(['face' => PhotoFace::Front])->save();
        $reverse->forceFill(['face' => PhotoFace::Reverse])->save();

        return true;
    }
}
