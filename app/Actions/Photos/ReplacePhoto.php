<?php

namespace App\Actions\Photos;

use App\Enums\ActivityAction;
use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use App\Support\ActivityRecorder;
use Illuminate\Database\Eloquent\Model;

/**
 * "Replace a photo" (plan section 6): the new photograph, already uploaded
 * to the same piece, takes the old one's place, label and alt text (where
 * the old one had them) and its state; the old one becomes a removed photo
 * linked to its replacement. No file is overwritten or deleted; the old
 * one's public copies are withdrawn and the new one's published when its
 * sizes are ready and the piece is on the site.
 *
 * On its own this takes effect at once. For a piece on the site, the
 * artwork editor (work package 7) calls apply() inside her Save instead,
 * so that the public piece changes only then (D-067).
 */
final class ReplacePhoto
{
    /**
     * @return Model&HasPhotographs
     */
    public function __invoke(Model&HasPhotographs $owner, int $lockVersion, Photograph $old, Photograph $new): Model
    {
        return PhotoOwnerChange::run($owner, $lockVersion, fn (Model&HasPhotographs $locked) => $this->apply($locked, $old, $new))[1];
    }

    public function apply(Model&HasPhotographs $owner, Photograph $old, Photograph $new): void
    {
        $photos = Photograph::withTrashed()->of($owner)->whereKey([$old->id, $new->id])->lockForUpdate()->get()->keyBy('id');
        $freshOld = $photos->get($old->id);
        $freshNew = $photos->get($new->id);

        if ($freshOld === null || $freshNew === null || $freshOld->id === $freshNew->id || $freshNew->trashed()) {
            throw new PhotoActionRefused('replacement');
        }

        if ($freshOld->trashed()) {
            throw new PhotoActionRefused('replaced_removed');
        }

        $freshNew->forceFill([
            'position' => $freshOld->position,
            'label' => filled($freshOld->label) ? $freshOld->label : $freshNew->label,
            'alt_text' => filled($freshOld->alt_text) ? $freshOld->alt_text : $freshNew->alt_text,
            'state' => $freshOld->state,
        ])->save();

        $freshOld->forceFill(['replaced_by_id' => $freshNew->id])->save();
        $freshOld->delete();
        PhotoOwnerChange::renumber($owner);

        ActivityRecorder::record(ActivityAction::PhotoReplaced, $owner, $owner->photoOwnerLabel().($freshOld->label ? " ({$freshOld->label})" : ''));
        PhotoPublisher::syncAfterCommit($freshOld);
        PhotoPublisher::syncAfterCommit($freshNew);
    }
}
