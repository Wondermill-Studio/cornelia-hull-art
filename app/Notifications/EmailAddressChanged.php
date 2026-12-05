<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the OLD address once an email change is complete
 * (App\Actions\Account\EmailChange::confirm), so a change she did not make
 * does not go unnoticed. No link and no code.
 */
final class EmailAddressChanged extends Notification
{
    public function __construct(public readonly string $newEmail) {}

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
            ->subject(__('Your studio email address has changed'))
            ->line(MailText::line('The email address you sign in to the studio with is now :email. This address is no longer used for your account.', ['email' => $this->newEmail]))
            ->line(MailText::line('You have been signed out everywhere else, and your trusted devices have been forgotten.'))
            ->line(MailText::line('If this was not you, tell the owner of the site straight away.'));
    }
}
