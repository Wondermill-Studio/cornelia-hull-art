<?php

namespace App\Console\Commands;

use App\Catalog\Archive\ArchiveReader;
use App\Catalog\Archive\ArchiveUnreadable;
use App\Demo\ArchiveDemo;
use App\Demo\ArchiveDemoReport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Real pieces from the owner's artwork archive, for looking at the site on
 * the developer's own machine (D-138; Phase 4 plan, section 11):
 * App\Demo\ArchiveDemo says what is brought, what is inferred and how
 * removal works. Runs only where APP_ENV is local (or testing, for its own
 * tests) and refuses everywhere else. Not part of `db:seed`.
 *
 * The archive is outside the project and is mounted read-only for one run
 * by `make demo-catalog` (docs/development.md):
 *
 *     ARTWORK_ARCHIVE=/path/to/archive make demo-catalog ARGS="--dry-run"
 *     ARTWORK_ARCHIVE=/path/to/archive make demo-catalog
 *     make demo-catalog ARGS="--remove"
 */
#[Signature('demo:catalog
    {--archive=/archive : The archive folder as this process sees it (the one holding Catalog)}
    {--limit=36 : How many pieces: a spread across the collections and shapes}
    {--all : Every piece that has a photograph to show, instead of --limit}
    {--photos=4 : The most photographs taken for one piece}
    {--dry-run : Say what would happen and write nothing}
    {--remove : Move every piece this command made to the trash (nothing is deleted)}
    {--restore : Bring the pieces this command made back from the trash}')]
#[Description('Fill the local site with pieces from the artwork archive (the developer\'s own machine only)')]
class DemoCatalog extends Command
{
    /**
     * Where it may run, written here and not read from configuration:
     * anywhere else (production, staging, a misspelt or unset name) it
     * refuses.
     */
    private const ENVIRONMENTS = ['local', 'testing'];

    public function handle(ArchiveDemo $demo): int
    {
        $environment = $this->laravel->environment();

        if (! in_array($environment, self::ENVIRONMENTS, true)) {
            $this->error("demo:catalog runs only on the developer's own copy of the site (APP_ENV local), never here (APP_ENV {$environment}).");

            return self::FAILURE;
        }

        if ($this->option('remove')) {
            $moved = $demo->remove();
            $this->info("Moved {$moved} archive ".($moved === 1 ? 'piece' : 'pieces').' to the trash. Nothing else was touched.');

            return self::SUCCESS;
        }

        if ($this->option('restore')) {
            $restored = $demo->restore();
            $this->info("Brought {$restored} archive ".($restored === 1 ? 'piece' : 'pieces').' back from the trash.');

            return self::SUCCESS;
        }

        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        $photos = filter_var($this->option('photos'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 60]]);

        if ($limit === false || $photos === false) {
            $this->error('--limit must be a whole number from 1 to 1000, and --photos from 1 to 60.');

            return self::INVALID;
        }

        try {
            $reader = new ArchiveReader((string) $this->option('archive'));
            $report = $demo->run($reader, $this->option('all') ? null : $limit, $photos, (bool) $this->option('dry-run'));
        } catch (ArchiveUnreadable $unreadable) {
            $this->error($unreadable->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('The archive pieces could not be made: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->summarise($report);

        return self::SUCCESS;
    }

    private function summarise(ArchiveDemoReport $report): void
    {
        $this->info($report->dryRun ? 'Dry run: nothing was written.' : 'Done.');

        // Tags and categories are the ledger's own words: counted here, listed only with -v.
        $named = ['chosen', 'pieces', 'photographs', 'photographs skipped', 'pieces left as drafts', 'left out', 'ledger problems'];

        foreach ($named as $group) {
            $counts = $report->group($group);

            if ($counts === []) {
                continue;
            }

            $this->line(ucfirst($group).':');

            foreach ($counts as $key => $count) {
                $this->line("  {$count}  {$key}");
            }
        }

        foreach (['unmapped categories' => 'categories with no collection', 'unmapped tags' => 'tags with no subject'] as $group => $words) {
            $counts = $report->group($group);

            if ($counts === []) {
                continue;
            }

            $this->line(ucfirst($words).': '.count($counts).' (on '.array_sum($counts).' occasions)'.($this->getOutput()->isVerbose() ? '' : '; list them with -v'));

            if ($this->getOutput()->isVerbose()) {
                foreach ($counts as $key => $count) {
                    $this->line("  {$count}  {$key}");
                }
            }
        }

        if ($report->details() !== []) {
            if ($this->getOutput()->isVerbose()) {
                $this->line('To look at:');

                foreach ($report->details() as $line) {
                    $this->line('  '.$line);
                }
            } else {
                $this->line(count($report->details()).' to look at; list them with -v.');
            }
        }

        if (! $report->dryRun) {
            $this->line($report->changedAnything() ? 'Remove them with: php artisan demo:catalog --remove' : 'Nothing new: everything chosen was already there.');
        }
    }
}
