<?php

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a person, once, that too many wrong passwords or codes have paused
 * one way of signing in to her account (App\Security\SignInLimits). It
 * carries no link and no code.
 */
final class SignInPaused extends Notification
{
    /**
     * @param  'password'|'code'  $kind
     */
    public function __construct(
        public readonly string $kind,
        public readonly CarbonInterface $until,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $until = $this->until->format('j F Y \a\t g:i a');

        if ($this->kind === 'password') {
            return (new MailMessage)
                ->subject(__('Too many wrong passwords for your studio account'))
                ->line(MailText::line('Someone typed the wrong password for your studio account many times, so signing in with the password is paused until :until.', ['until' => $until]))
                ->line(MailText::line('You can still sign in with your passkey, or on a computer you have trusted.'))
                ->line(MailText::line('If this was not you, tell the owner of the site.'));
        }

        return (new MailMessage)
            ->subject(__('Too many wrong codes for your studio account'))
            ->line(MailText::line('Someone typed your password correctly, then many wrong codes, so signing in with a code is paused until :until.', ['until' => $until]))
            ->line(MailText::line('You can still sign in with your passkey. The owner of the site can also reset your two-factor sign-in.'))
            ->line(MailText::line('If this was not you, someone knows your password. Choose a new one with “Forgot your password?” on the sign-in page; that also ends the pause.'));
    }
}
