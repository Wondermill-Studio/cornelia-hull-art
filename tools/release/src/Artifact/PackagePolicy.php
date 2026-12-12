<?php

declare(strict_types=1);

namespace Release\Artifact;

use Release\Core\Entry;

/**
 * What a release of this site holds: an explicit list, not "everything
 * but". Specific to this application.
 *
 * A release carries the code, the production Composer packages, the built
 * assets, the migrations and the seeders that set up a new site's roles,
 * categories, subjects and pages. It never carries an environment file,
 * cached configuration, storage, uploads, source maps, the Vite dev
 * server's marker, the server-rendering bundle (undecided, D-272), tests
 * or development packages. Each target keeps its own configuration,
 * storage and media outside the release.
 */
final class PackagePolicy
{
    /** Files at the top of a release. */
    public const array FILES = ['artisan', 'composer.json', 'composer.lock', 'database/migration-reviews.json'];

    /** Folders a release holds whole, less what excluded() removes. */
    public const array TREES = [
        'app',
        'bootstrap',
        'config',
        'database/migrations',
        'database/seeders',
        'lang',
        'public',
        'resources/views',
        'routes',
        'vendor',
    ];

    /**
     * PHP extensions the site uses that no Composer package declares: photo
     * conversion (imagick), photo orientation (exif), formatting (intl) and
     * MariaDB (pdo_mysql). Each manifest lists them with the declared ones,
     * for the target's platform check (hosting-verification.md, row 3).
     */
    public const array EXTENSIONS = ['ext-exif', 'ext-imagick', 'ext-intl', 'ext-pdo_mysql'];

    /** What a release cannot run without. */
    public const array REQUIRED = [
        'artisan',
        'composer.lock',
        'bootstrap/app.php',
        'bootstrap/providers.php',
        'bootstrap/cache',
        'bootstrap/cache/packages.php',
        'bootstrap/cache/services.php',
        'public/index.php',
        'public/.htaccess',
        'public/build/manifest.json',
        'vendor/autoload.php',
        'vendor/composer/installed.json',
    ];

    /** The framework caches built at package time; they hold no configuration. */
    private const array PACKAGED_CACHES = ['bootstrap/cache/packages.php', 'bootstrap/cache/services.php', 'bootstrap/cache/.gitignore'];

    /** Folders that only lead to a tree. */
    private const array LEADING = ['database', 'resources'];

    /** Why a path is never part of a release, or null. */
    public function excluded(string $path): ?string
    {
        $segments = explode('/', $path);
        $name = end($segments);

        return match (true) {
            array_any($segments, fn (string $segment) => $segment === '.env' || str_starts_with($segment, '.env.')) => 'an environment file',
            in_array('.git', $segments, true) => 'version control data',
            in_array('node_modules', $segments, true) => 'Node packages',
            str_ends_with($name, '.map') => 'a source map',
            $name === '.DS_Store', str_starts_with($name, '.phpunit') => 'a development file',
            $path === 'public/hot' => 'the Vite dev server\'s marker',
            $path === 'public/storage' => 'the public storage link, made on each target',
            $path === 'public/fonts-manifest.dev.json' => 'the development font list',
            $path === 'vendor/bin' || str_starts_with($path, 'vendor/bin/') => 'Composer\'s command proxies, which the site does not run',
            $path === 'bootstrap/ssr' || str_starts_with($path, 'bootstrap/ssr/') => 'the server-rendering bundle, undecided (D-272)',
            str_starts_with($path, 'bootstrap/cache/') && ! in_array($path, self::PACKAGED_CACHES, true) => 'a framework cache built on the target',
            default => null,
        };
    }

    /** Whether a path lies in what a release holds (before exclusions). */
    public function inScope(string $path): bool
    {
        if (in_array($path, self::FILES, true) || in_array($path, self::LEADING, true)) {
            return true;
        }

        return array_any(self::TREES, fn (string $tree) => $path === $tree || str_starts_with($path, $tree.'/'));
    }

    /**
     * Everything wrong with a release's entries under this policy.
     *
     * @param  list<Entry>  $entries
     * @return list<string>
     */
    public function problems(array $entries): array
    {
        $problems = [];
        $types = [];

        foreach ($entries as $entry) {
            $types[$entry->path] = $entry->type;

            if (! $this->inScope($entry->path)) {
                $problems[] = sprintf('%s is outside what a release holds.', $entry->path);
            } elseif (($reason = $this->excluded($entry->path)) !== null) {
                $problems[] = sprintf('%s is %s, which a release never holds.', $entry->path, $reason);
            }
        }

        foreach (self::REQUIRED as $path) {
            if (! isset($types[$path])) {
                $problems[] = sprintf('%s is missing.', $path);
            }
        }

        return $problems;
    }
}
