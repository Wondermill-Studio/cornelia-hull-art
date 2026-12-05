<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the new address when someone asks to change their email
 * (App\Actions\Account\RequestEmailChange). The link changes the address;
 * until it is used, nothing has changed.
 */
final class ConfirmNewEmailAddress extends Notification
{
    public function __construct(private readonly string $url, private readonly int $minutes) {}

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
            ->subject(__('Confirm your new email address for the studio'))
            ->greeting(MailText::greeting($notifiable))
            ->line(MailText::line('This email is from the studio of the :site website. You asked to sign in to the studio with this email address from now on. To confirm it, use the button below.', ['site' => MailText::site()]))
            ->action(__('Use this email address'), $this->url)
            ->line(MailText::line('The link works for :minutes minutes. Open it on the computer where you are signed in to the studio.', ['minutes' => $this->minutes]))
            ->line(MailText::line('If you did not ask for this, you can ignore this email. Nothing changes unless the link is used.'))
            ->salutation(MailText::signOff());
    }
}
