<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The words of Laravel's "Forgot your password?" email (ResetPassword), in
 * the studio's plain language, with who it is from and a sign-off that does
 * not read as if Cornelia wrote it. Registered with ResetPassword::toMailUsing
 * (AppServiceProvider), so the notification, its sending and its link stay
 * Laravel's own.
 *
 * The link is built exactly as ResetPassword builds it when nothing is
 * customised: a relative route put on the configured site address
 * (App\Support\SiteAddress), never the request's.
 */
final class PasswordResetEmail
{
    public static function message(object $notifiable, string $token): MailMessage
    {
        $url = url(route('password.reset', [
            'token' => $token,
            'email' => method_exists($notifiable, 'getEmailForPasswordReset') ? $notifiable->getEmailForPasswordReset() : null,
        ], false));

        $minutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

        return (new MailMessage)
            ->subject(__('Choose a new password for the studio'))
            ->greeting(MailText::greeting($notifiable))
            ->line(MailText::line('This email is from the studio of the :site website. Someone asked for a link to choose a new password for your studio account. If that was you, use the button below.', ['site' => MailText::site()]))
            ->action(__('Choose a new password'), $url)
            ->line(MailText::line('The link works for :minutes minutes.', ['minutes' => $minutes]))
            ->line(MailText::line('If you did not ask for this, you can ignore this email. Your password stays the same.'))
            ->salutation(MailText::signOff());
    }

    public static function register(): void
    {
        ResetPassword::toMailUsing(self::message(...));
    }
}
