<?php

declare(strict_types=1);

namespace Release\Remote;

use Release\Artifact\Inspector;
use Release\Core\Extractor;
use Release\Core\Manifest;
use RuntimeException;
use Throwable;

/**
 * Unpacks a release archive the local side sent, on the host, after
 * checking it there again: its SHA-256 against the one the operator gave
 * (from the plan or a record they trust), then the whole inspection of
 * `inspect`. It is unpacked into a new folder beside the releases and
 * renamed into place only when complete, so a release folder is never
 * half-written. A release already unpacked is kept if it is the same
 * release, byte for byte, by its manifest. Called under the deployment
 * lock; folders left by an unpacking that was cut short are removed first.
 */
final class Unpacker
{
    public static function unpack(Target $target, string $archive, string $sha256): Manifest
    {
        if (! is_file($archive)) {
            throw new Refused('The archive was not received.');
        }

        $actual = hash_file('sha256', $archive);

        if (! hash_equals(strtolower($sha256), (string) $actual)) {
            throw new Refused(sprintf('The archive on the target has SHA-256 %s, not %s: it is not the release planned.', $actual, $sha256));
        }

        $inspection = (new Inspector)->inspect($archive, $sha256);

        if (! $inspection->passed() || $inspection->manifest === null) {
            throw new Refused("The archive does not pass inspection on the target:\n- ".implode("\n- ", $inspection->problems));
        }

        $manifest = $inspection->manifest;
        $name = $manifest->releaseName();
        $destination = $target->layout->release($name);

        if (is_dir($destination)) {
            $existing = @file_get_contents($destination.'/'.Manifest::FILE);

            if ($existing === false || Manifest::fromJson($existing)->toJson() !== $manifest->toJson()) {
                throw new Refused('A different release of the same name is already unpacked: '.$name);
            }

            return $manifest;
        }

        // An unpacking cut short leaves its folder; the caller holds the lock, so none is still being written.
        foreach (glob($target->layout->root.'/releases/.partial-*') ?: [] as $leftover) {
            Extractor::remove($leftover);
        }

        $partial = $target->layout->root.'/releases/.partial-'.$name.'-'.bin2hex(random_bytes(4));

        try {
            (new Extractor)->extract($archive, $partial);

            if (! rename($partial, $destination)) {
                throw new RuntimeException('Could not move the unpacked release into place.');
            }
        } catch (Throwable $error) {
            Extractor::remove($partial);

            throw $error;
        }

        return $manifest;
    }
}
