<?php

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a person that an owner has reset their two-factor sign-in
 * (App\Actions\Account\ResetTwoFactor), with the set-up link she needs to
 * sign in again (App\Security\SetUpLinks). The link is in this email only.
 */
final class TwoFactorWasReset extends Notification
{
    public function __construct(
        public readonly string $link,
        private readonly CarbonInterface $expiresAt,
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
        return (new MailMessage)
            ->subject(__('Your studio sign-in has been reset'))
            ->greeting(MailText::greeting($notifiable))
            ->line(MailText::line('This email is from the studio of the :site website. The person who looks after the site has reset the second step of your sign-in. Your passkeys, authenticator app and recovery codes no longer work for the studio.', ['site' => MailText::site()]))
            ->line(MailText::line('Your password has not changed. To sign in again, open the link below on your own computer, then sign in with your email address and password. You will then be asked to set up a passkey or an authenticator app again.'))
            ->action(__('Set up my sign-in'), $this->link)
            ->line(MailText::line('The link works once, until :time.', ['time' => LinkExpiry::words($this->expiresAt)]))
            ->line(MailText::line('You have been signed out on every computer and phone, and your trusted devices have been forgotten.'))
            ->line(MailText::line('If you did not ask for this, tell the person who looks after the site straight away.'))
            ->salutation(MailText::signOff());
    }
}
