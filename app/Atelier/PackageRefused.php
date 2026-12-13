<?php

namespace App\Atelier;

use RuntimeException;

/**
 * A package that is not brought in, and every reason found: nothing was
 * written. The reasons name keys, numbers and file names, never a text of
 * the catalog.
 */
final class PackageRefused extends RuntimeException
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct($problems[0] ?? 'The package was refused.');
    }
}
