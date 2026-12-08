<?php

namespace App\Notifications\Shop;

use App\Models\Order;
use App\Notifications\MailText;
use App\Shop\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the studio, at the site's contact address, when an order is paid
 * (plan section 12). Always sent: never held back by a daily limit.
 *
 * It names the buyer and the order and says what was bought. The address
 * to send it to is not in the email; it is on the order in the studio,
 * behind the sign-in.
 */
final class NewPaidOrder extends Notification implements ShouldQueue, TiedToItsRecord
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

        $mail = (new MailMessage)
            ->subject(__('A new order on the :site website: :number', ['site' => MailText::site(), 'number' => $order->number]))
            ->greeting(MailText::greeting($notifiable))
            ->line(filled($order->name)
                ? MailText::line(':name has paid :total for order :number:', ['name' => (string) $order->name, 'total' => $total, 'number' => $order->number])
                : MailText::line('Order :number has been paid (:total):', ['total' => $total, 'number' => $order->number]));

        foreach ($order->items as $item) {
            $mail->line(OrderMail::item($item));

            if (($note = OrderMail::note($item, 'The buyer’s note: :note')) !== null) {
                $mail->line($note);
            }
        }

        return $mail
            ->line(MailText::line(OrderMail::hasSomethingToMake($order)
                ? 'Something in it is to be made, then sent. The address to send it to is on the order in the studio.'
                : 'It is waiting to be sent. The address to send it to is on the order in the studio.'))
            ->action(__('Open the order in the studio'), OrderMail::studioUrl($order))
            ->line(MailText::line('The site sends the buyer a confirmation of its own; the order’s history in the studio says what became of it. When you have sent the order, mark it as sent in the studio, and the buyer is told.'))
            ->salutation(MailText::signOff());
    }
}
