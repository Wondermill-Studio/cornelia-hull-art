<?php

namespace App\Notifications\Shop;

use App\Models\Order;
use App\Notifications\MailText;
use App\Shop\Orders\AttentionGuide;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the studio, at the site's contact address, when an order needs a
 * person (plan section 12): what happened, what the site did and what to
 * do, in the same words as the order's screen
 * (App\Shop\Orders\AttentionGuide), and the way to that screen.
 *
 * It names the order and, if known, the buyer. No address of the buyer's,
 * and nothing of the payment but what the guide says in words.
 */
final class OrderNeedsYourAttention extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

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
        $guide = AttentionGuide::for($order);

        $mail = (new MailMessage)
            ->subject(__('Order :number needs your attention', ['number' => $order->number]))
            ->greeting(MailText::greeting($notifiable))
            ->line(filled($order->name)
                ? MailText::line('Order :number, from :name, needs a person to look at it.', ['number' => $order->number, 'name' => (string) $order->name])
                : MailText::line('Order :number needs a person to look at it.', ['number' => $order->number]));

        if ($guide !== null) {
            $mail->line(MailText::line('What happened: :text', ['text' => $guide['happened']]))
                ->line(MailText::line('What the site did: :text', ['text' => $guide['siteDid']]))
                ->line(MailText::line('What to do:'));

            foreach ($guide['steps'] as $number => $step) {
                $mail->line(MailText::line(':number. :step', ['number' => $number + 1, 'step' => $step]));
            }
        }

        return $mail
            ->action(__('Open the order in the studio'), OrderMail::studioUrl($order))
            ->line(MailText::line('The order’s page in the studio says the same, with what the site wrote down at the time.'))
            ->salutation(MailText::signOff());
    }
}
