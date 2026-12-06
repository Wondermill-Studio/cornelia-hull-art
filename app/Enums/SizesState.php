<?php

namespace App\Enums;

/**
 * Whether a photograph's web sizes exist yet (App\Jobs\GeneratePhotoSizes).
 */
enum SizesState: string
{
    /** Waiting for the queue: the studio shows "Preparing…". */
    case Pending = 'pending';

    case Ready = 'ready';

    /** Tried and given up; the studio shows why and "Try again". */
    case Failed = 'failed';
}
