<?php

namespace App\Console\Commands;

use App\Demo\SampleArtwork;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Sample pieces to look at and test the public site with (Phase 4 plan,
 * section 5): App\Demo\SampleArtwork says what they are and how removal
 * works. Runs only where APP_ENV is local, testing or e2e, and refuses
 * everywhere else. Not part of `db:seed`.
 *
 *     php artisan demo:artwork              # the 24 samples, made or restored
 *     php artisan demo:artwork --count=150  # and simple ones up to 150
 *     php artisan demo:artwork --remove     # every sample to the trash
 */
#[Signature('demo:artwork
    {--remove : Move every sample piece to the trash (nothing is deleted)}
    {--count=24 : How many samples; beyond 24 they are simple ones}')]
#[Description('Add sample pieces with generated photographs (development and test copies only)')]
class DemoArtwork extends Command
{
    /**
     * Where samples may be made, written here and not read from
     * configuration: anywhere else (production, staging, a misspelt or
     * unset name) it refuses.
     */
    private const ENVIRONMENTS = ['local', 'testing', 'e2e'];

    public function handle(SampleArtwork $samples): int
    {
        $environment = $this->laravel->environment();

        if (! in_array($environment, self::ENVIRONMENTS, true)) {
            $this->error('demo:artwork runs only on a development or test copy of the site (APP_ENV '.implode(', ', self::ENVIRONMENTS)."), never here (APP_ENV {$environment}): the site must show only real pieces.");

            return self::FAILURE;
        }

        if ($this->option('remove')) {
            $moved = $samples->remove();
            $this->info("Moved {$moved} sample ".($moved === 1 ? 'piece' : 'pieces').' to the trash. Nothing else was touched.');

            return self::SUCCESS;
        }

        $count = filter_var($this->option('count'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);

        if ($count === false) {
            $this->error('--count must be a whole number from 1 to 500.');

            return self::INVALID;
        }

        try {
            $result = $samples->load($count);
        } catch (Throwable $exception) {
            $this->error('The samples could not be made: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Samples ready: {$result['total']} ({$result['created']} made, {$result['restored']} back from the trash).");
        $this->line('Remove them with: php artisan demo:artwork --remove');

        return self::SUCCESS;
    }
}
