<?php

namespace App\Photos;

use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;
use Throwable;

/**
 * The one check that the photo disks are kept apart (D-039, D-076), made
 * before anything of the pipeline deletes a file, and at every start of the
 * application outside local development and the tests
 * (App\Support\SecurityConfiguration).
 *
 * The roots of the originals, derivatives, temp and public disks, and the
 * public photo folder (`photos.public_directory` on the public disk), are
 * compared by their real paths, links resolved: none may be, contain, or lie
 * inside another. (The public disk contains its photo folder, by design;
 * that pair alone is not compared.) The photo folder must be a plain
 * relative folder name: not empty, not `.` or `..`, not absolute, with no
 * `.` or `..` part. Every disk must be a local disk.
 *
 * One wrong PHOTOS_*_ROOT would otherwise put sources where photos:reconcile
 * or a withdrawal deletes folders, and an empty photo folder would hand the
 * whole public disk to them. Messages name the settings, never the paths.
 */
final class PhotoDisks
{
    private const KINDS = ['originals', 'derivatives', 'temp', 'public'];

    /**
     * @throws RuntimeException
     */
    public static function assertSeparate(): void
    {
        $problems = self::problems();

        if ($problems !== []) {
            throw new RuntimeException('The photo disks are not kept apart, so nothing was deleted. '.implode(' ', $problems));
        }
    }

    /**
     * @return list<string>
     */
    public static function problems(): array
    {
        $problems = [];
        $directory = config('photos.public_directory');

        if (! self::isPlainFolder($directory)) {
            $problems[] = 'photos.public_directory must be a folder name on the public disk: not empty, not "." or "..", not absolute, with no "." or ".." part.';
        }

        /** @var array<string, string> $roots */
        $roots = [];

        foreach (self::KINDS as $kind) {
            $disk = (string) config("photos.disks.{$kind}");
            $root = self::localRoot($disk);

            if ($root === null) {
                $problems[] = "photos.disks.{$kind} must name a local disk.";

                continue;
            }

            $roots[$kind] = $root;
        }

        if (isset($roots['public']) && is_string($directory) && self::isPlainFolder($directory)) {
            $roots['photo folder'] = self::real($roots['public'].'/'.trim($directory, '/'));
        }

        $names = array_keys($roots);

        foreach ($names as $i => $a) {
            foreach (array_slice($names, $i + 1) as $b) {
                if (($a === 'public' && $b === 'photo folder') || ($a === 'photo folder' && $b === 'public')) {
                    continue;
                }

                if (self::within($roots[$a], $roots[$b]) || self::within($roots[$b], $roots[$a])) {
                    $problems[] = sprintf('The %s and the %s overlap: one is, contains, or lies inside the other.', self::describe($a), self::describe($b));
                }
            }
        }

        return $problems;
    }

    /**
     * Whether $path is $root or lies inside it. Both are real paths.
     */
    public static function within(string $path, string $root): bool
    {
        $root = rtrim($root, '/').'/';

        return str_starts_with(rtrim($path, '/').'/', $root);
    }

    /**
     * The real path of a path that may not exist yet: the nearest existing
     * ancestor resolved, links and all, with the rest appended. `.` and `..`
     * are resolved as they would be.
     */
    public static function real(string $path): string
    {
        if (! str_starts_with($path, '/')) {
            $path = (getcwd() ?: '').'/'.$path;
        }

        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        $missing = [];

        while ($parts !== []) {
            $resolved = realpath('/'.implode('/', $parts));

            if ($resolved !== false) {
                return self::join(rtrim($resolved, '/'), array_reverse($missing));
            }

            $missing[] = (string) array_pop($parts);
        }

        return self::join('', array_reverse($missing));
    }

    /**
     * @param  list<string>  $parts
     */
    private static function join(string $base, array $parts): string
    {
        $path = $base.($parts === [] ? '' : '/'.implode('/', $parts));

        return $path === '' ? '/' : $path;
    }

    private static function isPlainFolder(mixed $directory): bool
    {
        if (! is_string($directory) || $directory === '' || str_starts_with($directory, '/')
            || str_contains($directory, '\\') || str_contains($directory, "\0") || preg_match('/^[A-Za-z]:/', $directory) === 1) {
            return false;
        }

        $trimmed = trim($directory, '/');

        if ($trimmed === '') {
            return false;
        }

        foreach (explode('/', $trimmed) as $part) {
            if (in_array($part, ['', '.', '..'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The real path of a local disk's root, or null for any other disk.
     */
    private static function localRoot(string $disk): ?string
    {
        try {
            $filesystem = Storage::disk($disk);
        } catch (Throwable) {
            return null;
        }

        if (! $filesystem->getAdapter() instanceof LocalFilesystemAdapter) {
            return null;
        }

        return self::real($filesystem->path(''));
    }

    private static function describe(string $kind): string
    {
        return match ($kind) {
            'photo folder' => 'public photo folder (photos.public_directory)',
            default => "{$kind} disk (photos.disks.{$kind})",
        };
    }
}
