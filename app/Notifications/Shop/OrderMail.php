<?php

namespace App\Notifications\Shop;

use App\Models\Order;
use App\Models\OrderItem;
use App\Notifications\MailText;
use App\Shop\Money;
use App\Shop\PolicyPages;
use App\Shop\ShopAddresses;
use App\Site\Views\LinkView;
use App\Support\SiteSettings;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;

/**
 * What the emails about an order share: how a line of the order, an
 * address and the way back to the order are written. Every value that
 * came from outside (a title, a name, an address, a tracking number) goes
 * through MailText, so none of it is read as Markdown or HTML.
 */
final class OrderMail
{
    /** "Sleeping fox (Original): $120.00", or "2 × Harbour (Print, A4): $90.00". */
    public static function item(OrderItem $item): HtmlString
    {
        return $item->quantity > 1
            ? MailText::line(':quantity × :title (:kind): :total', [
                'quantity' => $item->quantity,
                'title' => $item->title,
                'kind' => $item->kindInWords(),
                'total' => Money::cents($item->lineTotalCents())->formatExact(),
            ])
            : MailText::line(':title (:kind): :total', [
                'title' => $item->title,
                'kind' => $item->kindInWords(),
                'total' => Money::cents($item->lineTotalCents())->formatExact(),
            ]);
    }

    /**
     * The buyer's note on something made to order, as one line, or null
     * when she wrote none. Her words are escaped like every other value
     * from outside; line ends become spaces.
     */
    public static function note(OrderItem $item, string $words): ?HtmlString
    {
        $note = trim((string) preg_replace('/\s+/u', ' ', (string) $item->customer_note));

        return $note === '' ? null : MailText::line($words, ['note' => $note]);
    }

    /** Whether anything in the order is made for the buyer before it is sent. */
    public static function hasSomethingToMake(Order $order): bool
    {
        return $order->items->contains(fn (OrderItem $item): bool => $item->isMadeToOrder() && ! $item->isDeclined());
    }

    /**
     * How long the making takes, for each made-to-order line that says:
     * "“Felted animals”: About three weeks."
     *
     * @return list<HtmlString>
     */
    public static function leadTimes(Order $order): array
    {
        $lines = [];

        foreach ($order->items as $item) {
            if ($item->isMadeToOrder() && ! $item->isDeclined() && ($words = $item->leadTime()) !== null) {
                $lines[$item->title.'|'.$words] = MailText::line('“:title”: :words', ['title' => $item->title, 'words' => $words]);
            }
        }

        return array_values($lines);
    }

    /**
     * Where the order is sent, one part to a line: as the buyer typed it
     * at the payment page.
     *
     * @return list<string>
     */
    public static function address(Order $order): array
    {
        $place = trim(implode(' ', array_filter([
            trim(implode(', ', array_filter([$order->shipping_city, $order->shipping_state]))),
            $order->shipping_postal_code,
        ])));

        return array_values(array_filter([
            $order->shipping_name ?? $order->name,
            $order->shipping_line1,
            $order->shipping_line2,
            $place !== '' ? $place : null,
            $order->shipping_country === 'US' ? 'United States' : $order->shipping_country,
        ], fn (?string $part): bool => $part !== null && trim($part) !== ''));
    }

    /** The buyer's own page for her order. */
    public static function orderUrl(Order $order): string
    {
        return ShopAddresses::order($order);
    }

    /** The order's page in the studio. */
    public static function studioUrl(Order $order): string
    {
        return route('studio.orders.show', $order->id);
    }

    /**
     * Replies to an email to a buyer go to the site's contact address,
     * when there is one.
     */
    public static function repliesToTheStudio(MailMessage $mail): MailMessage
    {
        $contact = trim((string) app(SiteSettings::class)->contactEmail());

        return $contact === '' ? $mail : $mail->replyTo($contact, MailText::site());
    }

    /**
     * The shipping, returns and privacy pages that are on the site, as
     * "Title: address" lines.
     *
     * @return list<HtmlString>
     */
    public static function policies(): array
    {
        $root = rtrim((string) config('app.url'), '/');

        return array_map(
            fn (LinkView $link): HtmlString => MailText::line(':title: :url', ['title' => $link->label, 'url' => $root.$link->href]),
            app(PolicyPages::class)->links(),
        );
    }

    /** "Hello Ada," for a buyer whose name is known; "Hello," otherwise. */
    public static function greeting(Order $order): HtmlString
    {
        return MailText::greeting($order, $order->name);
    }
}
