<?php

namespace App\Notifications;

use App\Models\User;
use App\Support\PersonName;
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
 * the references, in the plain-text part. Before that, every run of white
 * space in the value (line breaks, tabs, Unicode's separators such as
 * U+2028) becomes one space: a line break, or spaces at the start of a
 * line, are Markdown's block structure (a heading, a code block, a new
 * paragraph), which no escaping of characters would undo.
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

    /**
     * "Hello Cornelia," when the email goes to a person with a name; "Hello,"
     * when it goes only to an address (a new address, an invitation's).
     */
    public static function greeting(object $notifiable, ?string $name = null): HtmlString
    {
        $name ??= $notifiable instanceof User ? $notifiable->name : null;

        return $name === null || trim($name) === ''
            ? new HtmlString((string) __('Hello,'))
            : self::line('Hello :name,', ['name' => $name]);
    }

    /**
     * The sign-off of every studio email, in place of Laravel's "Regards,"
     * and the site's name, which reads as if Cornelia Hull wrote it herself.
     */
    public static function signOff(): HtmlString
    {
        return self::line('Sent by the :site website', ['site' => self::site()]);
    }

    public static function site(): string
    {
        return (string) config('app.name');
    }

    public static function escape(string $value): string
    {
        return (string) preg_replace_callback(
            self::SPECIAL,
            fn (array $match): string => '&#'.ord($match[0]).';',
            (string) preg_replace(PersonName::WHITE_SPACE, ' ', $value),
        );
    }
}
