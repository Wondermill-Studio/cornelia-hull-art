<?php

declare(strict_types=1);

namespace Release\Host;

use RuntimeException;

/**
 * Writes paused, and the writers already running let finish.
 *
 * Closing is Laravel's own maintenance mode, run by the current release
 * against the shared storage (`artisan down --render=errors::503`), so
 * visitors see the site's own 503 page with Retry-After, the scheduler
 * and the queue stand still, and the gate stays closed if the deploy dies:
 * recovery decides when it opens. Draining takes the gate lock
 * exclusively, which waits for every request and cron run holding it
 * shared (the front controller and the cron wrapper), up to a time limit.
 */
final class Gate
{
    /** @var resource|null */
    private $drained = null;

    public function __construct(private readonly Layout $layout, private readonly Php $php) {}

    public function close(string $release): void
    {
        $this->php->artisan($this->layout, $release, ['down', '--render=errors::503', '--retry=60']);

        if (! $this->layout->gateClosed()) {
            throw new RuntimeException('artisan down ran, but the shared storage has no maintenance file: the gate is not closed.');
        }
    }

    /**
     * Waits until no request or cron run is in flight, then holds them off
     * until open(). Gives up after $seconds, leaving the gate closed.
     */
    public function drain(float $seconds): void
    {
        if (! $this->layout->gateClosed()) {
            throw new RuntimeException('Close the gate before draining: new writers would keep arriving.');
        }

        $handle = fopen($this->layout->lock('gate'), 'c');

        if ($handle === false) {
            throw new RuntimeException('Cannot open the gate lock.');
        }

        $deadline = microtime(true) + $seconds;

        while (! flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);

                throw new RuntimeException(sprintf('Requests or jobs still running after %.0f seconds; the gate stays closed.', $seconds));
            }

            usleep(100_000);
        }

        $this->drained = $handle;
    }

    public function open(string $release): void
    {
        $this->php->artisan($this->layout, $release, ['up']);

        if ($this->layout->gateClosed()) {
            throw new RuntimeException('artisan up ran, but the maintenance file is still there.');
        }

        if ($this->drained !== null) {
            flock($this->drained, LOCK_UN);
            fclose($this->drained);
            $this->drained = null;
        }
    }
}
