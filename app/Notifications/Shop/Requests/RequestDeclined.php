<?php

namespace App\Notifications\Shop\Requests;

use App\Models\PieceRequest;
use App\Notifications\MailText;
use App\Notifications\Shop\KeepsTrying;
use App\Notifications\Shop\TiedToItsRecord;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the requester, when Cornelia declines her request (plan section 12),
 * with the short message Cornelia wrote for her, if she wrote one. Her
 * message is plain text, put in through MailText like everything else.
 */
final class RequestDeclined extends Notification implements ShouldQueue, TiedToItsRecord
{
    use KeepsTrying;
    use Queueable;

    public function __construct(public readonly PieceRequest $request) {}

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

        $mail = (new MailMessage)
            ->subject(__('About your request to :site', ['site' => MailText::site()]))
            ->greeting(RequestMail::greeting($request))
            ->line(MailText::line('Thank you for asking for :what. Cornelia has read your request, and she is sorry that she cannot take it on.', ['what' => RequestMail::what($request)]));

        if (filled($request->decline_note)) {
            $mail->line(MailText::line('She wrote:'));

            foreach (RequestMail::quoted($request->decline_note) as $line) {
                $mail->line($line);
            }
        }

        $mail->line(MailText::line('Nothing was charged, and there is nothing you need to do.'));

        return RequestMail::repliesToTheStudio($mail)->salutation(MailText::signOff());
    }
}
