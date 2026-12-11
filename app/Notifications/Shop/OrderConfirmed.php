<?php

namespace App\Notifications\Shop;

use App\Models\Order;
use App\Notifications\MailText;
use App\Shop\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * To the buyer, once her order is paid: what she ordered, what she paid,
 * where it goes and the way back to her order's page (plan section 12).
 * Sent through App\Shop\Orders\OrderEmails, once for each payment.
 *
 * Queued, and addressed to the order: the queue holds the order's number
 * in the table and nothing of hers.
 */
final class OrderConfirmed extends Notification implements ShouldQueue, TiedToItsRecord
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
            ->subject(__('Your order :number from :site', ['number' => $order->number, 'site' => MailText::site()]))
            ->greeting(OrderMail::greeting($order))
            ->line(MailText::line('Thank you for your order. Your payment has arrived, and this email is your confirmation.'))
            ->line(MailText::line('Order :number, placed on :date:', ['number' => $order->number, 'date' => (string) $order->created_at?->format('F j, Y')]));

        foreach ($order->items as $item) {
            $mail->line(OrderMail::item($item));

            if (($note = OrderMail::note($item, 'Your note: :note')) !== null) {
                $mail->line($note);
            }
        }

        $mail->line(MailText::line('Shipping: :amount', ['amount' => Money::cents($order->shipping_cents)->formatExact()]));

        if ($order->tax_cents > 0) {
            $mail->line(MailText::line('Tax: :amount', ['amount' => Money::cents($order->tax_cents)->formatExact()]));
        }

        $mail->line(MailText::line('Total paid: :amount', ['amount' => Money::cents($order->total_cents)->formatExact()]));

        $address = OrderMail::address($order);

        if ($address !== []) {
            $mail->line(MailText::line('It will be sent to:'));

            foreach ($address as $part) {
                $mail->line(MailText::line(':part', ['part' => $part]));
            }
        }

        if (OrderMail::hasSomethingToMake($order)) {
            $mail->line(MailText::line('What happens next: what you ordered to be made is made for you first, then sent to that address. You get another email when it is on its way.'));

            foreach (OrderMail::leadTimes($order) as $leadTime) {
                $mail->line($leadTime);
            }
        } else {
            $mail->line(MailText::line('What happens next: your order is packed and sent to that address, and you get another email when it is on its way.'));
        }

        $mail->action(__('See your order'), OrderMail::orderUrl($order))
            ->line(MailText::line('Anyone who has that link can see the order, so keep this email to yourself.'));

        foreach (OrderMail::policies() as $policy) {
            $mail->line($policy);
        }

        return OrderMail::repliesToTheStudio($mail)
            ->when(WritingBack::line(
                'If anything is not right, reply to this email.',
                'If anything is not right, write to Cornelia through the website: :url',
            ), fn (MailMessage $mail, HtmlString $line): MailMessage => $mail->line($line))
            ->salutation(MailText::signOff());
    }
}
