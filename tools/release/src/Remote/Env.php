<?php

declare(strict_types=1);

namespace Release\Remote;

use RuntimeException;

/**
 * Reads a target's settings file (shared/.env) the way Laravel's dotenv
 * does for the plain lines a target's file holds: KEY=value, optionally
 * quoted, comments and blank lines ignored. Values are only ever used
 * here, never printed: the helper reports which keys it read, not what
 * they hold.
 */
final class Env
{
    /** @return array<string, string> */
    public static function read(string $file): array
    {
        $text = @file_get_contents($file);

        if ($text === false) {
            throw new RuntimeException('Cannot read the target\'s settings ('.basename($file).').');
        }

        return self::parse($text);
    }

    /** @return array<string, string> */
    public static function parse(string $text): array
    {
        $values = [];

        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }

            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $match) !== 1) {
                continue;
            }

            $value = $match[2];

            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                $quote = $value[0];
                $end = strrpos($value, $quote);
                $value = $end !== false && $end > 0 ? substr($value, 1, $end - 1) : substr($value, 1);

                if ($quote === '"') {
                    $value = str_replace(['\\"', '\\n', '\\\\'], ['"', "\n", '\\'], $value);
                }
            } else {
                $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
            }

            $values[$match[1]] = $value;
        }

        return $values;
    }
}
