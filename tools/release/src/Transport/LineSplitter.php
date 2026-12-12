<?php

declare(strict_types=1);

namespace Release\Transport;

use Closure;

/** Hands a command's standard error to the operator line by line, as it arrives. */
final class LineSplitter
{
    private string $pending = '';

    /** @param Closure(string): void|null $line */
    public function __construct(private readonly ?Closure $line) {}

    public function add(string $data): void
    {
        $this->pending .= $data;

        while (($at = strpos($this->pending, "\n")) !== false) {
            $this->emit(substr($this->pending, 0, $at));
            $this->pending = substr($this->pending, $at + 1);
        }
    }

    public function flush(): void
    {
        if ($this->pending !== '') {
            $this->emit($this->pending);
            $this->pending = '';
        }
    }

    private function emit(string $text): void
    {
        if ($this->line !== null) {
            ($this->line)($text);
        }
    }
}
