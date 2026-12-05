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
            ->subject(__('Confirm your new email address'))
            ->line(MailText::line('You asked to use this email address to sign in to the studio.'))
            ->action(__('Use this email address'), $this->url)
            ->line(MailText::line('The link works for :minutes minutes. You will need to be signed in to the studio.', ['minutes' => $this->minutes]))
            ->line(MailText::line('If you did not ask for this, you can ignore this email. Nothing changes until the link is used.'));
    }
}
