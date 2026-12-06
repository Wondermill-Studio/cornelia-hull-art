<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * For a list whose rows go into a column with a unique index: a row whose
 * value the DATABASE calls the same as an earlier row's is refused, before
 * anything is written. MariaDB compares with the column's collation, which
 * ignores case and accents ("Petite" and "Petité" are one value there), so
 * PHP's own comparison or Laravel's `distinct:ignore_case` would let such a
 * pair through to a failed insert and a server error (independent review of
 * 7773a05). The values are compared by the database itself, in one query,
 * with that column's collation.
 *
 * Put it on the rows' key, e.g. `prints.*.label` with list `prints` and key
 * `label`. Values are trimmed first, as they are stored.
 */
final class DistinctInColumn implements DataAwareRule, ValidationRule
{
    /** @var array<string, array{0: string, 1: string}> Character set and collation of each table.column, read once. */
    private static array $collations = [];

    /** @var array<string, mixed> */
    private array $data = [];

    /** @var array<int, true>|null Row numbers that repeat an earlier row. */
    private ?array $repeats = null;

    public function __construct(
        private readonly string $list,
        private readonly string $key,
        private readonly string $table,
        private readonly string $column,
        private readonly string $message,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        // Given again before each row: compared once per list, not per row.
        if ($data !== $this->data) {
            $this->data = $data;
            $this->repeats = null;
        }

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $index = (int) explode('.', substr($attribute, strlen($this->list) + 1))[0];

        if (isset(($this->repeats ??= $this->repeats())[$index])) {
            $fail($this->message);
        }
    }

    /**
     * @return array<int, true>
     */
    private function repeats(): array
    {
        $values = [];

        foreach ((array) Arr::get($this->data, $this->list, []) as $index => $row) {
            $value = is_array($row) ? ($row[$this->key] ?? null) : null;

            if (is_string($value) && trim($value) !== '') {
                $values[(int) $index] = trim($value);
            }
        }

        $pairs = [];
        $bindings = [];
        $indexes = array_keys($values);

        foreach ($indexes as $i => $first) {
            foreach (array_slice($indexes, $i + 1) as $second) {
                $pairs[] = [$first, $second];
                $bindings[] = $values[$first];
                $bindings[] = $values[$second];
            }
        }

        if ($pairs === []) {
            return [];
        }

        [$charset, $collation] = $this->collation();
        $compare = "CAST(? AS CHAR CHARACTER SET {$charset}) COLLATE {$collation} = CAST(? AS CHAR CHARACTER SET {$charset}) COLLATE {$collation}";
        $columns = implode(', ', array_map(fn (int $n) => "{$compare} AS p{$n}", array_keys($pairs)));
        $answer = (array) DB::selectOne("SELECT {$columns}", $bindings);

        $repeats = [];

        foreach ($pairs as $n => [, $second]) {
            if ((int) ($answer["p{$n}"] ?? 0) === 1) {
                $repeats[$second] = true;
            }
        }

        return $repeats;
    }

    /**
     * The column's character set and collation, as the database reports them.
     *
     * @return array{0: string, 1: string}
     */
    private function collation(): array
    {
        $key = "{$this->table}.{$this->column}";

        if (! isset(self::$collations[$key])) {
            $row = (array) DB::selectOne(
                'SELECT CHARACTER_SET_NAME AS column_charset, COLLATION_NAME AS column_collation FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [DB::getTablePrefix().$this->table, $this->column],
            );
            $charset = (string) ($row['column_charset'] ?? '');
            $collation = (string) ($row['column_collation'] ?? '');

            // Named in the query itself, so only plain names are accepted.
            if (preg_match('/^[a-z0-9_]+$/', $charset) !== 1 || preg_match('/^[a-z0-9_]+$/', $collation) !== 1) {
                throw new RuntimeException("The collation of {$key} could not be read.");
            }

            self::$collations[$key] = [$charset, $collation];
        }

        return self::$collations[$key];
    }
}
