<?php

namespace App\Saving;

/**
 * The two levels of one record's validation (plan section 7, "One set of
 * parts"): a draft is checked only for types and lengths, so anything
 * half-finished can be saved; a record that is, or is about to go, on the
 * site must also be complete.
 */
enum ValidationLevel: string
{
    case Draft = 'draft';
    case Publish = 'publish';
}
