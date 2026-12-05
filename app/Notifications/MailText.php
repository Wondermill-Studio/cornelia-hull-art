<?php

namespace App\Notifications;

use Illuminate\Support\HtmlString;

/**
 * A line of an email with values put into it safely.
 *
 * Laravel's mail lines are Markdown: a name such as
 * "Ada [Confirm your bank details](https://evil.example)" would become a
 * working link in an email the studio sends. Blade escapes HTML in a line,
 * but not Markdown. So every value put into a line (a name, an email
 * address, the site's name, a date) goes through escape(), which writes
 * HTML's special characters and Markdown's punctuation as numeric character
 * references. Markdown never reads a character reference as syntax, so the
 * value shows exactly as typed, in the HTML part and, once Laravel decodes
 * the references, in the plain-text part.
 *
 * The line's own wording (the translation string) is ours and is trusted.
 * Use line() for any line, greeting or subject-free text that takes values;
 * the subject is a plain header and is not Markdown.
 */
final class MailText
{
    /** HTML's special characters and every ASCII character Markdown reads. */
    private const SPECIAL = '/[&<>"\'\\\\`*_{}\[\]()#+\-.!|~:]/';

    /**
     * @param  array<string, string|int>  $replace
     */
    public static function line(string $key, array $replace = []): HtmlString
    {
        return new HtmlString((string) __($key, array_map(
            fn (string|int $value): string => self::escape((string) $value),
            $replace,
        )));
    }

    public static function escape(string $value): string
    {
        return (string) preg_replace_callback(
            self::SPECIAL,
            fn (array $match): string => '&#'.ord($match[0]).';',
            $value,
        );
    }
}
