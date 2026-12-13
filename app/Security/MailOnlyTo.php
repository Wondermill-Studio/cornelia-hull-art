<?php

namespace App\Security;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * A list of the only addresses the site may write to (config
 * site.mail.only_to, MAIL_ONLY_TO), for a private staging site that sends
 * real mail and must never write to a stranger. Unset or empty, it does
 * nothing and mail goes out as it always has.
 *
 * When it is set, every email of every mailer passes here just before it is
 * handed to the mail server (Illuminate\Mail\Mailer::shouldSendMessage, for
 * notifications and mailables, queued or not). Each recipient (To, Cc, Bcc)
 * that is not on the list is taken off the email; an email left with nobody
 * is not sent. The log says so each time, naming the kind of email and never
 * an address.
 *
 * The list is addresses separated by commas; capitals and spaces around an
 * address do not matter. It fails safe:
 *
 * - An entry that is not an address (a mistyped one, a list separated by
 *   semicolons) matches nobody, and the list is still on.
 * - A value with something in it but no address at all (only commas) is on
 *   and matches nobody: no email is sent.
 * - Only a value that is empty, or nothing but spaces, is off: that is what
 *   an empty setting looks like to a person, and what a line of spaces in
 *   .env already becomes before it gets here.
 *
 * The daily ceilings (MailAllowance) are counted where an email is asked
 * for, before it reaches here, and are left as they are: an email withheld
 * here has still been counted. So the list can only make the ceilings be
 * reached sooner, never later, and no limit depends on this class.
 */
final class MailOnlyTo
{
    /** The setting whose problems were last put in the log, so each is logged once. */
    private ?string $noted = null;

    /**
     * For Illuminate\Mail\Events\MessageSending: false stops the email;
     * null lets it go, with the strangers taken off.
     */
    public function handle(MessageSending $event): ?bool
    {
        if (! $this->isOn()) {
            return null;
        }

        $allowed = $this->allowed(self::setting());
        $message = $event->message;
        $kept = 0;
        $removed = 0;

        foreach (['To', 'Cc', 'Bcc'] as $header) {
            $addresses = match ($header) {
                'To' => $message->getTo(),
                'Cc' => $message->getCc(),
                'Bcc' => $message->getBcc(),
            };

            $listed = array_values(array_filter(
                $addresses,
                fn (Address $address): bool => isset($allowed[self::normalise($address->getAddress())]),
            ));

            $kept += count($listed);
            $removed += count($addresses) - count($listed);

            if (count($listed) === count($addresses)) {
                continue;
            }

            self::replace($message, $header, $listed);
        }

        if ($removed === 0 && $kept > 0) {
            return null;
        }

        Log::warning(
            $kept === 0
                ? 'An email was not sent: none of its recipients is on the list of addresses the site may write to (MAIL_ONLY_TO).'
                : 'An email was sent to fewer people: some of its recipients are not on the list of addresses the site may write to (MAIL_ONLY_TO).',
            ['email' => self::kind($event), 'recipients_removed' => $removed, 'recipients_kept' => $kept],
        );

        return $kept === 0 ? false : null;
    }

    /**
     * Whether there is a list at all. Says nothing of who is on it.
     */
    public function isOn(): bool
    {
        return trim(self::setting()) !== '';
    }

    /**
     * Whether an email to this address alone would be sent: always without
     * a list; with one, only if the address is on it. The same reading of
     * the list as handle(), so what a screen says beforehand is what the
     * mailer does afterwards, queued or not.
     */
    public function allows(string $address): bool
    {
        return ! $this->isOn()
            || isset($this->allowed(self::setting())[self::normalise($address)]);
    }

    private static function setting(): string
    {
        $setting = config('site.mail.only_to');

        return is_scalar($setting) ? (string) $setting : '';
    }

    /**
     * The addresses on the list, as keys, in lower case.
     *
     * @return array<string, true>
     */
    private function allowed(string $setting): array
    {
        $allowed = [];
        $malformed = 0;

        foreach (explode(',', $setting) as $entry) {
            $entry = self::normalise($entry);

            if ($entry === '') {
                continue;
            }

            if (filter_var($entry, FILTER_VALIDATE_EMAIL) === false) {
                $malformed++;

                continue;
            }

            $allowed[$entry] = true;
        }

        if (($malformed > 0 || $allowed === []) && $this->noted !== $setting) {
            $this->noted = $setting;

            // The entries themselves stay out of the log: a mistyped
            // address is still somebody's address.
            Log::warning(
                'The list of addresses the site may write to (MAIL_ONLY_TO) is not well formed. It stays on; an entry that is not an address matches nobody.',
                ['entries_not_addresses' => $malformed, 'addresses' => count($allowed)],
            );
        }

        return $allowed;
    }

    /**
     * @param  list<Address>  $addresses
     */
    private static function replace(Email $message, string $header, array $addresses): void
    {
        if ($addresses === []) {
            // An address header with nobody in it is not a valid header.
            $message->getHeaders()->remove($header);

            return;
        }

        match ($header) {
            'To' => $message->to(...$addresses),
            'Cc' => $message->cc(...$addresses),
            'Bcc' => $message->bcc(...$addresses),
            default => null,
        };
    }

    /**
     * What the email is, for the log: the class of the notification or
     * mailable, which holds nothing personal. Its subject is not used: a
     * subject may one day carry a name.
     */
    private static function kind(MessageSending $event): string
    {
        foreach (['__laravel_notification', '__laravel_mailable'] as $key) {
            $class = $event->data[$key] ?? null;

            if (is_string($class) && $class !== '') {
                return $class;
            }
        }

        return 'an email with no class';
    }

    private static function normalise(string $address): string
    {
        return mb_strtolower(trim($address));
    }
}
