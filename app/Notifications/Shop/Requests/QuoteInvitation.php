<?php

namespace App\Notifications\Shop\Requests;

use App\Models\Quote;
use App\Notifications\MailText;
use App\Notifications\Shop\KeepsTrying;
use App\Notifications\Shop\OrderMail;
use App\Notifications\Shop\TiedToItsRecord;
use App\Notifications\Shop\WritingBack;
use App\Shop\ShopAddresses;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The invitation to pay (plan section 9, step 4; section 12, "your piece
 * is ready to pay for"): what Cornelia agreed to make, the price, the
 * shipping and the total, her conditions, the last day to pay, and the
 * link to the quote's page.
 *
 * Everything in it is read from the quote, which never changes, so the
 * email says what the page says whenever it is finally sent.
 *
 * **The token.** A quote's token is kept in the database only as a hash,
 * so this email is the one place the link is written. The token travels
 * in the queued job until the email is sent, and the job is encrypted
 * (ShouldBeEncrypted): neither the `jobs` table nor `failed_jobs` holds
 * the token in a form that can be read without the application's key. It
 * is never logged.
 *
 * Addressed to the request (PieceRequest::routeNotificationForMail()).
 */
final class QuoteInvitation extends Notification implements ShouldBeEncrypted, ShouldQueue, TiedToItsRecord
{
    use KeepsTrying;
    use Queueable;

    /**
     * @param  bool  $replaces  Whether an earlier quote for the same request gave way to this one.
     */
    public function __construct(
        public readonly Quote $quote,
        public readonly string $token,
        public readonly bool $replaces = false,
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
        $quote = $this->quote;
        $request = $quote->request;

        $mail = (new MailMessage)
            ->subject(__('Your quote from :site: :title', ['site' => MailText::site(), 'title' => $quote->title]))
            ->greeting(RequestMail::greeting($request))
            ->line(MailText::line('Cornelia has written a quote for what you asked for. This is what she will make:'))
            ->line(MailText::line('“:title” (:kind)', ['title' => $quote->title, 'kind' => self::kind($quote)]));

        foreach (RequestMail::quoted($quote->description) as $line) {
            $mail->line($line);
        }

        foreach (RequestMail::amounts($quote) as $line) {
            $mail->line($line);
        }

        if (filled($quote->lead_time)) {
            $mail->line(MailText::line('How long it takes: :words', ['words' => (string) $quote->lead_time]));
        }

        if (filled($quote->conditions)) {
            $mail->line(MailText::line('Cornelia’s notes:'));

            foreach (RequestMail::quoted($quote->conditions) as $line) {
                $mail->line($line);
            }
        }

        if ($this->replaces) {
            $mail->line(MailText::line('This quote replaces the one sent to you before. The earlier one can no longer be paid; please use the link below.'));
        }

        $mail->line(MailText::line('If you are happy with it, you can pay on the website until :date. Your piece is made once you have paid, then sent to you.', ['date' => $quote->lastDay()->format('F j, Y')]))
            ->action(__('See the quote and pay'), ShopAddresses::quote($this->token))
            ->line(MailText::line('Anyone who has that link can pay for this quote, so keep this email to yourself. Any tax that applies is shown before you pay.'));

        foreach (OrderMail::policies() as $policy) {
            $mail->line($policy);
        }

        return RequestMail::repliesToTheStudio($mail)
            ->line(WritingBack::line(
                'If you would like something changed, do not pay: reply to this email instead.',
                'If you would like something changed, do not pay: write to Cornelia through the website instead, at :url',
                'If you would like something changed, do not pay: write to Cornelia instead.',
            ))
            ->salutation(MailText::signOff());
    }

    /** "Commission", or "Made to order, Sheep": as the quote kept it. */
    public static function kind(Quote $quote): string
    {
        $line = $quote->options['kind_line'] ?? null;

        return is_string($line) && trim($line) !== '' ? trim($line) : 'Made to order';
    }
}
