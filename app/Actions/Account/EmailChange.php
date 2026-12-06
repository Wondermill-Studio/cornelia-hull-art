<?php

namespace App\Actions\Account;

use App\Actions\Fortify\CurrentSession;
use App\Actions\People\RevokeAccess;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Notifications\ConfirmNewEmailAddress;
use App\Notifications\EmailAddressChanged;
use App\Notifications\EmailChangeRequested;
use App\Security\MailAllowance;
use App\Support\ActivityRecorder;
use App\Support\ReadCommittedTransaction;
use App\Support\WaitInWords;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * Changing the email address a person signs in with, without ever locking
 * them out (the defect found in package 2: the old screen unverified the
 * address at once, and the studio requires a verified one).
 *
 * - request(): the new address is kept as pending. The current address stays
 *   in force, verified, for signing in and for password reset. A link is sent
 *   to the new address, and a notice to the current one. Asking again
 *   replaces the pending change: one at a time.
 * - confirm(): from the link, signed in as that person. Only then does the
 *   address change, already verified, since the link proved it receives mail.
 *   The address that resets the password has changed, so RevokeAccess ends
 *   every other session and trusted device, and the old address is told.
 * - cancel(): forgets the pending change; its link stops working.
 *
 * The link is a signed address (APP_KEY) that expires after LINK_MINUTES and
 * names the pending address by its hash, so cancelling or asking for another
 * address makes earlier links useless. Asking needs fresh authentication
 * (routes/studio.php).
 */
final class EmailChange
{
    public const LINK_MINUTES = 60;

    /**
     * @throws ValidationException after EMAIL_CHANGES_PER_DAY requests in a day
     */
    public function request(User $user, string $email): void
    {
        // Each request emails two addresses, one of them anyone's
        // (MailAllowance).
        if (! MailAllowance::forAccountHolder('email-change', $user, MailAllowance::EMAIL_CHANGES_PER_DAY, 2)) {
            throw ValidationException::withMessages([
                'email' => [__('You have asked to change your email address several times today, so no more links can be sent for now. Please try again in :wait.', [
                    'wait' => WaitInWords::until(now()->addSeconds(MailAllowance::secondsUntilAccountHolderMayAgain('email-change', $user))),
                ])],
            ]);
        }

        $user->forceFill([
            'pending_email' => $email,
            'pending_email_requested_at' => now(),
        ])->save();

        $url = URL::temporarySignedRoute('email-change.confirm', now()->addMinutes(self::LINK_MINUTES), [
            'id' => $user->getKey(),
            'hash' => self::hash($email),
        ]);

        Notification::route('mail', $email)->notify(new ConfirmNewEmailAddress($url, self::LINK_MINUTES));
        $user->notify(new EmailChangeRequested($email));

        ActivityRecorder::record(ActivityAction::EmailChangeRequested, $user, sprintf('%s: to %s', $user->name, $email), $user);
    }

    /**
     * @throws ValidationException if the link no longer matches a pending change, or the address was taken meanwhile
     */
    public function confirm(User $user, string $hash): string
    {
        [$from, $to] = ReadCommittedTransaction::run(function () use ($user, $hash): array {
            $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $pending = $fresh->pending_email;

            if ($pending === null || ! hash_equals(self::hash($pending), $hash)) {
                throw ValidationException::withMessages([
                    'email' => [__('This link no longer works. If you still want to change your email address, ask again under My account.')],
                ]);
            }

            if (User::query()->where('email', $pending)->whereKeyNot($fresh->getKey())->exists()) {
                throw ValidationException::withMessages([
                    'email' => [__('That email address is now used by someone else, so it was not changed.')],
                ]);
            }

            $from = $fresh->email;

            try {
                $fresh->forceFill([
                    'email' => $pending,
                    'email_verified_at' => now(),
                    'pending_email' => null,
                    'pending_email_requested_at' => null,
                ])->save();
            } catch (UniqueConstraintViolationException) {
                // Taken in the same instant by another account (an accepted
                // invitation, say): the same answer as a moment later.
                throw ValidationException::withMessages([
                    'email' => [__('That email address is now used by someone else, so it was not changed.')],
                ]);
            }

            ActivityRecorder::record(ActivityAction::EmailChanged, $fresh, sprintf('%s: from %s to %s', $fresh->name, $from, $pending), $fresh);

            // The address that resets the password has changed: every other
            // session and trusted device goes; this one stays.
            app(RevokeAccess::class)($fresh, RevocationReason::EmailChanged, CurrentSession::id(), $fresh);

            return [$from, $pending];
        });

        // The old address hears of it too, once it is done.
        MailAllowance::sentByStudio();
        Notification::route('mail', $from)->notify(new EmailAddressChanged($to));

        return $to;
    }

    public function cancel(User $user): void
    {
        $user->forceFill(['pending_email' => null, 'pending_email_requested_at' => null])->save();
    }

    public static function hash(string $email): string
    {
        return hash('sha256', $email);
    }
}
