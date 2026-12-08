<?php

namespace App\Models\Concerns;

use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The photographs of a piece, page or series, and the hook that keeps their public
 * copies in step with it (D-081): whenever the record is put on or taken off
 * the site, trashed or restored, PhotoPublisher brings every one of its
 * photographs into line, after the transaction commits. Model events, so no
 * controller, command or factory can change a record's standing without it.
 *
 * @mixin Model
 */
trait HasPhotographs
{
    public static function bootHasPhotographs(): void
    {
        static::updated(function (Model $model): void {
            if ($model->wasChanged('status')) {
                PhotoPublisher::syncOwnerAfterCommit($model);
            }
        });

        static::softDeleted(function (Model $model): void {
            PhotoPublisher::syncOwnerAfterCommit($model);
        });

        static::restored(function (Model $model): void {
            PhotoPublisher::syncOwnerAfterCommit($model);
        });
    }

    /**
     * @return HasMany<Photograph, $this>
     */
    public function photographs(): HasMany
    {
        return $this->hasMany(Photograph::class)->orderBy('position')->orderBy('id');
    }

    public function photoOwnerLabel(): string
    {
        $title = (string) $this->getAttribute('title');

        return $title !== '' ? $title : 'Untitled';
    }
}
