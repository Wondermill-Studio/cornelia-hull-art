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
 * the staged photographs she kept part of the piece; discard() turns every
 * staged photograph into a removed one, still recoverable ("Discard changes").
 */
final class StagedPhotos
{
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
    }

    public function discard(Model&HasPhotographs $owner): void
    {
        $photos = Photograph::query()->of($owner)->where('state', PhotoState::Staged)->lockForUpdate()->get();

        foreach ($photos as $photo) {
            $photo->delete();
            PhotoPublisher::syncAfterCommit($photo);
        }

        PhotoOwnerChange::renumber($owner);
    }
}
