<?php

declare(strict_types=1);

namespace Release\Artifact;

use JsonException;
use Release\Core\ArchiveError;
use Release\Core\Entry;
use Release\Core\Limits;
use Release\Core\Manifest;
use Release\Core\PathRules;
use Release\Core\TarReader;

/**
 * Checks a release archive without running anything in it.
 *
 * It reads every byte: the archive must be a valid release archive (see
 * TarReader), its first file the manifest, every other entry exactly as the
 * manifest lists it, the whole within this site's package policy, the
 * migrations and Composer lock as the manifest records them, and Composer's
 * record of installed packages free of development packages. An expected
 * SHA-256, when given, must match the file. Safe on an archive from
 * anywhere: nothing is unpacked to disk and no code in it is executed.
 */
final class Inspector
{
    private const int MAX_REPORTED = 20;

    private const string INSTALLED = 'vendor/composer/installed.json';

    public function __construct(
        private readonly PackagePolicy $policy = new PackagePolicy,
        private readonly Limits $limits = new Limits,
    ) {}

    public function inspect(string $archive, ?string $expectedSha256 = null): Inspection
    {
        if (! is_file($archive)) {
            return new Inspection(null, 0, null, [sprintf('%s is not a file.', PathRules::quote($archive))]);
        }

        $sha256 = (string) hash_file('sha256', $archive);
        $size = (int) filesize($archive);
        $problems = [];

        if ($expectedSha256 !== null && ! hash_equals(strtolower($expectedSha256), $sha256)) {
            $problems[] = 'The archive\'s SHA-256 is not the one expected: it is not the release you meant, or it was changed.';
        }

        $captured = [];
        $sink = function (Entry $entry) use (&$captured) {
            if ($entry->path === Manifest::FILE || $entry->path === self::INSTALLED) {
                if ($entry->size > $this->limits->maxManifestBytes) {
                    throw new ArchiveError(sprintf('%s is too large to read.', $entry->path));
                }

                $stream = fopen('php://temp', 'w+b');

                return $captured[$entry->path] = $stream === false ? null : $stream;
            }

            return null;
        };

        $actual = [];

        try {
            foreach ((new TarReader($archive, $this->limits))->entries($sink) as $index => $entry) {
                if ($index === 0 && $entry->path !== Manifest::FILE) {
                    throw new ArchiveError('The archive does not begin with its manifest.');
                }

                if ($index > 0) {
                    $actual[] = $entry;
                }
            }

            $manifest = Manifest::fromJson(self::contents($captured[Manifest::FILE] ?? null));
        } catch (ArchiveError $error) {
            return new Inspection($sha256, $size, null, [...$problems, $error->getMessage()]);
        }

        $problems = [
            ...$problems,
            ...$this->compare($manifest->entries, $actual),
            ...$this->policy->problems($actual),
            ...$this->checkRecords($manifest, $actual),
            ...$this->checkInstalled($captured[self::INSTALLED] ?? null),
        ];

        return new Inspection($sha256, $size, $manifest, $problems);
    }

    /**
     * @param  list<Entry>  $listed
     * @param  list<Entry>  $actual
     * @return list<string>
     */
    private function compare(array $listed, array $actual): array
    {
        $expected = [];

        foreach ($listed as $entry) {
            $expected[$entry->path] = $entry;
        }

        $found = [];
        $problems = [];

        foreach ($actual as $entry) {
            $found[$entry->path] = true;
            $want = $expected[$entry->path] ?? null;

            if ($want === null) {
                $problems[] = sprintf('%s is in the archive but not in its manifest.', $entry->path);
            } elseif ($want != $entry) {
                $problems[] = sprintf('%s differs from its manifest entry (type, mode, size or content).', $entry->path);
            }
        }

        foreach ($expected as $path => $entry) {
            if (! isset($found[$path])) {
                $problems[] = sprintf('%s is in the manifest but not in the archive.', $path);
            }
        }

        if (count($problems) > self::MAX_REPORTED) {
            $more = count($problems) - self::MAX_REPORTED;
            $problems = [...array_slice($problems, 0, self::MAX_REPORTED), sprintf('… and %d more differences from the manifest.', $more)];
        }

        return $problems;
    }

    /**
     * @param  list<Entry>  $actual
     * @return list<string>
     */
    private function checkRecords(Manifest $manifest, array $actual): array
    {
        $problems = [];

        if (Packager::migrations($actual) !== $manifest->migrations) {
            $problems[] = 'The manifest\'s list of migrations does not match the migrations in the archive.';
        }

        $lock = array_find($actual, fn (Entry $entry) => $entry->path === 'composer.lock');

        if ($lock !== null && ($manifest->locks['composer.lock'] ?? null) !== $lock->sha256) {
            $problems[] = 'The manifest\'s hash of composer.lock does not match the composer.lock in the archive.';
        }

        if ($manifest->ssr) {
            $problems[] = 'The manifest says the release carries server rendering, which is undecided (D-272).';
        }

        return $problems;
    }

    /**
     * @param  resource|null  $stream
     * @return list<string>
     */
    private function checkInstalled($stream): array
    {
        if ($stream === null) {
            return [];
        }

        try {
            $installed = json_decode(self::contents($stream), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [self::INSTALLED.' is not valid JSON.'];
        }

        if (! is_array($installed) || ($installed['dev'] ?? null) !== false) {
            return ['Composer installed the development packages: the release must be built with --no-dev.'];
        }

        if (($installed['dev-package-names'] ?? []) !== []) {
            return ['Composer lists development packages as installed.'];
        }

        return [];
    }

    /** @param resource|null $stream */
    private static function contents($stream): string
    {
        if ($stream === null) {
            throw new ArchiveError('The archive has no manifest.');
        }

        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return $contents === false ? '' : $contents;
    }
}
