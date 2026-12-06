<?php

namespace App\Actions\Photos;

use App\Enums\PhotoState;
use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use Illuminate\Database\Eloquent\Model;

/**
 * For the artwork editor's save of a piece on the site (work package 7,
 * D-082), inside the save's transaction and under its lock: adopt() makes
 * the staged photographs she kept part of the piece, and makes the
 * replacements she asked for (ReplacePhoto) with them; discard() turns every
 * staged photograph into a removed one, still recoverable ("Discard
 * changes"), and forgets the replacements waiting for them.
 */
final class StagedPhotos
{
    public function __construct(private readonly ReplacePhoto $replace) {}

    /**
     * @param  list<int>  $ids
     */
    public function adopt(Model&HasPhotographs $owner, array $ids): void
    {
        $photos = Photograph::query()->of($owner)->whereKey($ids)->where('state', PhotoState::Staged)->lockForUpdate()->get();

        foreach ($photos as $photo) {
            $photo->forceFill(['state' => PhotoState::Live])->save();
            PhotoPublisher::syncAfterCommit($photo);
        }

        // Replacements waiting for this Save: a live photo that names one
        // she kept as its replacement gives it its place and is removed.
        $waiting = Photograph::query()->of($owner)->whereIn('replaced_by_id', $ids)->lockForUpdate()->get();

        foreach ($waiting as $old) {
            $new = Photograph::query()->of($owner)->whereKey((int) $old->replaced_by_id)->first();

            if ($new !== null) {
                $this->replace->apply($owner, $old, $new);
            }
        }
    }

    public function discard(Model&HasPhotographs $owner): void
    {
        $photos = Photograph::query()->of($owner)->where('state', PhotoState::Staged)->lockForUpdate()->get();

        foreach ($photos as $photo) {
            $photo->delete();
            PhotoPublisher::syncAfterCommit($photo);
        }

        // A replacement by a photo she discarded is not made.
        if ($photos->isNotEmpty()) {
            Photograph::query()->of($owner)->whereIn('replaced_by_id', $photos->modelKeys())->update(['replaced_by_id' => null]);
        }

        PhotoOwnerChange::renumber($owner);
    }
}
