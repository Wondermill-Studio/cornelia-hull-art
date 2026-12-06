<?php

namespace App\Console\Commands;

use App\Models\Photograph;
use App\Photos\SourceStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Reads every source photograph and compares it with the checksum taken
 * when it was uploaded (plan section 6, "Recorded for every photograph").
 * Reports anything missing or altered and fails (exit code 1) if there is
 * any. Changes nothing. Scheduled weekly.
 */
#[Signature('photos:verify {--photo=* : Only these photographs (ids)}')]
#[Description('Check every source photograph against its checksum')]
class VerifyPhotos extends Command
{
    public function handle(SourceStore $sources): int
    {
        $query = Photograph::withTrashed()->orderBy('id');
        $only = array_map(intval(...), (array) $this->option('photo'));

        if ($only !== []) {
            $query->whereKey($only);
        }

        $checked = 0;
        $problems = 0;

        foreach ($query->lazyById(100) as $photo) {
            $checked++;
            $actual = $sources->checksum($photo);

            if ($actual === null) {
                $problems++;
                $this->error('Photograph '.$photo->id.' ('.OutputFormatter::escape($photo->original_name).'): the source file is missing.');
            } elseif (! hash_equals($photo->checksum_sha256, $actual)) {
                $problems++;
                $this->error('Photograph '.$photo->id.' ('.OutputFormatter::escape($photo->original_name).'): the source file has changed since it was uploaded.');
            }
        }

        $this->line("Checked {$checked} source photographs: ".($problems === 0 ? 'all as uploaded.' : "{$problems} missing or changed."));

        return $problems === 0 ? self::SUCCESS : self::FAILURE;
    }
}
