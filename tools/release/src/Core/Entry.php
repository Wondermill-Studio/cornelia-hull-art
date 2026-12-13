<?php

declare(strict_types=1);

namespace Release\Core;

/**
 * One folder or file of a release: the only two kinds a release holds.
 *
 * Links, devices and the like are never entries; the reader refuses them.
 * Modes are limited to the two a release needs, so nothing arrives
 * writable by others or set-uid.
 */
final readonly class Entry
{
    public const string FILE = 'file';

    public const string DIR = 'dir';

    public const int DIR_MODE = 0755;

    /** @var list<int> */
    public const array FILE_MODES = [0644, 0755];

    public function __construct(
        public string $path,
        public string $type,
        public int $mode,
        public int $size = 0,
        public ?string $sha256 = null,
    ) {}

    public static function dir(string $path): self
    {
        return new self($path, self::DIR, self::DIR_MODE);
    }

    public static function file(string $path, int $mode, int $size, string $sha256): self
    {
        return new self($path, self::FILE, $mode, $size, $sha256);
    }

    public function isDir(): bool
    {
        return $this->type === self::DIR;
    }

    public function withDigest(string $sha256): self
    {
        return new self($this->path, $this->type, $this->mode, $this->size, $sha256);
    }

    /** Why this entry is not acceptable in a release, or null. */
    public function problem(): ?string
    {
        $path = PathRules::problem($this->path);

        if ($path !== null) {
            return 'its path is refused: '.$path;
        }

        return match ($this->type) {
            self::DIR => match (true) {
                $this->mode !== self::DIR_MODE => sprintf('a folder must have mode 0755, not %04o', $this->mode),
                $this->size !== 0 => 'a folder has no size',
                $this->sha256 !== null => 'a folder has no digest',
                default => null,
            },
            self::FILE => match (true) {
                ! in_array($this->mode, self::FILE_MODES, true) => sprintf('a file must have mode 0644 or 0755, not %04o', $this->mode),
                $this->size < 0 => 'its size is negative',
                $this->sha256 !== null && preg_match('/^[0-9a-f]{64}$/', $this->sha256) !== 1 => 'its digest is not a SHA-256',
                default => null,
            },
            default => 'it is neither a file nor a folder',
        };
    }

    /** @return array{path: string, type: string, mode: string, size?: int, sha256?: string} */
    public function toArray(): array
    {
        $array = ['path' => $this->path, 'type' => $this->type, 'mode' => sprintf('%04o', $this->mode)];

        if (! $this->isDir()) {
            $array['size'] = $this->size;
            $array['sha256'] = (string) $this->sha256;
        }

        return $array;
    }

    /** @param array<mixed> $array */
    public static function fromArray(array $array): self
    {
        $keys = array_keys($array);
        sort($keys);
        $type = $array['type'] ?? null;
        $expected = $type === self::DIR ? ['mode', 'path', 'type'] : ['mode', 'path', 'sha256', 'size', 'type'];

        if ($keys !== $expected) {
            throw new ArchiveError('A manifest entry has unexpected or missing fields.');
        }

        $path = $array['path'];
        $mode = $array['mode'];

        if (! is_string($path) || ! is_string($mode) || preg_match('/^0[0-7]{3}$/', $mode) !== 1) {
            throw new ArchiveError('A manifest entry has a malformed path or mode.');
        }

        if ($type === self::DIR) {
            $entry = new self($path, self::DIR, (int) octdec($mode));
        } else {
            $size = $array['size'];
            $sha256 = $array['sha256'];

            if (! is_string($type) || ! is_int($size) || ! is_string($sha256)) {
                throw new ArchiveError('A manifest entry has a malformed type, size or digest.');
            }

            $entry = new self($path, $type, (int) octdec($mode), $size, $sha256);
        }

        $problem = $entry->problem();

        if ($problem !== null) {
            throw new ArchiveError(sprintf('The manifest entry %s is refused: %s.', PathRules::quote($path), $problem));
        }

        return $entry;
    }
}
