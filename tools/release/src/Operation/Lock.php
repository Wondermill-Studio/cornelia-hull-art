<?php

declare(strict_types=1);

namespace Release\Operation;

use RuntimeException;

/**
 * The deployment lock: one operation at a time on a target, whatever
 * started it. An exclusive flock() on a file in the target's private
 * folder, taken without waiting; the holder writes who it is into the
 * file, so a refused operation can say what holds the lock.
 *
 * The lock is released when the holder releases it or its process ends,
 * so a crashed deploy never leaves a stale lock. What it says about
 * an interrupted operation is the journal's to tell, not the lock's.
 */
final class Lock
{
    /** @var resource|null */
    private $handle = null;

    private function __construct(private readonly string $path) {}

    /** @throws LockHeld when another operation holds it */
    public static function acquire(string $path, string $operation): self
    {
        $handle = @fopen($path, 'c+');

        if ($handle === false) {
            throw new RuntimeException('Cannot open the lock file '.$path.'.');
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            $holder = stream_get_contents($handle);
            fclose($handle);

            throw new LockHeld(trim((string) $holder));
        }

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode(['operation' => $operation, 'pid' => getmypid(), 'since' => gmdate('Y-m-d\TH:i:s\Z')], JSON_UNESCAPED_SLASHES)."\n");
        fflush($handle);

        $lock = new self($path);
        $lock->handle = $handle;

        return $lock;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }

        ftruncate($this->handle, 0);
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }

    public function __destruct()
    {
        $this->release();
    }

    public function path(): string
    {
        return $this->path;
    }
}
