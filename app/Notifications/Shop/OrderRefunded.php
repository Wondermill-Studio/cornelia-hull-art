<?php

namespace App\Notifications\Shop;

use App\Enums\PaymentState;
use App\Models\Order;
use App\Notifications\MailText;
use App\Shop\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * To the buyer, when the payment provider confirms a refund of her order,
 * in full or in part (plan section 12). The provider may send a receipt
 * of its own; that is a setting of the account and may be off, so the
 * site says it too, briefly. The amounts are read when the email is
 * made: what has been returned so far, of what was paid.
 */
final class OrderRefunded extends Notification implements ShouldQueue, TiedToItsRecord
{
    use KeepsTrying;
    use Queueable;

    public function __construct(public readonly Order $order) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->order;
        $total = Money::cents($order->total_cents)->formatExact();
        $inFull = $order->payment_state === PaymentState::Refunded;

        $mail = (new MailMessage)
            ->subject(__('A refund for your order :number', ['number' => $order->number]))
            ->greeting(OrderMail::greeting($order))
            ->line($inFull
                ? MailText::line('Your payment of :total for order :number has been returned in full.', ['total' => $total, 'number' => $order->number])
                : MailText::line(':refunded of the :total you paid for order :number has been returned to you.', [
                    'refunded' => Money::cents($order->refundedCents())->formatExact(), 'total' => $total, 'number' => $order->number,
                ]))
            ->line(MailText::line('The money goes back the way you paid. It can take several days to show, depending on your bank.'));

        return OrderMail::repliesToTheStudio($mail)
            ->action(__('See your order'), OrderMail::orderUrl($order))
            ->when(WritingBack::line(
                'If you have a question about it, reply to this email.',
                'If you have a question about it, write to Cornelia through the website: :url',
            ), fn (MailMessage $mail, HtmlString $line): MailMessage => $mail->line($line))
            ->salutation(MailText::signOff());
    }
}
