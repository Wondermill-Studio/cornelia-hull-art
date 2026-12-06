<?php

namespace App\Enums;

/**
 * Whether a photograph's web sizes exist yet (App\Jobs\GeneratePhotoSizes).
 */
enum SizesState: string
{
    /** Waiting for the queue: the studio shows "Preparing…". */
    case Pending = 'pending';

    /**
     * Waiting for the queue to make new sizes of a photograph that already
     * has some, marked so for the studio (sizes_state "regenerating"); it keeps
     * its sizes, and if public stays public at its address, until the new
     * ones replace them.
     */
    case Regenerating = 'regenerating';

    /**
     * The sizes exist. With `sizes_error` set, an attempt to make new ones
     * failed and these are the earlier ones, kept.
     */
    case Ready = 'ready';

    /** Tried and given up; the studio shows why and "Try again". */
    case Failed = 'failed';
}
