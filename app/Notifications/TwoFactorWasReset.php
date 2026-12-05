<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a person that an owner has reset their two-factor sign-in
 * (App\Actions\Account\ResetTwoFactor). It carries no link and no code.
 */
final class TwoFactorWasReset extends Notification
{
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
            ->line(__('The owner of the site has reset the second step of your sign-in to the studio.'))
            ->line(__('Your password has not changed. Next time you sign in, you will be asked to set up a passkey or an authenticator app again.'))
            ->line(__('You have been signed out everywhere, and your trusted devices have been forgotten.'))
            ->line(__('If you did not ask for this, tell the owner of the site straight away.'));
    }
}
