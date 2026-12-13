<?php

namespace App\Shop;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * What the shop must never lose: orders, and the requests and quotes
 * that lead to them.
 *
 * Every shop migration's `down()` asks here first. Taking one back drops
 * tables or columns that hold what was sold, to whom, and what was
 * agreed; on the live site that is refused as soon as there is one such
 * row. Everywhere else (a developer's machine, the tests, staging) the
 * migrations go down as migrations do.
 *
 * To take one back on the live site all the same, the records have to be
 * dealt with first, deliberately and by hand (exported, then removed):
 * there is no switch for it.
 */
final class CommerceRecords
{
    /** The tables whose rows are the records. */
    public const TABLES = ['orders', 'requests', 'quotes'];

    /**
     * @param  string  $migration  What is being taken back, for the message.
     *
     * @throws RuntimeException On the live site, while any of the tables holds a row.
     */
    public static function refuseToLoseThem(string $migration): void
    {
        if (! app()->environment('production')) {
            return;
        }

        $holding = array_values(array_filter(self::TABLES, fn (string $table): bool => Schema::hasTable($table) && DB::table($table)->exists()));

        if ($holding !== []) {
            throw new RuntimeException(sprintf(
                'The migration "%s" is not taken back on the live site: it would lose or damage what was sold or asked for (rows in: %s). '
                .'Nothing was changed. If this really must be undone, export those records and remove them first.',
                $migration,
                implode(', ', $holding),
            ));
        }
    }
}
