<?php

namespace App\Console\Commands;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Deletes rows of the database cache whose time is up. The database store
 * removes an expired row only when that very key is read again, and most of
 * the sign-in and email counts (per address, per network address, per
 * device) are never read again once their window is over, so without this
 * the table only grows. Laravel 13 has no command for it
 * (cache:prune-stale-tags is for Redis). Scheduled daily (routes/console.php).
 *
 * The stores pruned are the default and, when it is set to another, the
 * one config cache.limiter names, each in its own table and only under its
 * own prefix.
 */
#[Signature('studio:prune-cache')]
#[Description('Delete expired rows from the database cache')]
class PruneExpiredCache extends Command
{
    public function handle(): int
    {
        $pruned = [];

        foreach ($this->storeNames() as $name) {
            $store = Cache::store($name)->getStore();

            if (! $store instanceof DatabaseStore) {
                continue;
            }

            /** @var string|null $table */
            $table = config("cache.stores.{$name}.table");
            $table ??= 'cache';
            $connection = $store->getConnection();
            $prefix = $store->getPrefix();

            // Two names for one table and prefix: pruned once.
            $place = spl_object_id($connection).'|'.$table.'|'.$prefix;

            if (isset($pruned[$place])) {
                continue;
            }

            $pruned[$place] = true;

            $deleted = $connection->table($table)
                ->where('key', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix).'%')
                ->where('expiration', '<=', now()->getTimestamp())
                ->delete();

            $this->line("Deleted {$deleted} expired rows from the cache store \"{$name}\" (table {$table}).");
        }

        if ($pruned === []) {
            $this->line('The cache is not stored in the database; nothing to do.');
        }

        return self::SUCCESS;
    }

    /**
     * The default store and the one the sign-in and email counts use
     * (cache.limiter, App\Security\Allowance), if it is another.
     *
     * @return list<string>
     */
    private function storeNames(): array
    {
        return array_values(array_unique(array_filter(
            [config('cache.default'), config('cache.limiter')],
            fn (mixed $name): bool => is_string($name) && $name !== '',
        )));
    }
}
