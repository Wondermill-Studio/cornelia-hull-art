<?php

namespace Tests\Support\Shop;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * For tests that need a second database connection to see what the first
 * wrote, as tests/Feature/Saving/SaveWhilePhotoSizesAreMadeTest.php does:
 * they do not run inside the usual test transaction, commit their data,
 * and afterwards empty every table that was empty before.
 *
 * The test class uses RefreshDatabase and this trait, answers an empty
 * list from connectionsToTransact() (so that no test transaction is
 * opened), and calls setUpCommittedData() in setUp() and
 * tearDownCommittedData() in tearDown() before the parent's.
 */
trait CommitsItsData
{
    /** The second connection: another buyer, or another process. */
    protected const SOMEONE_ELSE = 'someone_else';

    /** @var list<string> */
    private array $emptyBefore = [];

    /**
     * @param  list<string>  $mustBeEmpty  Tables the test writes and expects to find empty.
     */
    protected function setUpCommittedData(array $mustBeEmpty): void
    {
        // Only this database's tables: the listing otherwise names those
        // of every database the account can see.
        foreach (Schema::getTableListing(DB::connection()->getDatabaseName(), schemaQualified: false) as $table) {
            if ($table !== 'migrations' && ! DB::table($table)->exists()) {
                $this->emptyBefore[] = $table;
            }
        }

        foreach ($mustBeEmpty as $table) {
            $this->assertContains($table, $this->emptyBefore, "These tests commit their data and expect to start with no {$table}.");
        }

        config(['database.connections.'.self::SOMEONE_ELSE => config('database.connections.'.config('database.default'))]);
    }

    protected function tearDownCommittedData(): void
    {
        // Whatever a failed test left open on either connection.
        while (DB::connection(self::SOMEONE_ELSE)->transactionLevel() > 0) {
            DB::connection(self::SOMEONE_ELSE)->rollBack();
        }

        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        DB::purge(self::SOMEONE_ELSE);

        Schema::withoutForeignKeyConstraints(function (): void {
            foreach ($this->emptyBefore as $table) {
                DB::table($table)->delete();
            }
        });
    }
}
