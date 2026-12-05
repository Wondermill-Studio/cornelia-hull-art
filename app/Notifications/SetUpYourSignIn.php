<?php

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A new set-up link (App\Actions\People\SendSetUpLink): for a person who has
 * no second factor and whose earlier link expired or was lost. The link is
 * in this email only.
 */
final class SetUpYourSignIn extends Notification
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
            ->subject(__('Set up your studio sign-in'))
            ->line(MailText::line('Here is a new link to finish setting up your sign-in to the studio.'))
            ->line(MailText::line('Open it on your own computer, then sign in with your password. You will then be asked to set up a passkey or an authenticator app.'))
            ->action(__('Set up my sign-in'), $this->link)
            ->line(MailText::line('The link works once, until :time. Any link sent to you before this one no longer works.', ['time' => LinkExpiry::words($this->expiresAt)]))
            ->line(MailText::line('If you were not expecting this, tell the owner of the site.'));
    }
}
