<?php

namespace App\Models\Contracts;

use App\Enums\StudioPermission;
use App\Models\Photograph;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A record that has photographs: a piece (Artwork), a page (Page) or a
 * made-to-order series (Series). Which column of `photographs` names it is
 * Photograph::ownerColumn()'s to say.
 * Implemented with the HasPhotographs trait plus the methods below.
 *
 * @property int $id
 * @property int $lock_version
 */
interface HasPhotographs extends LockVersioned
{
    /**
     * Its photographs that are not removed.
     *
     * @return HasMany<Photograph, covariant \Illuminate\Database\Eloquent\Model>
     */
    public function photographs(): HasMany;

    /** The permission needed to change it, and so its photographs. */
    public function photoPermission(): StudioPermission;

    /** On the site and not in the trash: its live photographs may be public. */
    public function isOnSite(): bool;

    /** "artwork", "page" or "series": its kind in studio addresses and answers. */
    public function photoOwnerKind(): string;

    /** A name for the activity log. */
    public function photoOwnerLabel(): string;
}
