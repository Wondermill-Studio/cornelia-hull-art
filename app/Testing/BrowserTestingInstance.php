<?php

namespace App\Testing;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The isolated browser-testing instance (APP_ENV=e2e, configured by the
 * committed .env.e2e; see docs/browser-testing.md).
 *
 * Browser tests change its data and its reset wipes it, so the instance
 * refuses to run unless every database it uses is a throw-away one (name
 * ending in "_test", as for the PHP tests) and its storage root is the one
 * made for it, never the development storage/.
 */
final class BrowserTestingInstance
{
    public const ENVIRONMENT = 'e2e';

    /**
     * Marks a storage root as the instance's own. Written only by
     * containers/e2e/entrypoint.sh after it has checked that storage/ is the
     * instance's volume, and by the CI job for its throw-away checkout.
     */
    public const STORAGE_MARKER = '.e2e-storage';

    /** The throw-away application key, generated at every start. */
    public const KEY_FILE = 'e2e-app.key';

    public static function active(): bool
    {
        return app()->environment(self::ENVIRONMENT);
    }

    /**
     * Uses the key generated into the storage root at start, unless a key
     * was given explicitly. .env.e2e leaves APP_KEY empty on purpose.
     */
    public static function loadGeneratedKey(): void
    {
        $file = storage_path(self::KEY_FILE);

        if (config('app.key') || ! is_file($file)) {
            return;
        }

        $key = trim((string) file_get_contents($file));

        config(['app.key' => $key]);

        // config/fortify.php falls back to the app key when it is loaded,
        // which is before this runs; apply the same fallback.
        if (! config('fortify.passkeys.user_handle_secret')) {
            config(['fortify.passkeys.user_handle_secret' => $key]);
        }
    }

    /**
     * @throws RuntimeException when a database or the storage root is not the instance's own
     */
    public static function assertIsolated(): void
    {
        foreach (self::connectionNames() as $name) {
            $database = DB::connection($name)->getDatabaseName();

            if (! str_ends_with($database, '_test')) {
                throw new RuntimeException(
                    "The browser-testing instance only runs against databases ending in \"_test\"; connection \"{$name}\" uses \"{$database}\".",
                );
            }
        }

        if (! is_file(storage_path(self::STORAGE_MARKER))) {
            throw new RuntimeException(
                'The browser-testing instance only runs with its own storage root, marked by storage/'.self::STORAGE_MARKER.'; '.storage_path().' is not marked.',
            );
        }
    }

    /**
     * Every connection that sessions, cache, queue or failed jobs could use.
     *
     * @return list<string>
     */
    private static function connectionNames(): array
    {
        $candidates = [
            config('database.default'),
            config('session.connection'),
            config('cache.stores.database.connection'),
            config('cache.stores.database.lock_connection'),
            config('queue.connections.database.connection'),
            config('queue.batching.database'),
            config('queue.failed.database'),
        ];

        $names = [];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '' && ! in_array($candidate, $names, true)) {
                $names[] = $candidate;
            }
        }

        return $names;
    }
}
