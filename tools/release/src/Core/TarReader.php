<?php

declare(strict_types=1);

namespace Release\Core;

use Generator;

/**
 * Reads a release archive and refuses anything a release would not hold.
 *
 * It accepts only what TarWriter writes: a gzip-compressed POSIX ustar
 * archive of folders and regular files with safe relative paths and modes
 * 0755 or 0644, each folder listed before what it holds, no path twice,
 * and nothing but zeros after the end marker. Links, devices, extended
 * (PAX or GNU) headers, a bad checksum or a short read stop it with an
 * ArchiveError. It never writes anything itself: a caller that wants an
 * entry's bytes passes a sink, and the reader streams them there.
 */
final class TarReader
{
    private const int BLOCK = 512;

    private const int MAX_TRAILER = 1 << 16;

    /** @param bool $compressed false for a plain tar (a backup's media, after decryption) */
    public function __construct(
        private readonly string $path,
        private readonly Limits $limits = new Limits,
        private readonly bool $compressed = true,
    ) {}

    /**
     * Each entry of the archive, in order, with the SHA-256 of a file's
     * bytes. The sink is called with the entry (without its digest)
     * before its bytes are read; if it returns a stream, the bytes are
     * written there. The whole archive must be read through for it to be
     * known to be valid: a problem found later throws then.
     *
     * @param  null|callable(Entry): (resource|null)  $sink
     * @return Generator<int, Entry>
     */
    public function entries(?callable $sink = null): Generator
    {
        $in = $this->open();

        try {
            $seen = [];
            $count = 0;
            $total = 0;

            while (true) {
                $block = $this->read($in, self::BLOCK, 'a header');

                if ($block === str_repeat("\0", self::BLOCK)) {
                    $this->readEnd($in);

                    return;
                }

                $entry = $this->parse($block);

                if (++$count > $this->limits->maxEntries) {
                    throw new ArchiveError('The archive holds more than '.$this->limits->maxEntries.' entries.');
                }

                if ($entry->size > $this->limits->maxFileBytes) {
                    throw new ArchiveError(sprintf('%s is larger than the %d bytes a file may have.', PathRules::quote($entry->path), $this->limits->maxFileBytes));
                }

                $total += $entry->size;

                if ($total > $this->limits->maxBytes) {
                    throw new ArchiveError('The archive holds more than '.$this->limits->maxBytes.' bytes.');
                }

                if (isset($seen[$entry->path])) {
                    throw new ArchiveError(sprintf('%s appears twice in the archive.', PathRules::quote($entry->path)));
                }

                $parent = PathRules::parent($entry->path);

                if ($parent !== '' && ($seen[$parent] ?? null) !== Entry::DIR) {
                    throw new ArchiveError(sprintf('%s comes before the folder that holds it, or that folder is a file.', PathRules::quote($entry->path)));
                }

                $seen[$entry->path] = $entry->type;

                if ($entry->isDir()) {
                    yield $entry;

                    continue;
                }

                $out = $sink === null ? null : $sink($entry);
                yield $entry->withDigest($this->copy($in, $entry, $out));
            }
        } finally {
            fclose($in);
        }
    }

    /**
     * Reads the whole archive and returns its entries without keeping any
     * bytes: the validation a caller runs before extracting anything.
     *
     * @return list<Entry>
     */
    public function validate(): array
    {
        return iterator_to_array($this->entries(), false);
    }

    /** @return resource */
    private function open()
    {
        if (! is_file($this->path)) {
            throw new ArchiveError(sprintf('%s is not a file.', PathRules::quote($this->path)));
        }

        if (! $this->compressed) {
            $plain = @fopen($this->path, 'rb');

            if ($plain === false) {
                throw new ArchiveError('The archive cannot be opened.');
            }

            return $plain;
        }

        $raw = @fopen($this->path, 'rb');
        $magic = $raw === false ? false : fread($raw, 2);

        if ($raw !== false) {
            fclose($raw);
        }

        // compress.zlib:// would read an uncompressed file as it is.
        if ($magic !== "\x1f\x8b") {
            throw new ArchiveError('The archive is not gzip-compressed.');
        }

        $in = @fopen('compress.zlib://'.$this->path, 'rb');

        if ($in === false) {
            throw new ArchiveError('The archive cannot be opened.');
        }

        return $in;
    }

