<?php

declare(strict_types=1);

namespace Release\Operation;

use JsonException;
use RuntimeException;

/**
 * The operation journal: one JSON record per line, only ever appended,
 * each written and flushed to the disk before the step it describes
 * begins (its "intent") and again when it ends ("done" or "failed").
 *
 * A record cut short by a crash leaves a last line that does not parse.
 * Reading says so (torn), and recovery treats it as not knowing what
 * happened, never as nothing having happened.
 */
final class Journal
{
    public const string INTENT = 'intent';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    public function __construct(private readonly string $path) {}

    /** @param array<string, scalar|null> $data */
    public function record(string $operation, string $step, string $state, array $data = []): void
    {
        if (! in_array($state, [self::INTENT, self::DONE, self::FAILED], true)) {
            throw new RuntimeException('A journal record\'s state is intent, done or failed.');
        }

        $line = json_encode([
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
            'operation' => $operation,
            'step' => $step,
            'state' => $state,
            'data' => $data,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

        $handle = @fopen($this->path, 'ab');

        if ($handle === false) {
            throw new RuntimeException('Cannot open the journal '.$this->path.'.');
        }

        try {
            if (fwrite($handle, $line) !== strlen($line) || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Could not write the journal to the disk: stop, and do not take the step.');
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return array{records: list<array{at: string, operation: string, step: string, state: string, data: array<string, mixed>}>, torn: bool} */
    public function read(): array
    {
        if (! is_file($this->path)) {
            return ['records' => [], 'torn' => false];
        }

        $records = [];
        $lines = explode("\n", (string) file_get_contents($this->path));
        $last = array_pop($lines);
        $torn = $last !== '';

        foreach ($lines as $number => $line) {
            try {
                $record = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $record = null;
            }

            if (! is_array($record) || ! is_string($record['operation'] ?? null) || ! is_string($record['step'] ?? null)
                || ! in_array($record['state'] ?? null, [self::INTENT, self::DONE, self::FAILED], true)) {
                // Only the last line may be cut short; anything else is damage.
                throw new RuntimeException('The journal is damaged at line '.($number + 1).'.');
            }

            $records[] = [
                'at' => is_string($record['at'] ?? null) ? $record['at'] : '',
                'operation' => $record['operation'],
                'step' => $record['step'],
                'state' => $record['state'],
                'data' => is_array($record['data'] ?? null) ? $record['data'] : [],
            ];
        }

        return ['records' => $records, 'torn' => $torn];
    }
}
