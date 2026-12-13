<?php

declare(strict_types=1);

namespace Release\Artifact;

use Release\Core\ArchiveError;
use Release\Core\Entry;
use Release\Core\Manifest;
use Release\Core\PathRules;
use Release\Core\TarWriter;

/**
 * Turns a prepared build folder into a release archive.
 *
 * It takes what the policy lists, in byte order of path, and refuses a
 * symbolic link or any special file it meets there instead of following or
 * skipping it. Files keep only their executable bit (0755 or 0644). The
 * archive is written beside its final name and renamed into place once
 * complete, with two companions: NAME.sha256, in the format sha256sum -c
 * reads, and NAME.manifest.json, a copy of the manifest inside.
 */
final class Packager
{
    public function __construct(private readonly PackagePolicy $policy = new PackagePolicy) {}

    /**
     * @param  array<string, string>  $builder
     * @param  array{php: string, extensions: list<string>}  $platform
     * @param  array<string, string>  $locks  lock files outside the release => SHA-256
     */
    public function package(
        string $root,
        string $outputDir,
        string $commit,
        int $commitTime,
        array $builder,
        array $platform,
        array $locks,
    ): Release {
        $entries = $this->collect($root);
        $problems = $this->policy->problems($entries);

        if ($problems !== []) {
            throw new ArchiveError("The build does not make a valid release:\n- ".implode("\n- ", $problems));
        }

        $composerLock = array_find($entries, fn (Entry $entry) => $entry->path === 'composer.lock');
        $locks = ['composer.lock' => (string) $composerLock?->sha256] + $locks;
        ksort($locks);

        $manifest = new Manifest($commit, $commitTime, $builder, $platform, $locks, false, self::migrations($entries), $entries);

        if (! is_dir($outputDir) && ! @mkdir($outputDir, 0755, true)) {
            throw new ArchiveError(sprintf('Cannot create %s.', PathRules::quote($outputDir)));
        }

        $name = 'cornelia-hull-art-'.$manifest->releaseName();
        $archive = $outputDir.'/'.$name.'.tar.gz';

        if (file_exists($archive)) {
            throw new ArchiveError(sprintf('%s already exists; remove it to build that commit again.', PathRules::quote($archive)));
        }

        $partial = $archive.'.partial';
        @unlink($partial);

        try {
            $writer = new TarWriter($partial, $commitTime);
            $writer->addContents(Manifest::FILE, $manifest->toJson());

            foreach ($entries as $entry) {
                if ($entry->isDir()) {
                    $writer->addDirectory($entry->path);
                } else {
                    $writer->addFile($entry->path, $root.'/'.$entry->path, $entry->mode);
                }
            }

            $sha256 = $writer->close();
            $this->assertUnchanged($root, $entries);
        } catch (ArchiveError $error) {
            @unlink($partial);

            throw $error;
        }

        if (! rename($partial, $archive)) {
            throw new ArchiveError(sprintf('Cannot move the archive into place at %s.', PathRules::quote($archive)));
        }

        file_put_contents($archive.'.sha256', $sha256.'  '.basename($archive)."\n");
        file_put_contents($outputDir.'/'.$name.'.manifest.json', $manifest->toJson());

        return new Release($archive, $sha256, (int) filesize($archive), $manifest);
    }

    /** @return list<Entry> */
    public function collect(string $root): array
    {
        $entries = [];

        foreach ([...PackagePolicy::FILES, ...PackagePolicy::TREES] as $path) {
            if (file_exists($root.'/'.$path) || is_link($root.'/'.$path)) {
                $this->walk($root, $path, $entries);
            }
        }

        foreach (PackagePolicy::TREES as $tree) {
            for ($parent = PathRules::parent($tree); $parent !== ''; $parent = PathRules::parent($parent)) {
                $entries[$parent] ??= Entry::dir($parent);
            }
        }

        ksort($entries, SORT_STRING);

        return array_values($entries);
    }

    /** @param array<string, Entry> $entries */
    private function walk(string $root, string $path, array &$entries): void
    {
        if ($this->policy->excluded($path) !== null) {
            return;
        }

        PathRules::assertSafe($path);
        $full = $root.'/'.$path;

        if (is_link($full)) {
            throw new ArchiveError(sprintf('%s is a symbolic link; a release holds none.', PathRules::quote($path)));
        }

        if (is_dir($full)) {
            $entries[$path] = Entry::dir($path);
            $names = scandir($full);

            if ($names === false) {
                throw new ArchiveError(sprintf('Cannot read the folder %s.', PathRules::quote($path)));
            }

            foreach ($names as $name) {
                if ($name !== '.' && $name !== '..') {
                    $this->walk($root, $path.'/'.$name, $entries);
                }
            }

            return;
        }

        if (! is_file($full)) {
            throw new ArchiveError(sprintf('%s is neither a file nor a folder.', PathRules::quote($path)));
        }

        $sha256 = hash_file('sha256', $full);
        $size = filesize($full);
        $perms = fileperms($full);

        if ($sha256 === false || $size === false || $perms === false) {
            throw new ArchiveError(sprintf('Cannot read %s.', PathRules::quote($path)));
        }

        $entries[$path] = Entry::file($path, ($perms & 0100) !== 0 ? 0755 : 0644, $size, $sha256);
    }

    /**
     * The archive's bytes were read after its manifest was written; any file
     * that changed in between would make the two disagree.
     *
     * @param  list<Entry>  $entries
     */
    private function assertUnchanged(string $root, array $entries): void
    {
        foreach ($entries as $entry) {
            if (! $entry->isDir() && hash_file('sha256', $root.'/'.$entry->path) !== $entry->sha256) {
                throw new ArchiveError(sprintf('%s changed while the release was being written.', PathRules::quote($entry->path)));
            }
        }
    }

    /**
     * @param  list<Entry>  $entries
     * @return list<array{path: string, sha256: string}>
     */
    public static function migrations(array $entries): array
    {
        $migrations = [];

        foreach ($entries as $entry) {
            if (! $entry->isDir() && PathRules::parent($entry->path) === 'database/migrations' && str_ends_with($entry->path, '.php')) {
                $migrations[] = ['path' => $entry->path, 'sha256' => (string) $entry->sha256];
            }
        }

        return $migrations;
    }
}
