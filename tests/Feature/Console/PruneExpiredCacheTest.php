<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * studio:prune-cache deletes the database cache's expired rows (counts per
 * address, network address and device that are never read again), and
 * nothing else. Scheduled daily.
 */
class PruneExpiredCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_rows_go_and_live_ones_stay(): void
    {
        config(['cache.default' => 'database']);
        $prefix = Cache::store('database')->getPrefix();

        Cache::store('database')->put('still-counting', 3, 3600);
        Cache::store('database')->put('long-over', 7, 60);
        DB::table('cache')->insert(['key' => 'another-app:long-over', 'value' => 'x', 'expiration' => 1]);
        $this->travel(2)->minutes();

        $this->artisan('studio:prune-cache')->assertSuccessful();

        $keys = DB::table('cache')->pluck('key')->all();
        $this->assertContains($prefix.'still-counting', $keys);
        $this->assertNotContains($prefix.'long-over', $keys);
        $this->assertContains('another-app:long-over', $keys, 'A row outside this store\'s prefix was deleted.');
        $this->assertSame(3, Cache::store('database')->get('still-counting'));
    }

    /**
     * The sign-in and email counts are kept in the store cache.limiter names
     * (App\Security\Allowance), which need not be the default nor be called
     * "database": its own table and prefix are the ones pruned.
     */
    public function test_the_limiters_store_is_pruned_in_its_own_table(): void
    {
        config([
            'cache.default' => 'array',
            'cache.limiter' => 'counts',
            'cache.stores.counts' => ['driver' => 'database', 'table' => 'cache', 'connection' => null, 'lock_connection' => null, 'lock_table' => null, 'prefix' => 'counts-'],
            // A table that does not exist: nothing may read the name from here.
            'cache.stores.database.table' => 'no_such_table',
        ]);

        Cache::store('counts')->put('still-counting', 3, 3600);
        Cache::store('counts')->put('long-over', 7, 60);
        DB::table('cache')->insert(['key' => 'other-prefix-long-over', 'value' => 'x', 'expiration' => 1]);
        $this->travel(2)->minutes();

        $this->artisan('studio:prune-cache')->assertSuccessful();

        $keys = DB::table('cache')->pluck('key')->all();
        $this->assertContains('counts-still-counting', $keys);
        $this->assertNotContains('counts-long-over', $keys);
        $this->assertContains('other-prefix-long-over', $keys);
    }

    public function test_it_does_nothing_for_other_stores_and_runs_daily(): void
    {
        config(['cache.default' => 'array']);
        $this->artisan('studio:prune-cache')->assertSuccessful();

        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains((string) $event->command, 'studio:prune-cache'));
        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->first()?->expression);
    }
}
