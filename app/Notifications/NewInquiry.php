<?php

namespace App\Notifications;

use App\Inquiries\InquiryText;
use App\Models\Inquiry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the site's contact address that a visitor sent a message through
 * the Contact form (App\Inquiries\ReceiveInquiry), within the day's
 * allowance (MailAllowance::forInquiryNotice). Sent to the studio only:
 * the visitor is never emailed, so the form cannot be used to make the
 * site write to an address of someone's choosing.
 *
 * Queued, so the visitor's request does not wait on the mail server.
 *
 * Everything the visitor typed is put in as plain text through MailText,
 * line by line. Replying goes to the visitor (Reply-To): the address was
 * validated as one address before it was stored, and the mailer encodes
 * headers, so it cannot add a header or a second recipient.
 */
final class NewInquiry extends Notification implements ShouldQueue
{
    use Queueable;

    /** Paragraphs shown one by one; the rest follow as one. */
    private const PARAGRAPHS = 40;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public readonly Inquiry $inquiry)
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
        $inquiry = $this->inquiry;
        $piece = $inquiry->artwork;

        $mail = (new MailMessage)
            ->subject(__('A new message from a visitor to the :site website', ['site' => MailText::site()]))
            ->replyTo($inquiry->email, InquiryText::name($inquiry->name))
            ->greeting(MailText::greeting($notifiable))
            ->line(MailText::line(':name (:email) sent this message through the Contact page of the :site website.', [
                'name' => $inquiry->name,
                'email' => $inquiry->email,
                'site' => MailText::site(),
            ]));

        if ($piece !== null && trim($piece->title) !== '') {
            $mail->line(MailText::line('It is about the piece “:title”.', ['title' => $piece->title]));
        }

        foreach ($this->paragraphs($inquiry->message) as $paragraph) {
            $mail->line(MailText::line('> :text', ['text' => $paragraph]));
        }

        return $mail
            ->action(__('Open the message in the studio'), route('studio.inquiries.show', $inquiry->id))
            ->line(MailText::line('To answer, reply to this email: your reply goes to :email. This is the address the visitor typed, so check that it looks right.', ['email' => $inquiry->email]))
            ->line(MailText::line('When you have answered, mark the message as answered in the studio.'))
            ->salutation(MailText::signOff());
    }

    /**
     * @return list<string>
     */
    private function paragraphs(string $message): array
    {
        $paragraphs = array_values(array_filter(
            array_map(trim(...), explode("\n", InquiryText::message($message))),
            fn (string $line): bool => $line !== '',
        ));

        if (count($paragraphs) > self::PARAGRAPHS) {
            $rest = implode(' ', array_slice($paragraphs, self::PARAGRAPHS - 1));
            $paragraphs = [...array_slice($paragraphs, 0, self::PARAGRAPHS - 1), $rest];
        }

        return $paragraphs;
    }
}
