<?php

declare(strict_types=1);

namespace Release\Transport;

use Closure;

/**
 * How the local side reaches a target: runs a command there and moves
 * files to and from it. Two implementations: OpenSSH, for a hosted
 * target, and the local machine itself, for tests and rehearsals in which
 * the target's folders are on the same machine (Local).
 *
 * Commands are argument lists, never shell text: each implementation
 * quotes them for its own way of running them.
 */
interface Transport
{
    /**
     * @param  list<string>  $command
     * @param  string|null  $input  a local file given to the command as its standard input
     * @param  Closure(string): void|null  $progress  called with each line the command writes to standard error
     */
    public function run(array $command, ?string $input = null, ?Closure $progress = null, float $timeout = 3600): Result;

    /** Copies a local file to the target: written beside its place with mode 0600, then renamed over it. */
    public function upload(string $local, string $remote): void;

    /** Copies a file from the target into a new local file. */
    public function download(string $remote, string $local): void;

    public function describe(): string;
}
