<?php

namespace App\Console\Commands;

use App\Atelier\CatalogPublication;
use App\Atelier\ImportRecords;
use App\Atelier\SiteIdentity;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Puts on the site the drafts from Atelier Catalog that are ready (D-294;
 * docs/plans/atelier-catalog-sync.md). App\Atelier\CatalogPublication says
 * which are. It lists them, and the others with the reason, and publishes
 * exactly the listed ones once the site's name is typed in.
 *
 * A piece's address is made from its title at this moment and never
 * changes afterwards.
 *
 *     php artisan atelier:publish
 *     php artisan atelier:publish --except=ART-0007,ART-0012
 */
#[Signature('atelier:publish
    {--except= : Piece numbers to leave out, with commas between them}
    {--site= : The site\'s name, in place of typing it when asked}')]
#[Description('Publish the drafts from Atelier Catalog that are complete and ready')]
class AtelierPublish extends Command
{
    public function handle(SiteIdentity $identity, CatalogPublication $publication, ImportRecords $records): int
    {
        $except = array_values(array_filter(array_map(trim(...), explode(',', (string) $this->option('except'))), fn (string $number): bool => $number !== ''));

        foreach ($except as $number) {
            if (preg_match('/\AART-\d{4,}\z/', $number) !== 1) {
                $this->error("--except takes piece numbers such as ART-0007; \"{$number}\" is not one.");

                return self::INVALID;
            }
        }

        try {
            $site = $identity->name();
            $records->lock();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        try {
            return $this->publish($site, $publication, $except);
        } finally {
            $records->unlock();
        }
    }

    /**
     * @param  list<string>  $except
     */
    private function publish(string $site, CatalogPublication $publication, array $except): int
    {
        $this->line("This site is: <info>{$site}</info>");

        $repaired = $publication->repair();
        $this->line("Pieces from Atelier already on the site: {$repaired['pieces']}; their photo copies were checked.");

        foreach ($repaired['lacking'] as $number) {
            $this->warn("  {$number}: its public photo copies are not all there.");
        }

        $candidates = $publication->candidates($except);
        $numbers = array_column($candidates, 'number');

        foreach (array_diff($except, $numbers) as $unknown) {
            $this->error("--except names {$unknown}, which is not a draft from Atelier waiting to be published. Nothing was published.");

            return self::FAILURE;
        }

        $ready = array_values(array_filter($candidates, fn (array $candidate): bool => $candidate['why'] === null));
        $held = array_values(array_filter($candidates, fn (array $candidate): bool => $candidate['why'] !== null));

        $this->line('Not to be published: '.count($held));

        foreach ($held as $candidate) {
            $this->line("  {$candidate['number']}: {$candidate['why']}");
        }

        $this->line('To be published: '.count($ready));

        if ($ready === []) {
            $this->info('Nothing to publish.');

            return $repaired['lacking'] === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->line('  '.wordwrap(implode(', ', array_column($ready, 'number')), 100, "\n  "));

        $given = $this->option('site');

        if (! is_string($given) || $given === '') {
            $given = $this->input->isInteractive() ? $this->ask("Type this site's name to publish these ".count($ready).' pieces') : null;
        }

        if (! is_string($given) || trim($given) !== $site) {
            $this->error('The site\'s name was not given. Nothing was published.');

            return self::FAILURE;
        }

        $published = 0;
        $trouble = 0;

        foreach ($ready as $candidate) {
            $outcome = $publication->publish($candidate);

            if ($outcome === 'published') {
                $published++;

                continue;
            }

            $trouble++;
            $this->warn("  {$candidate['number']}: ".($outcome === 'changed' ? 'skipped, it changed since the list was shown' : $outcome));
        }

        $this->info("Published: {$published}.");

        return $trouble === 0 && $repaired['lacking'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
