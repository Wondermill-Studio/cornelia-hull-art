<?php

namespace App\Notifications\Shop;

use App\Notifications\MailText;
use App\Site\PublicCatalog;
use App\Support\SiteSettings;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * How a buyer or a person who asked for a piece can answer an email the
 * site sends them, read when the email is made. An email asks for a reply
 * only where a reply reaches someone who means to read it:
 *
 * - **By replying**, when the site has a contact email address: it is the
 *   email's Reply-To (OrderMail::repliesToTheStudio(),
 *   RequestMail::repliesToTheStudio()).
 * - **Through the Contact page**, when there is no contact address but the
 *   page is on the site: what is sent there waits in the studio's
 *   Messages. A reply would go to the address the site sends from, which
 *   nobody is meant to read.
 * - **Not from this email**, with neither: the email does not ask, or
 *   says what is true without asking.
 */
final class WritingBack
{
    /**
     * The sentence that says how to answer, or null when there is no way
     * and nothing else to say.
     *
     * @param  string  $byReply  Asks for a reply to this email.
     * @param  string  $byPage  Points to the Contact page, whose address is `:url`.
     * @param  string|null  $otherwise  Said when neither is there.
     */
    public static function line(string $byReply, string $byPage, ?string $otherwise = null): ?HtmlString
    {
        if (self::repliesAreRead()) {
            return MailText::line($byReply);
        }

        $page = self::contactPage();

        if ($page !== null) {
            return MailText::line($byPage, ['url' => $page]);
        }

        return $otherwise === null ? null : MailText::line($otherwise);
    }

    /** Whether a reply goes to the site's contact address. */
    public static function repliesAreRead(): bool
    {
        return trim((string) app(SiteSettings::class)->contactEmail()) !== '';
    }

    /**
     * The Contact page's full address while it is on the site, else null
     * (or when that cannot be read just now: an email is never held back
     * for it).
     */
    public static function contactPage(): ?string
    {
        try {
            return app(PublicCatalog::class)->page('contact') !== null ? route('contact') : null;
        } catch (Throwable) {
            return null;
        }
    }
}
