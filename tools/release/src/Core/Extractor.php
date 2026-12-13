<?php

declare(strict_types=1);

namespace Release\Core;

/**
 * Unpacks a release archive into a folder that does not exist yet.
 *
 * The whole archive is read and validated first; nothing is written until
 * it has passed. Then it is read again and unpacked, with the same checks.
 * If the second pass fails, the half-written folder is removed. Folders
 * get mode 0755 and files the mode the archive gives (0644 or 0755).
 */
final class Extractor
{
    public function __construct(
        private readonly Limits $limits = new Limits,
        private readonly bool $compressed = true,
    ) {}

    /** @return list<Entry> the entries unpacked */
    public function extract(string $archive, string $destination): array
    {
        $reader = new TarReader($archive, $this->limits, $this->compressed);
        $reader->validate();

        if (file_exists($destination) || is_link($destination)) {
            throw new ArchiveError(sprintf('%s already exists; a release is unpacked into a new folder.', PathRules::quote($destination)));
        }

        if (! @mkdir($destination, 0755) || ! chmod($destination, 0755)) {
            throw new ArchiveError(sprintf('Cannot create %s.', PathRules::quote($destination)));
        }

        $open = null;
        $entries = [];

        try {
            $sink = function (Entry $entry) use ($destination, &$open) {
                $stream = @fopen($destination.'/'.$entry->path, 'xb');

                if ($stream === false) {
                    throw new ArchiveError(sprintf('Cannot create %s.', PathRules::quote($entry->path)));
                }

                return $open = $stream;
            };

            foreach ($reader->entries($sink) as $entry) {
                $target = $destination.'/'.$entry->path;

                if ($entry->isDir()) {
                    if (! @mkdir($target, 0755)) {
                        throw new ArchiveError(sprintf('Cannot create the folder %s.', PathRules::quote($entry->path)));
                    }
                } else {
                    if (is_resource($open)) {
                        fclose($open);
                    }

                    $open = null;
                }

                if (! chmod($target, $entry->mode)) {
                    throw new ArchiveError(sprintf('Cannot set the mode of %s.', PathRules::quote($entry->path)));
                }

                $entries[] = $entry;
            }
        } catch (ArchiveError $error) {
            if (is_resource($open)) {
                fclose($open);
            }

            self::remove($destination);

            throw $error;
        }

        return $entries;
    }

    /** Removes a folder this tool created, without following links. */
    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::remove($path.'/'.$name);
            }
        }

        @rmdir($path);
    }
}
