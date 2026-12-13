<?php

declare(strict_types=1);

namespace Release\Remote;

use Closure;
use Release\Host\Gate;
use Release\Host\Pointer;
use Release\Operation\Journal;
use Release\Operation\Lock;

/**
 * A backup on its own: writes paused and drained, the set made and
 * checked (BackupMaker), and the site reopened whether or not it
 * succeeded (the database is only read).
 */
final class Backup
{
    /**
     * @param  array<string, mixed>  $params
     * @param  Closure(string): void  $say
     * @return array<string, mixed>
     */
    public static function run(Target $target, array $params, Closure $say): array
    {
        $layout = $target->layout;
        $lock = Lock::acquire($layout->lock('deploy'), 'backup');
        $journal = new Journal($layout->journal());
        Steps::assertSettled($journal);
        $release = (new Pointer($layout))->read();

        if ($release === null || $layout->gateClosed()) {
            throw new Refused('The target has no open, active release to back up.');
        }

        Leftovers::remove($target);
        $target->assertIdentity();

        $steps = new Steps($journal, 'backup at '.gmdate('Ymd\THis\Z'), $say);
        $gate = new Gate($layout, $target->php);
        $steps->run('gate', function () use ($gate, $release) {
            $gate->close($release);
            $gate->drain(Deploy::DRAIN_SECONDS);
        }, ['release' => $release]);

        try {
            $set = $steps->run('backup', fn () => BackupMaker::make($target, $release));
        } finally {
            $steps->run('reopen', fn () => $gate->open($release), ['release' => $release]);
        }

        $lock->release();

        return ['summary' => 'Backup set '.$set['id'].' made and checked (without the key).', 'set' => $set, 'release' => $release];
    }
}
