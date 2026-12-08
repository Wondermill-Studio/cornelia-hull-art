<?php

namespace App\Security;

use Illuminate\Support\Str;

/**
 * The secret in an emailed link: an invitation (App\Actions\People\InvitePerson)
 * or a set-up link (App\Security\SetUpLinks). One mechanism for both.
 *
 * - 64 characters from A-Z, a-z and 0-9, from Str::random(), which draws on
 *   random_bytes(): about 381 bits, more than the 256 the plan asks for.
 * - Only its SHA-256 is stored, and rows are found by that hash with an
 *   indexed lookup. As for trusted devices (App\Security\TrustedDevices), a
 *   token this long cannot be guessed, so a slow hash would add only cost,
 *   and comparing hashes in the database leaks nothing usable about a token.
 * - Anything that is not exactly this shape is refused before any lookup.
 * - The token is never written to the database, the activity log, a log
 *   file or a page's props. The address with the token is opened once and
 *   at once redirected to an address without it (see the controllers), and
 *   the session keeps only the hash.
 */
final class LinkToken
{
    public const LENGTH = 64;

    private const PATTERN = '/\A[A-Za-z0-9]{64}\z/';

    public static function generate(): string
    {
        return Str::random(self::LENGTH);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The hash of a value that has the shape of a token, or null.
     */
    public static function hashIfWellFormed(mixed $token): ?string
    {
        return is_string($token) && preg_match(self::PATTERN, $token) === 1 ? self::hash($token) : null;
    }
}
