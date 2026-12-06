<?php

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a person, at most once a day for each kind (MailAllowance), that too
 * many wrong passwords or codes have paused one way of signing in to her
 * account, or that one of her trusted devices is no longer trusted because
 * wrong passwords were typed on it during that pause
 * (App\Security\SignInLimits). It carries no link and no code.
 */
final class SignInPaused extends Notification
{
    /**
     * @param  'password'|'code'|'device'  $kind
     * @param  string|null  $device  The device's label, for 'device'.
     */
    public function __construct(
        public readonly string $kind,
        public readonly CarbonInterface $until,
        public readonly ?string $device = null,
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

        if ($this->kind === 'device') {
            return (new MailMessage)
                ->subject(__('A computer or phone you trusted is no longer trusted'))
                ->greeting(MailText::greeting($notifiable))
                ->line(MailText::line('This email is from the studio of the :site website. Signing in to your studio account with your password is paused until :until, because the wrong password was typed many times. During the pause, wrong passwords were also typed on a computer or phone you had trusted (:device). To keep your account safe, it is no longer trusted.', ['site' => MailText::site(), 'until' => $until, 'device' => (string) $this->device]))
                ->line(MailText::line('If that was you, nothing is lost: after the pause, sign in with your password and a code, and you can trust it again.'))
                ->line(MailText::line('If it was not you, tell the person who looks after the site.'))
                ->salutation(MailText::signOff());
        }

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