    private function parse(string $block): Entry
    {
        $expected = self::octal(substr($block, 148, 8), 'checksum');
        $actual = array_sum(array_map('ord', str_split(substr_replace($block, str_repeat(' ', 8), 148, 8))));

        if ($expected !== $actual) {
            throw new ArchiveError('A header\'s checksum does not match: the archive is damaged.');
        }

        if (substr($block, 257, 6) !== "ustar\0" || substr($block, 263, 2) !== '00') {
            throw new ArchiveError('A header is not POSIX ustar.');
        }

        $name = self::string(substr($block, 0, 100));
        $prefix = self::string(substr($block, 345, 155));
        $path = $prefix === '' ? $name : $prefix.'/'.$name;
        $type = $block[156];
        $mode = self::octal(substr($block, 100, 8), 'mode');
        $size = self::octal(substr($block, 124, 12), 'size');

        $kind = match ($type) {
            '0', "\0" => Entry::FILE,
            '5' => Entry::DIR,
            '1' => 'a hard link',
            '2' => 'a symbolic link',
            '3', '4' => 'a device',
            '6' => 'a named pipe',
            'x', 'g' => 'an extended (PAX) header',
            'L', 'K' => 'a GNU long-name header',
            default => 'an entry of unknown type',
        };

        if ($kind !== Entry::FILE && $kind !== Entry::DIR) {
            throw new ArchiveError(sprintf('%s is %s, which a release never holds.', PathRules::quote($path), $kind));
        }

        if (self::string(substr($block, 157, 100)) !== '') {
            throw new ArchiveError(sprintf('%s names a link target.', PathRules::quote($path)));
        }

        if ($kind === Entry::DIR) {
            if (! str_ends_with($path, '/')) {
                throw new ArchiveError(sprintf('The folder %s is not written as a folder.', PathRules::quote($path)));
            }

            $path = substr($path, 0, -1);
        } elseif (str_ends_with($path, '/')) {
            throw new ArchiveError(sprintf('The file %s is written as a folder.', PathRules::quote($path)));
        }

        $entry = new Entry($path, $kind, $mode, $size);
        $problem = $entry->problem();

        if ($problem !== null) {
            throw new ArchiveError(sprintf('%s is refused: %s.', PathRules::quote($path), $problem));
        }

        return $entry;
    }

    /**
     * @param  resource  $in
     * @param  resource|null  $out
     */
    private function copy($in, Entry $entry, $out): string
    {
        $digest = hash_init('sha256');
        $left = $entry->size;

        while ($left > 0) {
            $chunk = $this->read($in, min($left, 1 << 16), 'the bytes of '.PathRules::quote($entry->path));
            $left -= strlen($chunk);
            hash_update($digest, $chunk);

            if ($out !== null && fwrite($out, $chunk) !== strlen($chunk)) {
                throw new ArchiveError(sprintf('Could not write %s.', PathRules::quote($entry->path)));
            }
        }

        $padding = (self::BLOCK - $entry->size % self::BLOCK) % self::BLOCK;

        if ($padding > 0) {
            $this->read($in, $padding, 'padding');
        }

        return hash_final($digest);
    }

    /** @param resource $in */
    private function readEnd($in): void
    {
        if ($this->read($in, self::BLOCK, 'the end marker') !== str_repeat("\0", self::BLOCK)) {
            throw new ArchiveError('The archive\'s end marker is incomplete.');
        }

        $trailer = 0;

        while (! feof($in)) {
            $chunk = fread($in, 1 << 13);

            if ($chunk === false) {
                throw new ArchiveError('The end of the archive cannot be read.');
            }

            $trailer += strlen($chunk);

            if ($trailer > self::MAX_TRAILER || trim($chunk, "\0") !== '') {
                throw new ArchiveError('The archive has data after its end marker.');
            }
        }
    }

    /** @param resource $in */
    private function read($in, int $length, string $what): string
    {
        $data = '';

        while (($missing = $length - strlen($data)) > 0 && ! feof($in)) {
            $chunk = @fread($in, $missing);

            if ($chunk === false) {
                break;
            }

            $data .= $chunk;
        }

        if (strlen($data) !== $length) {
            throw new ArchiveError('The archive ends early, in '.$what.': it is truncated or damaged.');
        }

        return $data;
    }

    private static function string(string $field): string
    {
        $nul = strpos($field, "\0");

        return $nul === false ? $field : substr($field, 0, $nul);
    }

    private static function octal(string $field, string $what): int
    {
        $digits = trim(self::string($field), ' ');

        if (preg_match('/^[0-7]{1,11}$/', $digits) !== 1) {
            throw new ArchiveError('A header has a malformed '.$what.' field.');
        }

        return (int) octdec($digits);
    }
}
