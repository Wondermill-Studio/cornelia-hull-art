<?php

declare(strict_types=1);

namespace Release\Core;

use JsonException;

/**
 * What a release archive says about itself: the first file in it.
 *
 * It names the exact commit, the tools it was built with, the platform it
 * needs, the hashes of the lock files, the migrations it carries with
 * their hashes, and every other entry of the archive with its mode, size
 * and SHA-256. It holds no wall-clock time, so the same commit built with
 * the same tools gives the same manifest. Reading one is strict: unknown
 * or missing fields are refused.
 */
final readonly class Manifest
{
    public const string FILE = 'release-manifest.json';

    public const string FORMAT = 'cornelia-hull-art-release';

    public const int VERSION = 1;

    /**
     * @param  array<string, string>  $builder  tool => version
     * @param  array{php: string, extensions: list<string>}  $platform
     * @param  array<string, string>  $locks  lock file => SHA-256
     * @param  list<array{path: string, sha256: string}>  $migrations
     * @param  list<Entry>  $entries  every entry but the manifest, in archive order
     */
    public function __construct(
        public string $commit,
        public int $commitTime,
        public array $builder,
        public array $platform,
        public array $locks,
        public bool $ssr,
        public array $migrations,
        public array $entries,
    ) {
        if (preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $commit) !== 1) {
            throw new ArchiveError('The manifest\'s commit is not a full commit id.');
        }

        if ($commitTime <= 0) {
            throw new ArchiveError('The manifest\'s commit time is not a time.');
        }

        foreach ($locks as $sha256) {
            self::assertDigest($sha256, 'lock file');
        }

        foreach ($migrations as $migration) {
            PathRules::assertSafe($migration['path']);
            self::assertDigest($migration['sha256'], 'migration');
        }

        $paths = [];

        foreach ($entries as $entry) {
            $problem = $entry->problem() ?? ($entry->isDir() || $entry->sha256 !== null ? null : 'it has no digest');

            if ($problem !== null) {
                throw new ArchiveError(sprintf('The manifest entry %s is refused: %s.', PathRules::quote($entry->path), $problem));
            }

            if ($entry->path === self::FILE || isset($paths[$entry->path])) {
                throw new ArchiveError(sprintf('The manifest lists %s twice.', PathRules::quote($entry->path)));
            }

            $paths[$entry->path] = true;
        }
    }

    /** A readable, sortable name for the release: commit time (UTC) and short commit. */
    public function releaseName(): string
    {
        return gmdate('Ymd\THis\Z', $this->commitTime).'-'.substr($this->commit, 0, 12);
    }

    public function fileCount(): int
    {
        return count(array_filter($this->entries, fn (Entry $entry) => ! $entry->isDir()));
    }

    public function byteCount(): int
    {
        return array_sum(array_map(fn (Entry $entry) => $entry->size, $this->entries));
    }

    public function entry(string $path): ?Entry
    {
        foreach ($this->entries as $entry) {
            if ($entry->path === $path) {
                return $entry;
            }
        }

        return null;
    }

    public function toJson(): string
    {
        return json_encode([
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'release' => $this->releaseName(),
            'commit' => $this->commit,
            'commit_time' => gmdate('Y-m-d\TH:i:s\Z', $this->commitTime),
            'builder' => $this->builder,
            'platform' => $this->platform,
            'locks' => $this->locks,
            'ssr' => $this->ssr,
            'migrations' => $this->migrations,
            'totals' => ['files' => $this->fileCount(), 'bytes' => $this->byteCount()],
            'entries' => array_map(fn (Entry $entry) => $entry->toArray(), $this->entries),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ArchiveError('The manifest is not valid JSON.');
        }

        if (! is_array($data)) {
            throw new ArchiveError('The manifest is not a JSON object.');
        }

        $keys = array_keys($data);
        $expected = ['format', 'version', 'release', 'commit', 'commit_time', 'builder', 'platform', 'locks', 'ssr', 'migrations', 'totals', 'entries'];

        if ($keys !== $expected) {
            throw new ArchiveError('The manifest\'s fields are not the ones expected: '.implode(', ', array_map('strval', $keys)).'.');
        }

        if ($data['format'] !== self::FORMAT || $data['version'] !== self::VERSION) {
            throw new ArchiveError('The manifest is not a version '.self::VERSION.' '.self::FORMAT.' manifest.');
        }

        $commitTime = is_string($data['commit_time']) ? strtotime($data['commit_time']) : false;

        if ($commitTime === false || ! is_string($data['commit']) || ! is_bool($data['ssr'])) {
            throw new ArchiveError('The manifest\'s commit, commit time or server-rendering flag is malformed.');
        }

        if (! is_array($data['entries']) || ! array_is_list($data['entries'])) {
            throw new ArchiveError('The manifest\'s entries are not a list.');
        }

        $entries = [];

        foreach ($data['entries'] as $entry) {
            if (! is_array($entry)) {
                throw new ArchiveError('A manifest entry is not an object.');
            }

            $entries[] = Entry::fromArray($entry);
        }

        $manifest = new self(
            $data['commit'],
            $commitTime,
            self::strings($data['builder'], 'builder'),
            self::platform($data['platform']),
            self::strings($data['locks'], 'locks'),
            $data['ssr'],
            self::migrations($data['migrations']),
            $entries,
        );

        if ($data['release'] !== $manifest->releaseName()) {
            throw new ArchiveError('The manifest\'s release name does not match its commit and time.');
        }

        if ($data['totals'] !== ['files' => $manifest->fileCount(), 'bytes' => $manifest->byteCount()]) {
            throw new ArchiveError('The manifest\'s totals do not match its entries.');
        }

        return $manifest;
    }

    /** @return array<string, string> */
    private static function strings(mixed $value, string $what): array
    {
        if (! is_array($value) || array_is_list($value) && $value !== []) {
            throw new ArchiveError('The manifest\'s '.$what.' is not an object.');
        }

        $strings = [];

        foreach ($value as $key => $item) {
            if (! is_string($key) || ! is_string($item)) {
                throw new ArchiveError('The manifest\'s '.$what.' holds something other than text.');
            }

            $strings[$key] = $item;
        }

        return $strings;
    }

    /** @return array{php: string, extensions: list<string>} */
    private static function platform(mixed $value): array
    {
        if (! is_array($value) || array_keys($value) !== ['php', 'extensions'] || ! is_string($value['php'])
            || ! is_array($value['extensions']) || ! array_is_list($value['extensions'])) {
            throw new ArchiveError('The manifest\'s platform is malformed.');
        }

        $extensions = [];

        foreach ($value['extensions'] as $extension) {
            if (! is_string($extension)) {
                throw new ArchiveError('The manifest\'s platform extensions are malformed.');
            }

            $extensions[] = $extension;
        }

        return ['php' => $value['php'], 'extensions' => $extensions];
    }

    /** @return list<array{path: string, sha256: string}> */
    private static function migrations(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ArchiveError('The manifest\'s migrations are not a list.');
        }

        $migrations = [];

        foreach ($value as $migration) {
            if (! is_array($migration) || array_keys($migration) !== ['path', 'sha256']
                || ! is_string($migration['path']) || ! is_string($migration['sha256'])) {
                throw new ArchiveError('A migration in the manifest is malformed.');
            }

            $migrations[] = ['path' => $migration['path'], 'sha256' => $migration['sha256']];
        }

        return $migrations;
    }

    private static function assertDigest(string $sha256, string $what): void
    {
        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            throw new ArchiveError('A '.$what.' digest in the manifest is not a SHA-256.');
        }
    }
}
