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
            ->subject(__('Finish setting up your studio sign-in'))
            ->greeting(MailText::greeting($notifiable))
            ->line(MailText::line('This email is from the studio of the :site website. Here is a new link to finish setting up how you sign in to the studio.', ['site' => MailText::site()]))
            ->line(MailText::line('Open the link on your own computer, then sign in with your email address and password. You will then be asked to set up your second step for signing in: a passkey or an authenticator app.'))
            ->action(__('Set up my sign-in'), $this->link)
            ->line(MailText::line('The link works once, until :time. Any link we sent you before this one no longer works.', ['time' => LinkExpiry::words($this->expiresAt)]))
            ->line(MailText::line('If you were not expecting this email, tell the person who looks after the site.'))
            ->salutation(MailText::signOff());
    }
}
