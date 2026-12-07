<?php

namespace App\Support;

use App\Security\MailOnlyTo;
use Inertia\Inertia;

/**
 * What a signed-in person is told when she asks for an email that the list
 * of the only addresses the site may write to (App\Security\MailOnlyTo, for
 * a private staging site) will withhold: that it was not sent, and what was
 * done all the same. Never "sent".
 *
 * Asked before the email is handed over, not afterwards: the email may be
 * sent later by the queue, and the list reads the same either way. Without
 * a list nothing here says or changes anything.
 *
 * Only for a person who is signed in and who typed, or can already see, the
 * address. The signed-out screens (a forgotten password, a paused sign-in)
 * answer the same whether or not an address is known, and must not use this.
 */
final class MailNotSent
{
    /** Whether an email to this address alone would be withheld. */
    public static function to(string $address): bool
    {
        return ! app(MailOnlyTo::class)->allows($address);
    }

    public static function words(string $address): string
    {
        return __('This is a test site that only sends email to listed addresses, so the email to :email was not sent.', ['email' => $address]);
    }

    /**
     * If the email to this address is withheld, says so in place of the
     * screen's usual words, after what was done all the same ("The
     * invitation is in the list."). Returns whether it said so.
     */
    public static function say(string $address, string $done = ''): bool
    {
        if (! self::to($address)) {
            return false;
        }

        Inertia::flash('toast', [
            'type' => 'warning',
            'message' => trim($done.' '.self::words($address)),
        ]);

        return true;
    }
}
