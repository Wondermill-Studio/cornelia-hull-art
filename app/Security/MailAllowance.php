<?php

namespace App\Security;

use App\Enums\ActivityAction;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Support\Facades\Cache;

/**
 * How many emails the site sends in a day, so that nobody outside the studio
 * can use up the mailbox's allowance (security review A6). The host's
 * mailbox is documented as allowing about 100 messages a day for the whole
 * site (not verified on the account); invitations, set-up links and, later,
 * replies to buyers must still go out.
 *
 * Emails someone outside the studio can cause, without being signed in:
 *
 * | Email                                   | Caused by                        | Per account, per day        |
 * | --------------------------------------- | -------------------------------- | --------------------------- |
 * | Password reset link                     | "Forgot your password?"          | PASSWORD_RESET_LINKS_PER_DAY |
 * | Signing in with your password is paused | twenty wrong passwords           | SIGN_IN_NOTICES_PER_DAY      |
 * | Signing in with a code is paused        | the password, then wrong codes   | SIGN_IN_NOTICES_PER_DAY      |
 * | A trusted device is no longer trusted   | wrong passwords from her device  | SIGN_IN_NOTICES_PER_DAY      |
 * | A new message from the Contact form     | a visitor sending the form       | (for the site) inquiryNoticesPerDay() |
 * | A new request (series or commission)    | a visitor sending a request form | the same count as the line above      |
 * | "Your request has arrived"              | the same, to the address typed   | (for the site) requestAcknowledgementsPerDay() |
 *
 * Each also takes one from the site's daily allowance for such emails
 * (config site.mail.outsider_daily_limit). Every other email (invitations,
 * set-up links, the notices of an email change) is sent by someone signed
 * in; it is never held back by that allowance but is counted in it
 * (sentByStudio), so the more the studio itself sends in a day, the fewer
 * emails outsiders can cause. Changing one's email address has its own
 * per-account allowance (EMAIL_CHANGES_PER_DAY), refused in words.
 *
 * When an allowance runs out, nothing a visitor sees changes (the answer to
 * "Forgot your password?" stays the same); the email is simply not sent,
 * and the activity log says so once, with no address. Days are counted from
 * the first email of the day, like the sign-in limits.
 */
final class MailAllowance
{
    public const WINDOW_SECONDS = 86400;

    public const PASSWORD_RESET_LINKS_PER_DAY = 5;

    public const SIGN_IN_NOTICES_PER_DAY = 1;

    public const EMAIL_CHANGES_PER_DAY = 5;

    public const DEFAULT_OUTSIDER_LIMIT = 40;

    public const DEFAULT_INQUIRY_NOTICES_PER_DAY = 20;

    private const INQUIRY_KEY = 'mail:inquiry-notices:site';

    private const ACKNOWLEDGEMENT_KEY = 'mail:request-acknowledgements:site';

    private const SITE_KEY = 'mail:site';

    public static function outsiderLimit(): int
    {
        return max(0, (int) config('site.mail.outsider_daily_limit', self::DEFAULT_OUTSIDER_LIMIT));
    }

    /**
     * Whether an email someone outside the studio caused may be sent to
     * $account. Takes one from her allowance for $kind, then one from the
     * site's; answers false, and notes it once, when either is used up. Held
     * back by the site's, it gives hers back: she has not been sent it.
     *
     * Never to an account that is turned off: whatever happens to it, it
     * cannot sign in, and nothing is taken from either allowance.
     *
     * @param  string  $what  The emails, for the log: "password reset emails".
     */
    public static function forOutsider(string $kind, User $account, int $perDay, string $what): bool
    {
        if ($account->isDisabled()) {
            return false;
        }

        $accountKey = self::accountKey($kind, $account);

        if (Allowance::take($accountKey, self::WINDOW_SECONDS) > $perDay) {
            if (Cache::add('mail-held-noted:'.$accountKey, true, max(1, Allowance::secondsLeft($accountKey)))) {
                ActivityRecorder::record(
                    ActivityAction::EmailsHeldBack,
                    $account,
                    sprintf('%s: no more %s for a day (%d a day)', $account->name, $what, $perDay),
                    null,
                );
            }

            return false;
        }

        if (Allowance::take(self::SITE_KEY, self::WINDOW_SECONDS) > self::outsiderLimit()) {
            Allowance::giveBack($accountKey);
            self::noteSiteHeld();

            return false;
        }

        return true;
    }

    /**
     * How many emails about new Contact-form messages go to the contact
     * address in a day. Kept below the site's allowance for outsiders, so
     * that a flood of messages cannot use up the emails a person needs to
     * get back into her account (a reset link, a pause notice).
     */
    public static function inquiryNoticesPerDay(): int
    {
        return max(0, (int) config('site.inquiries.notices_per_day', self::DEFAULT_INQUIRY_NOTICES_PER_DAY));
    }

