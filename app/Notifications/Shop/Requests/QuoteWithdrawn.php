<?php

namespace App\Notifications\Shop\Requests;

use App\Models\Quote;
use App\Notifications\MailText;
use App\Notifications\Shop\KeepsTrying;
use App\Notifications\Shop\TiedToItsRecord;
use App\Notifications\Shop\WritingBack;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A short note to the requester that a quote she was sent has been
 * withdrawn and can no longer be paid. Not sent when a newer quote
 * replaces it in the same action: that quote's invitation says so itself
 * (QuoteInvitation).
 */
final class QuoteWithdrawn extends Notification implements ShouldQueue, TiedToItsRecord
{
    use KeepsTrying;
    use Queueable;

    public function __construct(public readonly Quote $quote) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $quote = $this->quote;

        $mail = (new MailMessage)
            ->subject(__('Your quote from :site has been withdrawn', ['site' => MailText::site()]))
            ->greeting(RequestMail::greeting($quote->request))
            ->line(MailText::line('The quote Cornelia sent you for “:title” has been withdrawn, and its link can no longer be used to pay. Nothing was charged.', ['title' => $quote->title]))
            ->line(WritingBack::line(
                'If she is preparing a new quote for you, it will arrive in an email of its own. If you have a question, reply to this email.',
                'If she is preparing a new quote for you, it will arrive in an email of its own. If you have a question, write to Cornelia through the website: :url',
                'If she is preparing a new quote for you, it will arrive in an email of its own.',
            ));

        return RequestMail::repliesToTheStudio($mail)->salutation(MailText::signOff());
    }
}
