<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the current address when someone asks to change it, so the account
 * holder hears of it before anything has changed
 * (App\Actions\Account\RequestEmailChange). No link: the change can be
 * cancelled under My account.
 */
final class EmailChangeRequested extends Notification
{
    public function __construct(private readonly string $newEmail) {}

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
            ->subject(__('Someone asked to change your studio email address'))
            ->greeting(MailText::greeting($notifiable))
            ->line(MailText::line('This email is from the studio of the :site website. Someone signed in to your studio account asked to change its email address to :email.', ['site' => MailText::site(), 'email' => $this->newEmail]))
            ->line(MailText::line('Nothing changes unless a link sent to that address is used. Until then you keep signing in with this address.'))
            ->line(MailText::line('If this was not you, sign in, cancel the change under My account, then change your password.'))
            ->salutation(MailText::signOff());
    }
}
