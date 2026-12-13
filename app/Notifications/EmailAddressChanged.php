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
            ->greeting(MailText::greeting($notifiable))
            ->line(MailText::line('This email is from the studio of the :site website. You now sign in to the studio with :email. This address is no longer used for your account.', ['site' => MailText::site(), 'email' => $this->newEmail]))
            ->line(MailText::line('You have been signed out on every other computer and phone, and your trusted devices have been forgotten, so they will ask for a code again.'))
            ->line(MailText::line('If this was not you, tell the person who looks after the site straight away.'))
            ->salutation(MailText::signOff());
    }
}
