<?php

namespace App\Notifications;

use App\Enums\UserRole;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An invitation to the studio (App\Actions\People\InvitePerson and
 * ResendInvitation), sent to an address that has no account. The link is in
 * this email only.
 */
final class InvitationToStudio extends Notification
{
    public function __construct(
        public readonly string $link,
        private readonly string $name,
        private readonly string $inviter,
        private readonly UserRole $role,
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
        $site = (string) config('app.name');

        return (new MailMessage)
            ->subject(__('You are invited to the studio of the :site website', ['site' => $site]))
            ->greeting(MailText::greeting($notifiable, $this->name))
            ->line(MailText::line(':inviter has invited you to the studio of the :site website. The studio is the private part of the website where its pictures and pages are looked after.', [
                'inviter' => $this->inviter,
                'site' => $site,
            ]))
            ->line(MailText::line('You are invited as :role. :what', [
                'role' => match ($this->role) {
                    UserRole::Owner => 'an owner',
                    UserRole::Administrator => 'an administrator',
                    UserRole::Editor => 'an editor',
                },
                'what' => match ($this->role) {
                    UserRole::Owner => __('You will be able to do everything in the studio, including looking after owners and administrators.'),
                    UserRole::Administrator => __('You will be able to look after artwork, pages, site settings and activity, and look after editors.'),
                    UserRole::Editor => __('You will be able to add and change artwork and pages.'),
                },
            ]))
            ->line(MailText::line('To join, open the link below and choose a password. Then you will set up a second step for signing in: a passkey, which uses your computer’s fingerprint, face or PIN, or an authenticator app on your phone. With the second step, your password alone is never enough to get into your account.'))
            ->action(__('Choose my password'), $this->link)
            ->line(MailText::line('The link works once, until :time.', ['time' => LinkExpiry::words($this->expiresAt)]))
            ->line(MailText::line('If you were not expecting this email, you can ignore it. Nothing happens unless the link is used.'))
            ->salutation(MailText::signOff());
    }
}