    /**
     * Whether the contact address may be told by email of a new message
     * from the Contact form: an email a visitor causes, sent to the studio
     * itself, never to the visitor. Takes one from the day's allowance for
     * these notices, then one from the site's; answers false, and notes it
     * once, when either is used up. The message is stored either way.
     */
    public static function forInquiryNotice(): bool
    {
        $perDay = self::inquiryNoticesPerDay();

        if (Allowance::take(self::INQUIRY_KEY, self::WINDOW_SECONDS) > $perDay) {
            if (Cache::add('mail-held-noted:'.self::INQUIRY_KEY, true, max(1, Allowance::secondsLeft(self::INQUIRY_KEY)))) {
                ActivityRecorder::record(
                    ActivityAction::EmailsHeldBack,
                    null,
                    sprintf('No more emails about new messages from visitors for a day (%d a day). New messages are still listed in the studio', $perDay),
                    null,
                );
            }

            return false;
        }

        if (Allowance::take(self::SITE_KEY, self::WINDOW_SECONDS) > self::outsiderLimit()) {
            Allowance::giveBack(self::INQUIRY_KEY);
            self::noteSiteHeld();

            return false;
        }

        return true;
    }

    /** How many "your request has arrived" emails go to requesters in a day. */
    public static function requestAcknowledgementsPerDay(): int
    {
        return max(0, (int) config('shop.requests.acknowledgements_per_day', 20));
    }

    /**
     * Whether a visitor who sent a request (for a piece from a series, or
     * a commission) may be emailed that it arrived: an email a stranger
     * causes, to an address she typed, which need not be hers. Takes one
     * from the day's allowance for these, then one from the site's;
     * answers false, and notes it once, when either is used up. The
     * request is stored and listed either way, and the page she is shown
     * says the same.
     */
    public static function forRequestAcknowledgement(): bool
    {
        $perDay = self::requestAcknowledgementsPerDay();

        if (Allowance::take(self::ACKNOWLEDGEMENT_KEY, self::WINDOW_SECONDS) > $perDay) {
            if (Cache::add('mail-held-noted:'.self::ACKNOWLEDGEMENT_KEY, true, max(1, Allowance::secondsLeft(self::ACKNOWLEDGEMENT_KEY)))) {
                ActivityRecorder::record(
                    ActivityAction::EmailsHeldBack,
                    null,
                    sprintf('No more emails telling visitors that their request arrived for a day (%d a day). New requests are still listed in the studio', $perDay),
                    null,
                );
            }

            return false;
        }

        if (Allowance::take(self::SITE_KEY, self::WINDOW_SECONDS) > self::outsiderLimit()) {
            Allowance::giveBack(self::ACKNOWLEDGEMENT_KEY);
            self::noteSiteHeld();

            return false;
        }

        return true;
    }

    private static function noteSiteHeld(): void
    {
        if (Cache::add('mail-held-noted:'.self::SITE_KEY, true, max(1, Allowance::secondsLeft(self::SITE_KEY)))) {
            ActivityRecorder::record(
                ActivityAction::EmailsHeldBack,
                null,
                sprintf('Emails caused by people outside the studio are held back for a day: %d were sent', self::outsiderLimit()),
                null,
            );
        }
    }

    /**
     * A signed-in person's own request that sends email (changing her email
     * address): her own daily allowance; counted in the site's total, never
     * held back by it.
     */
    public static function forAccountHolder(string $kind, User $account, int $perDay, int $messages): bool
    {
        if (Allowance::take(self::accountKey($kind, $account), self::WINDOW_SECONDS) > $perDay) {
            return false;
        }

        self::sentByStudio($messages);

        return true;
    }

    public static function secondsUntilAccountHolderMayAgain(string $kind, User $account): int
    {
        return Allowance::secondsLeft(self::accountKey($kind, $account));
    }

    /**
     * Email the studio's own people send (an invitation, a set-up link):
     * always sent, and counted.
     */
    public static function sentByStudio(int $messages = 1): void
    {
        for ($i = 0; $i < $messages; $i++) {
            Allowance::take(self::SITE_KEY, self::WINDOW_SECONDS);
        }
    }

    /**
     * Emails counted today, from inside and outside the studio.
     */
    public static function sentToday(): int
    {
        return Allowance::count(self::SITE_KEY);
    }

    private static function accountKey(string $kind, User $account): string
    {
        return 'mail:'.$kind.':account:'.$account->getKey();
    }
}
