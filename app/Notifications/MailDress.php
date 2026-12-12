<?php

namespace App\Notifications;

use App\Support\SiteSettings;
use Throwable;

/**
 * How the site's emails are dressed: their colours, and the few words at
 * the foot of each.
 *
 * **Email lives outside the token system.** A page takes its colours from
 * a theme's CSS variables; a mail program reads no variables, and Laravel
 * writes each rule into the element's own style attribute before sending.
 * So the colours are written here, once, as plain values, and the mail
 * stylesheet (resources/views/vendor/mail/html/themes/studio.blade.php)
 * uses these names and writes no colour of its own.
 *
 * They are the default theme's (config('site.default_theme'), Morning
 * Mist & Spruce: resources/css/themes/morning-mist.css), whatever look a
 * visitor has chosen on the site: an email is read long after, somewhere
 * else. They must be kept in step with that stylesheet by hand; TOKENS
 * says which token each was taken from, and a test compares the two
 * (tests/Feature/Mail/MailDressTest.php), so a change to the theme that
 * is not made here fails there.
 */
final class MailDress
{
    /** The page round the letter: `--background`. */
    public const PAPER = '#e6eae7';

    /** The letter itself: `--card`. */
    public const CARD = '#f5f6f3';

    /** Words: `--foreground`. */
    public const INK = '#1b2523';

    /** The foot's quieter words: `--muted-foreground`. */
    public const QUIET_INK = '#465754';

    /** The letter's edge and its rules: `--border`. */
    public const LINE = '#c6d1cc';

    /** The button: `--primary`. */
    public const BUTTON = '#223531';

    /** The button's words: `--primary-foreground`. */
    public const BUTTON_INK = '#f3f5f3';

    /** A link in the words: `--link`. */
    public const LINK = '#24544e';

    /**
     * The token each colour was taken from.
     *
     * @var array<string, string>
     */
    public const TOKENS = [
        '--background' => self::PAPER,
        '--card' => self::CARD,
        '--foreground' => self::INK,
        '--muted-foreground' => self::QUIET_INK,
        '--border' => self::LINE,
        '--primary' => self::BUTTON,
        '--primary-foreground' => self::BUTTON_INK,
        '--link' => self::LINK,
    ];

    /** Her name, at the head and the foot of every email. */
    public static function name(): string
    {
        return MailText::site();
    }

    /** The site's address, to follow. */
    public static function siteUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /** The same without "https://", to read. */
    public static function siteAddress(): string
    {
        return (string) preg_replace('#^https?://#i', '', self::siteUrl());
    }

    /**
     * The site's contact address, or null when it has none (or it cannot
     * be read just now: the foot of an email is never a reason not to
     * send it).
     */
    public static function contact(): ?string
    {
        try {
            $contact = trim((string) app(SiteSettings::class)->contactEmail());
        } catch (Throwable) {
            return null;
        }

        return $contact === '' ? null : $contact;
    }
}
