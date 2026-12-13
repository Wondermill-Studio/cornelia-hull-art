<?php

namespace App\Notifications\Shop\Requests;

use App\Enums\RequestKind;
use App\Models\PieceRequest;
use App\Notifications\MailText;
use App\Notifications\Shop\KeepsTrying;
use App\Notifications\Shop\TiedToItsRecord;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To a visitor who sent a request, at the address she typed: that it
 * arrived, what happens next, and the way to her request's own page
 * (plan section 12). Sent through App\Shop\Requests\RequestEmails, once,
 * within the day's allowance for emails strangers cause.
 *
 * The address is whatever was typed into a public form, so it may be
 * somebody else's. The email therefore repeats nothing that was written
 * in the form's free text: only the series and style that were chosen
 * from the site's own lists. It cannot be used to send a stranger words
 * of the sender's choosing.
 *
 * Queued, and addressed to the request: the queue holds the request's
 * number in the table and nothing of hers.
 */
final class RequestReceived extends Notification implements ShouldQueue, TiedToItsRecord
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
        $commission = $request->kind === RequestKind::Commission;

        $mail = (new MailMessage)
            ->subject(__('Your request has reached :site', ['site' => MailText::site()]))
            ->greeting(RequestMail::greeting($request))
            ->line($commission
                ? MailText::line('Thank you. Your request for a commission has arrived, and Cornelia will read it.')
                : MailText::line('Thank you. Your request for :what has arrived, and Cornelia will read it.', ['what' => RequestMail::what($request)]))
            ->line(MailText::line('What happens next: Cornelia writes back to you by email, from her own address. If she can make it, she sends you a quote with a price and a link to pay. Nothing is paid, and nothing is owed, until you accept a quote.'))
            ->line(MailText::line('If you have photographs that would help her, such as a picture of an animal or a place, send them when she writes to you. They cannot be sent through the website.'))
            ->action(__('See your request'), RequestMail::requestUrl($request))
            ->line(MailText::line('That page shows where your request stands. Anyone who has the link can see it, so keep this email to yourself.'))
            ->line(MailText::line('If you did not send a request, someone typed your address by mistake, and you can ignore this email.'));

        return RequestMail::repliesToTheStudio($mail)->salutation(MailText::signOff());
    }
}
