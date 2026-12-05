<?php

namespace App\Console\Commands;

use App\Testing\BrowserTestingInstance;
use Database\Seeders\BrowserTestingSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Returns the browser-testing instance to a known state: an empty storage
 * root and a freshly migrated and seeded database. Runs at the start of
 * every browser test run (containers/e2e/entrypoint.sh, and the CI job).
 * Refuses to run anywhere but in that instance.
 */
#[Signature('e2e:reset')]
#[Description('Wipe and reseed the isolated browser-testing instance (APP_ENV=e2e only)')]
class ResetBrowserTestingInstance extends Command
{
    /**
     * Seeders run after the database is rebuilt, in this order. Browser-test
     * fixtures go in BrowserTestingSeeder, which runs only in this instance.
     *
     * @var list<class-string>
     */
    private const SEEDERS = [
        DatabaseSeeder::class,
        BrowserTestingSeeder::class,
    ];

    /** Generated files under storage/framework that a run must not inherit. */
    private const FRAMEWORK_DIRECTORIES = ['cache/data', 'sessions', 'testing', 'views'];

    public function handle(): int
    {
        if (! BrowserTestingInstance::active()) {
            $this->error('e2e:reset only runs in the browser-testing instance (APP_ENV='.BrowserTestingInstance::ENVIRONMENT.').');

            return self::FAILURE;
        }

        // Checked here as well as at boot, so the wipe below can never run
        // on its own against the wrong data.
        BrowserTestingInstance::assertIsolated();

        $this->emptyStorage();

        $this->call('migrate:fresh', ['--force' => true]);

        foreach (self::SEEDERS as $seeder) {
            $this->call('db:seed', ['--class' => $seeder, '--force' => true]);
        }

        $this->info('Browser-testing instance reset.');

        return self::SUCCESS;
    }

    /**
     * Empties every local disk (uploads included), compiled views, file
     * caches and logs. Leaves the storage marker and anything else at the
     * top of the storage root, such as the instance's generated key.
     */
    private function emptyStorage(): void
    {
        $root = rtrim(storage_path(), '/').'/';
        $directories = [storage_path('logs')];

        foreach (self::FRAMEWORK_DIRECTORIES as $directory) {
            $directories[] = storage_path('framework/'.$directory);
        }

        /** @var array<string, array{driver?: string, root?: string}> $disks */
        $disks = config('filesystems.disks', []);

        foreach ($disks as $name => $disk) {
            if (($disk['driver'] ?? null) !== 'local' || ! isset($disk['root'])) {
                continue;
            }

            if (! str_starts_with(rtrim($disk['root'], '/').'/', $root) || rtrim($disk['root'], '/').'/' === $root) {
                throw new RuntimeException("Disk \"{$name}\" lies outside the storage root; refusing to empty {$disk['root']}.");
            }

            $directories[] = $disk['root'];
        }

        foreach ($directories as $directory) {
            File::ensureDirectoryExists($directory);
            File::cleanDirectory($directory);
        }
    }
}
