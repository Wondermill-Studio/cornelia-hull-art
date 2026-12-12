<?php

declare(strict_types=1);

namespace Release\Transport;

final readonly class Result
{
    public function __construct(public int $exit, public string $output, public string $errors) {}

    public function succeeded(): bool
    {
        return $this->exit === 0;
    }
}
