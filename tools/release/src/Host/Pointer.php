<?php

declare(strict_types=1);

namespace Release\Host;

use RuntimeException;

/**
 * The private file naming the active release. The front controller and the
 * cron wrapper read it on every request and run; a switch writes the new
 * name beside it and renames it over the old one, which on one filesystem
 * replaces it in one step: a reader sees the old name or the new one,
 * never part of either.
 */
final readonly class Pointer
{
    public function __construct(private Layout $layout) {}

    public function read(): ?string
    {
        $name = @file_get_contents($this->layout->pointer());

        if ($name === false) {
            return null;
        }

        $name = trim($name);

        return preg_match(Layout::RELEASE_NAME, $name) === 1 ? $name : null;
    }

    public function switchTo(string $name): void
    {
        if (! is_file($this->layout->release($name).'/public/index.php')) {
            throw new RuntimeException('Release '.$name.' is not unpacked: nothing switched.');
        }

        $final = $this->layout->pointer();
        $partial = $final.'.partial-'.bin2hex(random_bytes(4));
        $handle = fopen($partial, 'xb');

        if ($handle === false) {
            throw new RuntimeException('Cannot write beside the pointer: nothing switched.');
        }

        try {
            if (fwrite($handle, $name."\n") !== strlen($name) + 1 || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Could not write the new pointer to the disk: nothing switched.');
            }
        } catch (RuntimeException $error) {
            fclose($handle);
            @unlink($partial);

            throw $error;
        }

        fclose($handle);
        chmod($partial, 0600);

        if (! rename($partial, $final)) {
            @unlink($partial);

            throw new RuntimeException('Could not replace the pointer: nothing switched.');
        }
    }
}
