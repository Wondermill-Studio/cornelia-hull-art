<?php

namespace App\Catalog\Archive;

/**
 * Reads one CSV ledger of the artwork archive (docs/catalog-assessment.md):
 * UTF-8 with or without a byte-order mark, a header row, quoted fields that
 * may hold commas and line breaks. Only ever opens the file for reading.
 *
 * Each row comes back keyed by column name with every value trimmed. A row
 * shorter than the header is filled with empty values (blank means unknown
 * in these ledgers); a blank line is passed over.
 */
final class LedgerFile
{
    private const BOM = "\xEF\xBB\xBF";

    /**
     * @param  list<string>  $required  Columns the ledger must have.
     * @return list<array<string, string>>
     *
     * @throws ArchiveUnreadable
     */
    public static function rows(string $path, array $required = []): array
    {
        $name = basename($path);

        if (! is_file($path) || ! is_readable($path)) {
            throw new ArchiveUnreadable("The ledger {$name} was not found in the archive's Catalog folder.");
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new ArchiveUnreadable("The ledger {$name} could not be opened.");
        }

        try {
            if (fread($handle, 3) !== self::BOM) {
                rewind($handle);
            }

            $header = fgetcsv($handle, null, ',', '"', '');

            if (! is_array($header) || $header === [null]) {
                throw new ArchiveUnreadable("The ledger {$name} is empty.");
            }

            $header = array_map(fn (?string $column): string => trim((string) $column), $header);
            $missing = array_values(array_diff($required, $header));

            if ($missing !== []) {
                throw new ArchiveUnreadable("The ledger {$name} has no column named ".implode(', ', $missing).'.');
            }

            $rows = [];

            while (($fields = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if ($fields === [null]) {
                    continue;
                }

                $row = [];

                foreach ($header as $index => $column) {
                    $row[$column] = trim((string) ($fields[$index] ?? ''));
                }

                $rows[] = $row;
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /**
     * A semicolon-separated list as the ledgers write tags and identifiers:
     * trimmed, without empty entries, in the order written.
     *
     * @return list<string>
     */
    public static function listOf(string $value): array
    {
        return array_values(array_filter(array_map(trim(...), explode(';', $value)), fn (string $item): bool => $item !== ''));
    }
}
