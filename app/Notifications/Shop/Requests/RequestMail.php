<?php

namespace App\Notifications\Shop\Requests;

use App\Enums\RequestKind;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Notifications\MailText;
use App\Shop\Money;
use App\Shop\ShopAddresses;
use App\Support\SiteSettings;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;

/**
 * What the emails about a request and its quote share. Every value that
 * came from outside (a name, a title, what was asked for) goes through
 * MailText, so none of it is read as Markdown or HTML.
 */
final class RequestMail
{
    /** Lines of a longer text shown one by one; the rest follow as one. */
    private const PARAGRAPHS = 30;

    /** "Hello Ada," for a requester whose name is known; "Hello," otherwise. */
    public static function greeting(PieceRequest $request): HtmlString
    {
        return MailText::greeting($request, $request->name);
    }

    /** What was asked for, in a few words: "a piece from “Farmyard Animals” (Sheep)", "a commission". */
    public static function what(PieceRequest $request): string
    {
        if ($request->kind === RequestKind::Commission) {
            return 'a commission';
        }

        $series = is_string($request->chosen['series'] ?? null) ? trim($request->chosen['series']) : '';
        $style = is_string($request->chosen['style'] ?? null) ? trim($request->chosen['style']) : '';

        return ($request->quantity > 1 ? $request->quantity.' pieces' : 'a piece')
            .($series !== '' ? ' from “'.$series.'”' : ' made to order')
            .($style !== '' ? ' ('.$style.')' : '');
    }

    /**
     * A longer text of several lines, each line a line of the email,
     * quoted.
     *
     * @return list<HtmlString>
     */
    public static function quoted(?string $text): array
    {
        $paragraphs = array_values(array_filter(
            array_map(trim(...), explode("\n", (string) $text)),
            fn (string $line): bool => $line !== '',
        ));

        if (count($paragraphs) > self::PARAGRAPHS) {
            $paragraphs = [...array_slice($paragraphs, 0, self::PARAGRAPHS - 1), implode(' ', array_slice($paragraphs, self::PARAGRAPHS - 1))];
        }

        return array_map(fn (string $paragraph): HtmlString => MailText::line('> :text', ['text' => $paragraph]), $paragraphs);
    }

    /**
     * Price, shipping and total of a quote, one to a line.
     *
     * @return list<HtmlString>
     */
    public static function amounts(Quote $quote): array
    {
        return [
            MailText::line('Price: :amount', ['amount' => Money::cents($quote->price_cents)->formatExact()]),
            MailText::line('Shipping within the United States: :amount', ['amount' => Money::cents($quote->shipping_cents)->formatExact()]),
            MailText::line('Total: :amount', ['amount' => Money::cents($quote->totalCents())->formatExact()]),
        ];
    }

    /** The requester's own page for her request. */
    public static function requestUrl(PieceRequest $request): string
    {
        return ShopAddresses::request($request);
    }

    /** The request's page in the studio. */
    public static function studioUrl(PieceRequest $request): string
    {
        return route('studio.requests.show', $request->id);
    }

    /** Replies to an email to a requester go to the site's contact address, when there is one. */
    public static function repliesToTheStudio(MailMessage $mail): MailMessage
    {
        $contact = trim((string) app(SiteSettings::class)->contactEmail());

        return $contact === '' ? $mail : $mail->replyTo($contact, MailText::site());
    }
}
