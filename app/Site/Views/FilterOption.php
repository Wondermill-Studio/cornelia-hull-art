<?php

namespace App\Site\Views;

/**
 * One gallery filter pill: a real address, so it works as a plain link.
 */
final class FilterOption extends View
{
    public function __construct(
        public readonly string $value,
        public readonly string $label,
        public readonly int $count,
        public readonly string $href,
    ) {}
}
