<?php

namespace App\Demo;

/**
 * What one run of `demo:catalog` did, or in a dry run would do: counts by
 * group and reason, and a line for each thing worth looking at, which names
 * identifiers only and is shown with -v.
 */
final class ArchiveDemoReport
{
    /** @var array<string, array<string, int>> */
    private array $counts = [];

    /** @var list<string> */
    private array $details = [];

    public function __construct(public readonly bool $dryRun) {}

    public function count(string $group, string $key, int $by = 1): void
    {
        if ($by !== 0) {
            $this->counts[$group][$key] = ($this->counts[$group][$key] ?? 0) + $by;
        }
    }

    public function get(string $group, string $key): int
    {
        return $this->counts[$group][$key] ?? 0;
    }

    /**
     * @return array<string, int>
     */
    public function group(string $group): array
    {
        $counts = $this->counts[$group] ?? [];
        ksort($counts);

        return $counts;
    }

    public function detail(string $line): void
    {
        $this->details[] = $line;
    }

    /**
     * @return list<string>
     */
    public function details(): array
    {
        return $this->details;
    }

    /** Whether the run made or changed anything (always false in a dry run). */
    public function changedAnything(): bool
    {
        return ! $this->dryRun
            && ($this->get('pieces', 'created') + $this->get('pieces', 'completed') + $this->get('photographs', 'imported')) > 0;
    }
}
