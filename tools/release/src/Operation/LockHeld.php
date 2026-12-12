<?php

declare(strict_types=1);

namespace Release\Operation;

use RuntimeException;

final class LockHeld extends RuntimeException
{
    public function __construct(public readonly string $holder)
    {
        parent::__construct('Another operation holds the deployment lock'.($holder === '' ? '.' : ': '.$holder));
    }
}
