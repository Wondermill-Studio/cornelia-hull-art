<?php

namespace App\Inquiries;

use App\Support\PersonName;

/**
 * A visitor's message as it is stored: plain text. Line endings become
 * "\n"; control characters (but not line breaks and tabs) and Unicode's
 * invisible direction controls are removed, so a message cannot disguise
 * what it says in the studio or in an email; more than one empty line
 * running becomes one; the ends are trimmed.
 *
 * Nothing is treated as markup, here or later: tags are kept as the
 * characters typed and escaped wherever the message is shown (React in the
 * studio, App\Notifications\MailText in the email).
 */
final class InquiryText
{
    public const NAME_MAX = 100;

    public const EMAIL_MAX = 254;

    public const MESSAGE_MAX = 3000;

    /** More web addresses than this in one message is refused. */
    public const LINKS_MAX = 2;

    public static function message(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);
        $text = (string) preg_replace('/[^\P{Cc}\n\t]+/u', '', $text);
        $text = (string) preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u', '', $text);
        $text = (string) preg_replace('/[ \t]+\n/', "\n", $text);
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    public static function name(string $name): string
    {
        return PersonName::normalize($name);
    }

    /**
     * Whether this is one email address in the plainest form: letters,
     * digits and the usual signs before one "@", then a host name with at
     * least one dot. On purpose narrower than the RFC, because the address
     * becomes the Reply-To of the email to the studio (D-153): no quoted
     * part, so no comma, semicolon, space, angle bracket or second "@"
     * anywhere; no address in square brackets; no host without a dot.
     *
     * ASCII only. An internationalised domain is accepted in the form it is
     * sent in over the network ("xn--…"), not in its own script; a name
     * before the "@" outside ASCII is refused.
     */
    public static function isPlainEmailAddress(string $address): bool
    {
        $label = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';

        return preg_match('/^[A-Za-z0-9!#$%&\'*+\/=?^_`{|}~-]+(?:\.[A-Za-z0-9!#$%&\'*+\/=?^_`{|}~-]+)*@'.$label.'(?:\.'.$label.')+$/D', $address) === 1;
    }

    public static function links(string $text): int
    {
        return (int) preg_match_all('~https?://|\bwww\.~i', $text);
    }
}
