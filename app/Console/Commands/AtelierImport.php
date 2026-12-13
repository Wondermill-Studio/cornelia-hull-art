<?php

namespace App\Console\Commands;

use App\Atelier\CatalogImport;
use App\Atelier\ImportRecords;
use App\Atelier\PackagePiece;
use App\Atelier\PackageReader;
use App\Atelier\PackageRefused;
use App\Atelier\SiteIdentity;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Brings an Atelier Catalog package onto this site as drafts (D-294;
 * docs/plans/atelier-catalog-sync.md). App\Atelier\CatalogImport says what
 * happens to each piece. Nothing it brings is public: that is
 * atelier:publish, afterwards.
 *
 *     php artisan atelier:import /path/to/package --dry-run
 *     php artisan atelier:import /path/to/package
 *
 * The package holds unpublished work: keep it outside the web root, the
 * releases and the repository.
 */
#[Signature('atelier:import
    {folder : The package folder, holding catalog.json and photos}
    {--dry-run : Check the package and say what would happen; write nothing}
    {--older : Bring in a package made before one already brought in}
    {--site= : The site\'s name, in place of typing it when asked (staging and production)}')]
#[Description('Bring the pieces and photos of an Atelier Catalog package onto the site as drafts')]
class AtelierImport extends Command
{
    public function handle(SiteIdentity $identity, PackageReader $reader, CatalogImport $import, ImportRecords $records): int
    {
        try {
            $site = $identity->name();
            $records->lock();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        try {
            return $this->bring($site, $identity, $reader, $import, $records);
        } finally {
            $records->unlock();
        }
    }

    private function bring(string $site, SiteIdentity $identity, PackageReader $reader, CatalogImport $import, ImportRecords $records): int
    {
        $this->line("This site is: <info>{$site}</info>");
        $dry = (bool) $this->option('dry-run');

        try {
            $this->line('Checking the package…');
            $package = $reader->read((string) $this->argument('folder'));
            $plan = $import->plan($package, $site, (bool) $this->option('older'));
        } catch (PackageRefused $refused) {
            $this->error('The package is refused. Nothing was written.');

            foreach ($refused->problems as $problem) {
                $this->line('  - '.OutputFormatter::escape($problem));
            }

            return self::FAILURE;
        }

        $this->line(sprintf(
            'Package %s, made %s%s: %d pieces, %d photos, %d files. Every file has its size and fingerprint and can be read.',
            $package->id,
            $package->madeAt,
            $package->practice ? ' (practice)' : '',
            count($package->pieces),
            $package->photoCount(),
            count($package->files),
        ));

        foreach ($plan['notices'] as $notice) {
            $this->warn($notice);
        }

        $would = ['make' => [], 'match' => [], 'leave' => []];

        foreach ($plan['pieces'] as $row) {
            $would[$row['would']][] = $row['piece']->number.($row['why'] !== null ? " ({$row['why']})" : '');
        }

        $this->line(($dry ? 'Would be made' : 'To be made').' as drafts: '.count($would['make']));
        $this->line(($dry ? 'Would be made' : 'To be made').' to match the package (untouched drafts): '.count($would['match']));
        $this->listed(($dry ? 'Would be left' : 'Left').' alone', $would['leave']);
        $this->listed('On the site from an earlier package, not in this one (left alone)', array_map(
            fn (array $absent): string => $absent['number'] ?? 'no number on record',
            $plan['not_in_package'],
        ));

        if ($dry) {
            $this->info('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        if ($identity->isHosted($site) && ! $this->confirmedSite($site)) {
            $this->error('The site\'s name was not given. Nothing was written.');

            return self::FAILURE;
        }

        $counts = ['made' => 0, 'matched' => 0, 'incomplete' => 0, 'left_alone' => 0];
        $bar = $this->output->createProgressBar(count($package->pieces));

        try {
            $import->run($package, $site, $plan['not_in_package'], function (PackagePiece $piece, string $outcome, ?string $why, array $photos) use (&$counts, $bar): void {
                $counts[$outcome]++;
                $bar->advance();

                if ($outcome === 'incomplete' || $why !== null) {
                    $bar->clear();
                    $this->line("  {$piece->number}: ".str_replace('_', ' ', $outcome).($why !== null ? ", {$why}" : ''));

                    foreach ($photos as $photo) {
                        $this->line("    {$photo['number']}: {$photo['why']}");
                    }

                    $bar->display();
                }
            });
        } finally {
            $bar->finish();
            $this->newLine();
        }

        $this->info('Done.');
        $this->line("  {$counts['made']} made as drafts, complete");
        $this->line("  {$counts['matched']} untouched drafts made to match, complete");
        $this->line("  {$counts['incomplete']} incomplete (not for atelier:publish until brought in again)");
        $this->line("  {$counts['left_alone']} left alone");
        $this->line('The record: '.$records->resultPath($package->id));

        return $counts['incomplete'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function confirmedSite(string $site): bool
    {
        $given = $this->option('site');

        if (! is_string($given) || $given === '') {
            $given = $this->input->isInteractive() ? $this->ask("Type this site's name to bring the package in") : null;
        }

        return is_string($given) && trim($given) === $site;
    }

    /**
     * @param  list<string>  $numbers
     */
    private function listed(string $heading, array $numbers): void
    {
        $this->line($heading.': '.count($numbers));

        foreach ($numbers as $number) {
            $this->line('  '.OutputFormatter::escape($number));
        }
    }
}
