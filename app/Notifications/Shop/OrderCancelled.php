<?php

namespace App\Notifications\Shop;

use App\Models\Order;
use App\Notifications\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the buyer, when the studio cancels her order before it was paid, if
 * the order has an email address for her (plan section 12). An order from
 * a cart usually has none until it is paid: then nobody is written to.
 */
final class OrderCancelled extends Notification implements ShouldQueue, TiedToItsRecord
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

        $mail = (new MailMessage)
            ->subject(__('Your order :number was cancelled', ['number' => $order->number]))
            ->greeting(OrderMail::greeting($order))
            ->line(MailText::line('Your order :number had not been paid for, and it has been cancelled. Nothing was charged.', ['number' => $order->number]))
            ->line(WritingBack::line(
                'If you would still like what you chose, you are welcome to order it again on the website, or to reply to this email.',
                'If you would still like what you chose, you are welcome to order it again on the website, or to write to Cornelia there: :url',
                'If you would still like what you chose, you are welcome to order it again on the website.',
            ));

        return OrderMail::repliesToTheStudio($mail)->salutation(MailText::signOff());
    }
}
