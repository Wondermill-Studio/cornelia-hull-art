<?php

namespace App\Console\Commands;

use App\Demo\SampleSeries;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Sample made-to-order series to look at and try the shop with (Phase 5,
 * work package 6): App\Demo\SampleSeries says what they are and how
 * removal works. Runs only where APP_ENV is local, testing or e2e, and
 * refuses everywhere else. Not part of `db:seed`, and nothing to do with
 * `demo:catalog`, which reads the real archive.
 *
 *     php artisan demo:series            # the samples, made or restored
 *     php artisan demo:series --remove   # every sample series to the trash
 */
#[Signature('demo:series
    {--remove : Move every sample series to the trash (nothing is deleted)}')]
#[Description('Add sample made-to-order series with generated photographs (development and test copies only)')]
class DemoSeries extends Command
{
    /** Written here and not read from configuration: anywhere else it refuses. */
    private const ENVIRONMENTS = ['local', 'testing', 'e2e'];

    public function handle(SampleSeries $samples): int
    {
        $environment = $this->laravel->environment();

        if (! in_array($environment, self::ENVIRONMENTS, true)) {
            $this->error('demo:series runs only on a development or test copy of the site (APP_ENV '.implode(', ', self::ENVIRONMENTS)."), never here (APP_ENV {$environment}): the site must show only real series.");

            return self::FAILURE;
        }

        if ($this->option('remove')) {
            $moved = $samples->remove();
            $this->info("Moved {$moved} sample series to the trash. Nothing else was touched.");

            return self::SUCCESS;
        }

        try {
            $result = $samples->load();
        } catch (Throwable $exception) {
            $this->error('The sample series could not be made: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Sample series ready: {$result['total']} ({$result['created']} made, {$result['restored']} back from the trash).");
        $this->line('See them at /made-to-order (prices and “Add to cart” show while the shop is on).');
        $this->line('Remove them with: php artisan demo:series --remove');

        return self::SUCCESS;
    }
}
