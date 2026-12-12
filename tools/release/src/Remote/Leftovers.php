<?php

declare(strict_types=1);

namespace Release\Remote;

use Release\Core\Extractor;

/**
 * What interrupted operations leave behind, found and removed under the
 * deployment lock (so nothing is still writing them):
 *
 * - incoming/settings-*         a copy of the settings sent for install or
 *                               settings (it holds secrets)
 * - incoming/*.partial          an upload cut short
 * - incoming/backup-*           a backup's working folder (it may hold a
 *                               plaintext dump)
 * - incoming/.htaccess.composed the website rules being put together
 * - releases/.partial-*         a release being unpacked
 * - shared/backups/.partial-*   a backup set being sealed (encrypted, but
 *                               unfinished and of no use)
 *
 * The helper copies (incoming/helper-*) are left: one may be running.
 */
final class Leftovers
{
    private const array PATTERNS = [
        'incoming/settings-*',
        'incoming/*.partial',
        'incoming/backup-*',
        'incoming/.htaccess.composed',
        'releases/.partial-*',
        'shared/backups/.partial-*',
    ];

    /** @return list<string> their paths, relative to the private folder */
    public static function find(Target $target): array
    {
        $root = $target->layout->root;
        $found = [];

        foreach (self::PATTERNS as $pattern) {
            foreach (glob($root.'/'.$pattern, GLOB_NOSORT) ?: [] as $path) {
                $found[] = substr($path, strlen($root) + 1);
            }
        }

        $found = array_values(array_unique($found));
        sort($found);

        return $found;
    }

    /**
     * @param  list<string>  $keep  names in incoming/ that the running operation was sent
     * @return list<string> what was removed
     */
    public static function remove(Target $target, array $keep = []): array
    {
        $removed = [];

        foreach (self::find($target) as $relative) {
            if (in_array(substr($relative, strlen('incoming/')), $keep, true) && str_starts_with($relative, 'incoming/')) {
                continue;
            }

            $path = $target->layout->root.'/'.$relative;
            is_dir($path) && ! is_link($path) ? Extractor::remove($path) : @unlink($path);
            $removed[] = $relative;
        }

        return $removed;
    }
}
