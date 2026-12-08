<?php

namespace App\Notifications\Shop\Requests;

use App\Enums\RequestKind;
use App\Inquiries\InquiryText;
use App\Models\PieceRequest;
use App\Notifications\MailText;
use App\Notifications\Shop\KeepsTrying;
use App\Notifications\Shop\TiedToItsRecord;
use App\Shop\Requests\CommissionForm;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the site's contact address that a visitor asked for a piece from
 * a series or for a commission (plan section 12), as NewInquiry tells it
 * of a message, and within the same allowance.
 *
 * Everything the visitor typed is put in as plain text through MailText.
 * Replying goes to the visitor (Reply-To): the address was validated as
 * one plain address before it was stored.
 */
final class NewRequest extends Notification implements ShouldQueue, TiedToItsRecord
{
    use KeepsTrying;
    use Queueable;

    public function __construct(public readonly PieceRequest $request)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $request = $this->request;
        $commission = $request->kind === RequestKind::Commission;

        $mail = (new MailMessage)
            ->subject($commission
                ? __('A new commission request on the :site website', ['site' => MailText::site()])
                : __('A new made-to-order request on the :site website', ['site' => MailText::site()]))
            ->replyTo($request->email, InquiryText::name($request->name))
            ->greeting(MailText::greeting($notifiable))
            ->line($commission
                ? MailText::line(':name (:email) asked for a commission through the :site website.', ['name' => $request->name, 'email' => $request->email, 'site' => MailText::site()])
                : MailText::line(':name (:email) asked for :what through the :site website.', ['name' => $request->name, 'email' => $request->email, 'what' => RequestMail::what($request), 'site' => MailText::site()]));

        foreach (CommissionForm::ANSWERS as $key => $label) {
            $answer = $request->answers[$key] ?? null;

            if ($commission && is_string($answer) && trim($answer) !== '') {
                $mail->line(MailText::line(':label: :answer', ['label' => $label, 'answer' => $answer]));
            }
        }

        foreach (RequestMail::quoted($request->message) as $line) {
            $mail->line($line);
        }

        return $mail
            ->action(__('Open the request in the studio'), RequestMail::studioUrl($request))
            ->line(MailText::line('Nothing has been paid. To answer, reply to this email: your reply goes to :email. This is the address the visitor typed, so check that it looks right.', ['email' => $request->email]))
            ->line(MailText::line('When you have agreed what to make, write a quote in the studio and send it from there, or decline the request.'))
            ->salutation(MailText::signOff());
    }
}
