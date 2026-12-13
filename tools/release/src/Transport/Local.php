<?php

declare(strict_types=1);

namespace Release\Transport;

use Closure;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The target is on this machine: commands run here, files are copied.
 * For the tool's own tests and for a rehearsal run inside the target's
 * container; everything else about an operation (the helper, its digest,
 * the journal) is the same as over SSH.
 */
final class Local implements Transport
{
    public function run(array $command, ?string $input = null, ?Closure $progress = null, float $timeout = 3600): Result
    {
        $process = new Process($command, null, null, null, $timeout);
        $stream = null;

        if ($input !== null) {
            $stream = fopen($input, 'rb');

            if ($stream === false) {
                throw new RuntimeException('Cannot read '.$input);
            }

            $process->setInput($stream);
        }

        $lines = new LineSplitter($progress);
        $process->run(function (string $type, string $data) use ($lines) {
            if ($type === Process::ERR) {
                $lines->add($data);
            }
        });
        $lines->flush();

        if (is_resource($stream)) {
            fclose($stream);
        }

        return new Result((int) $process->getExitCode(), $process->getOutput(), $process->getErrorOutput());
    }

    public function upload(string $local, string $remote): void
    {
        $partial = $remote.'.partial';

        if (! copy($local, $partial) || ! chmod($partial, 0600) || ! rename($partial, $remote)) {
            @unlink($partial);

            throw new RuntimeException('Could not copy '.$local.' to '.$remote);
        }
    }

    public function download(string $remote, string $local): void
    {
        if (file_exists($local)) {
            throw new RuntimeException($local.' exists already.');
        }

        if (! copy($remote, $local)) {
            throw new RuntimeException('Could not copy '.$remote);
        }

        chmod($local, 0600);
    }

    public function describe(): string
    {
        return 'this machine';
    }
}
