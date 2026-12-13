<?php

namespace App\Enums;

/**
 * Where a photograph stands within its piece or page. A removed photograph
 * is soft-deleted (Photograph::trashed()); it keeps the state it had.
 */
enum PhotoState: string
{
    /** Part of the piece; public when the piece is (PhotoPublisher). */
    case Live = 'live';

    /**
     * Added while the piece was on the site: private, and not part of the
     * piece until her Save (D-082).
     */
    case Staged = 'staged';
}
