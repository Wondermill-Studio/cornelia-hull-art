<?php

declare(strict_types=1);

namespace Release\Core;

use Closure;
use DeflateContext;
use HashContext;

/**
 * Writes a gzip-compressed POSIX ustar archive that is the same, byte for
 * byte, every time it is given the same entries.
 *
 * It writes to a new file, or to a callback that receives the bytes as
 * they are made (a backup streams its media archive into the encryptor
 * that way, uncompressed, without holding it in memory or on disk).
 *
 * Every entry gets the same time (the commit's), owner 0 and no owner
 * names; the gzip header carries no time or name. Only folders and
 * regular files can be written. The caller gives entries in order, each
 * folder before what it holds; the reader insists on that order.
 */
final class TarWriter
{
    /** @var resource|null */
    private $out = null;

    /** @var (Closure(string): void)|null */
    private ?Closure $sink = null;

    private ?DeflateContext $deflate = null;

    private HashContext $digest;

    private bool $closed = false;

    /**
     * @param  string|(Closure(string): void)  $target  a file that must not exist yet, or a callback
     * @param  bool  $compress  gzip the archive (a release always is)
     */
    public function __construct(string|Closure $target, private readonly int $mtime, bool $compress = true)
    {
        if ($target instanceof Closure) {
            $this->sink = $target;
        } else {
            $out = @fopen($target, 'xb');

            if ($out === false) {
                throw new ArchiveError(sprintf('Cannot create %s: it exists or its folder is not writable.', PathRules::quote($target)));
            }

            $this->out = $out;
        }

        if ($compress) {
            $deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 9]);

            if ($deflate === false) {
                throw new ArchiveError('zlib could not start a gzip stream.');
            }

            $this->deflate = $deflate;
        }

        $this->digest = hash_init('sha256');
    }

    public function addDirectory(string $path): void
    {
        PathRules::assertSafe($path);
        $this->write(self::header($path.'/', '5', Entry::DIR_MODE, 0, $this->mtime));
    }

    public function addContents(string $path, string $contents, int $mode = 0644): void
    {
        $this->assertFile($path, $mode);
        $this->write(self::header($path, '0', $mode, strlen($contents), $this->mtime));
        $this->write($contents);
        $this->pad(strlen($contents));
    }

    public function addFile(string $path, string $source, int $mode): void
    {
        $this->assertFile($path, $mode);
        clearstatcache(true, $source);
        $size = is_file($source) && ! is_link($source) ? filesize($source) : false;
        $in = $size === false ? false : @fopen($source, 'rb');

        if ($in === false) {
            throw new ArchiveError(sprintf('Cannot read %s as a regular file.', PathRules::quote($source)));
        }

        $this->write(self::header($path, '0', $mode, $size, $this->mtime));
        $written = 0;

        while (! feof($in)) {
            $chunk = fread($in, 1 << 16);

            if ($chunk === false) {
                break;
            }

            $written += strlen($chunk);
            $this->write($chunk);
        }

        fclose($in);

        if ($written !== $size) {
            throw new ArchiveError(sprintf('%s changed size while it was being archived.', PathRules::quote($source)));
        }

        $this->pad($size);
    }

    /** Ends the archive and returns the SHA-256 of the bytes written. */
    public function close(): string
    {
        if ($this->closed) {
            throw new ArchiveError('The archive is already closed.');
        }

        $this->write(str_repeat("\0", 1024));

        if ($this->deflate !== null) {
            $this->emit(deflate_add($this->deflate, '', ZLIB_FINISH));
        }

        $this->closed = true;

        if ($this->out !== null && (! fflush($this->out) || ! fclose($this->out))) {
            throw new ArchiveError('The archive could not be written to the disk.');
        }

        return hash_final($this->digest);
    }

    /**
     * A ustar header. Long paths are split into the prefix and name fields
     * at a slash; a path that cannot be split is refused.
     */
    public static function header(string $path, string $type, int $mode, int $size, int $mtime): string
    {
        [$prefix, $name] = self::split($path);

        $header = str_pad($name, 100, "\0")
            .sprintf('%07o', $mode)."\0"
            .sprintf('%07o', 0)."\0"
            .sprintf('%07o', 0)."\0"
            .sprintf('%011o', $size)."\0"
            .sprintf('%011o', $mtime)."\0"
            .str_repeat(' ', 8)
            .$type
            .str_repeat("\0", 100)
            ."ustar\0"
            .'00'
            .str_repeat("\0", 32)
            .str_repeat("\0", 32)
            .str_repeat("\0", 8)
            .str_repeat("\0", 8)
            .str_pad($prefix, 155, "\0")
            .str_repeat("\0", 12);

        $checksum = array_sum(array_map('ord', str_split($header)));

        return substr_replace($header, sprintf('%06o', $checksum)."\0 ", 148, 8);
    }

    /** @return array{string, string} the prefix and name fields */
    private static function split(string $path): array
    {
        if (strlen($path) <= 100) {
            return ['', $path];
        }

        $offset = 0;

        while (($slash = strpos($path, '/', $offset)) !== false) {
            if ($slash <= 155 && strlen($path) - $slash - 1 <= 100 && $slash < strlen($path) - 1) {
                return [substr($path, 0, $slash), substr($path, $slash + 1)];
            }

            $offset = $slash + 1;
        }

        throw new ArchiveError(sprintf('The path %s is too long for a ustar archive.', PathRules::quote($path)));
    }

    private function assertFile(string $path, int $mode): void
    {
        PathRules::assertSafe($path);

        if (! in_array($mode, Entry::FILE_MODES, true)) {
            throw new ArchiveError(sprintf('A file must have mode 0644 or 0755, not %04o.', $mode));
        }
    }

    private function pad(int $size): void
    {
        $remainder = $size % 512;

        if ($remainder !== 0) {
            $this->write(str_repeat("\0", 512 - $remainder));
        }
    }

    private function write(string $data): void
    {
        if ($this->closed) {
            throw new ArchiveError('The archive is already closed.');
        }

        $this->emit($this->deflate === null ? $data : deflate_add($this->deflate, $data, ZLIB_NO_FLUSH));
    }

    private function emit(string|false $compressed): void
    {
        if ($compressed === false) {
            throw new ArchiveError('zlib failed while compressing the archive.');
        }

        if ($compressed === '') {
            return;
        }

        hash_update($this->digest, $compressed);

        if ($this->sink !== null) {
            ($this->sink)($compressed);

            return;
        }

        if ($this->out === null || fwrite($this->out, $compressed) !== strlen($compressed)) {
            throw new ArchiveError('The archive could not be written to the disk.');
        }
    }
}
