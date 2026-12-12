<?php

namespace App\Notifications\Shop;

use App\Enums\SendingState;
use App\Models\OrderItem;
use App\Models\Shipment;
use App\Notifications\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * To the buyer, when the studio marks a parcel as sent and chooses to
 * tell her (plan section 12): which items are in it, and the carrier and
 * tracking number if they were given. It follows the shipment, so an
 * order sent in two parcels gets two emails, each worded for what it is:
 * the whole order, part of it, or the rest.
 */
final class OrderSent extends Notification implements ShouldQueue, TiedToItsRecord
{
    use KeepsTrying;
    use Queueable;

    /** A parcel that was marked sent by mistake and taken back before this ran: nothing to say. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Shipment $shipment) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $shipment = $this->shipment;
        $order = $shipment->order;
        $inParcel = $shipment->items;
        $toSend = $order->items->filter(fn (OrderItem $item): bool => ! $item->isDeclined());
        $stillToSend = $toSend->contains(fn (OrderItem $item): bool => $item->sending_state !== SendingState::Sent);
        $whole = ! $stillToSend && $inParcel->count() >= $toSend->count();

        [$subject, $opening] = match (true) {
            $whole => ['Your order :number has been sent', 'Your order :number is on its way to you.'],
            $stillToSend => ['Part of your order :number has been sent', 'Part of your order :number is on its way to you. The rest will follow, and you will get another email when it does.'],
            default => ['The rest of your order :number has been sent', 'The rest of your order :number is on its way to you.'],
        };

        $mail = (new MailMessage)
            ->subject(__($subject, ['number' => $order->number]))
            ->greeting(OrderMail::greeting($order))
            ->line(MailText::line($opening, ['number' => $order->number]))
            ->line(MailText::line($whole ? 'In the parcel:' : 'In this parcel:'));

        foreach ($inParcel as $item) {
            $mail->line($item->quantity > 1
                ? MailText::line(':quantity × :title (:kind)', ['quantity' => $item->quantity, 'title' => $item->title, 'kind' => $item->kindInWords()])
                : MailText::line(':title (:kind)', ['title' => $item->title, 'kind' => $item->kindInWords()]));
        }

        if (filled($shipment->carrier)) {
            $mail->line(MailText::line('Sent with: :carrier', ['carrier' => (string) $shipment->carrier]));
        }

        if (filled($shipment->tracking_number)) {
            $mail->line(MailText::line('Tracking number: :tracking', ['tracking' => (string) $shipment->tracking_number]));
        }

        return OrderMail::repliesToTheStudio($mail)
            ->action(__('See your order'), OrderMail::orderUrl($order))
            ->when(WritingBack::line(
                'If it has not arrived when you expect it, reply to this email.',
                'If it has not arrived when you expect it, write to Cornelia through the website: :url',
            ), fn (MailMessage $mail, HtmlString $line): MailMessage => $mail->line($line))
            ->salutation(MailText::signOff());
    }
}
