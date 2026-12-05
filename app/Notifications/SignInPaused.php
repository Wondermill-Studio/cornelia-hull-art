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
        $until = LinkExpiry::words($this->until);

        if ($this->kind === 'password') {
            return (new MailMessage)
                ->subject(__('Signing in to the studio with your password is paused'))
                ->greeting(MailText::greeting($notifiable))
                ->line(MailText::line('This email is from the studio of the :site website. Someone typed the wrong password for your studio account many times. To keep your account safe, signing in with your password is paused until :until.', ['site' => MailText::site(), 'until' => $until]))
                ->line(MailText::line('You can still sign in with your passkey, or on a computer or phone you have trusted.'))
                ->line(MailText::line('If this was not you, tell the person who looks after the site.'))
                ->salutation(MailText::signOff());
        }

        return (new MailMessage)
            ->subject(__('Signing in to the studio with a code is paused'))
            ->greeting(MailText::greeting($notifiable))
            ->line(MailText::line('This email is from the studio of the :site website. Someone typed your password correctly, then many wrong codes. To keep your account safe, signing in with a code is paused until :until.', ['site' => MailText::site(), 'until' => $until]))
            ->line(MailText::line('You can still sign in with your passkey. The person who looks after the site can also reset your second step, so that you can set it up again.'))
            ->line(MailText::line('If this was not you, someone knows your password. Choose a new one straight away with “Forgot your password?” on the sign-in page. That also ends the pause.'))
            ->salutation(MailText::signOff());
    }
}
