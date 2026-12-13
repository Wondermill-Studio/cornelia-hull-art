<?php

declare(strict_types=1);

namespace Release\Core;

/**
 * What a path inside a release may look like.
 *
 * Every path is relative, uses forward slashes, and has no empty, "." or
 * ".." segment, so that extracting it can never reach outside the folder
 * it is extracted into. Control characters, backslashes and invalid UTF-8
 * are refused as well, so a path prints and compares the same everywhere.
 */
final class PathRules
{
    /** The longest path a ustar header can hold (prefix, slash, name). */
    public const MAX_LENGTH = 255;

    public static function assertSafe(string $path): void
    {
        $problem = self::problem($path);

        if ($problem !== null) {
            throw new ArchiveError(sprintf('Refused the path %s: %s.', self::quote($path), $problem));
        }
    }

    public static function problem(string $path): ?string
    {
        if ($path === '') {
            return 'it is empty';
        }

        if (strlen($path) > self::MAX_LENGTH) {
            return 'it is longer than '.self::MAX_LENGTH.' bytes';
        }

        if (! mb_check_encoding($path, 'UTF-8')) {
            return 'it is not valid UTF-8';
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return 'it contains a control character';
        }

        if (str_contains($path, '\\')) {
            return 'it contains a backslash';
        }

        if ($path[0] === '/') {
            return 'it is absolute';
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '') {
                return 'it has an empty segment';
            }

            if ($segment === '.' || $segment === '..') {
                return 'it has a "'.$segment.'" segment';
            }
        }

        return null;
    }

    /** The folder a path sits in, or '' for a path at the top. */
    public static function parent(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? '' : substr($path, 0, $slash);
    }

    /** A path made printable for a message, whatever it contains. */
    public static function quote(string $path): string
    {
        return json_encode($path, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '"?"';
    }
}
