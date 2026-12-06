<?php

namespace App\Support;

/**
 * A person's name as it is stored: one line, as typed. Every run of white
 * space (line breaks, tabs, and Unicode's separators such as U+2028 and
 * U+2029 and the no-break space) becomes one space, and the ends are
 * trimmed. Names travel into emails (App\Notifications\MailText), where a
 * line break would start a heading, a paragraph or a code block.
 *
 * Unicode's invisible format characters are removed: the controls that
 * reverse the direction of text (U+202E), which can make a name read as
 * something else in an email or a list, and the zero-width ones (U+200B).
 *
 * Angle brackets are kept: "Ann <Smith" is a name as typed. A name is never
 * put into a page or an email as markup: MailText escapes every value it
 * puts into an email, and React escapes what the studio shows.
 *
 * The one rule for invitees' names (App\Actions\People\Invitations) and for
 * a person's own name (My account, studio:create-owner).
 */
final class PersonName
{
    /** White space and separators, Unicode's and ASCII's, and control characters. */
    public const WHITE_SPACE = '/[\s\p{Z}\p{Cc}]+/u';

    /** Invisible format characters: direction controls, zero-width characters. */
    public const FORMAT = '/\p{Cf}+/u';

    public static function normalize(string $name): string
    {
        return trim((string) preg_replace(self::WHITE_SPACE, ' ', (string) preg_replace(self::FORMAT, '', $name)));
    }
}
