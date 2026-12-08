<?php

namespace App\Http\Controllers\Shop;

use App\Enums\QuoteState;
use App\Enums\RequestKind;
use App\Enums\RequestState;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Shop\Requests\CommissionForm;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The requester's own page for her request, at an address that cannot be
 * guessed (`/request/{token}`): where it stands, in plain words, and what
 * she asked for. There is no account; whoever holds the address is taken
 * to be the requester. The rules are the buyer's order page's
 * (OrderController):
 *
 * - a wrong address is the site's plain "not found", and the comparison
 *   takes the same time whatever was sent;
 * - the page is never listed by a search engine, never kept by a cache,
 *   and its address is neither passed on to another site nor remembered
 *   by the session as "the page before";
 * - it shows what she herself typed, and the short message Cornelia sent
 *   her if her request was declined. Nothing of Cornelia's private notes,
 *   nothing of a quote that is being written, and no price: a quote has
 *   its own page, reached only by the link in its own email.
 *
 * It works whether or not the shop or commission requests are on: a
 * request that exists is honoured.
 */
final class RequestPageController extends Controller
{
    public function show(Request $http, string $token, PublicPage $page, PublicCatalog $catalog): Response
    {
        $request = PieceRequest::findByToken($token);

        // Found by the database's index; compared again in constant time.
        if ($request === null || ! hash_equals($request->public_token, $token)) {
            throw new NotFoundHttpException;
        }

        $request->load('quotes');
        $state = self::state($request);
        $quote = $request->lastQuote();
        $commission = $request->kind === RequestKind::Commission;

        $response = $page->render('site/request', 'Your request', null, [
            'request' => array_filter([
                'state' => $state,
                'commission' => $commission,
                'sent' => $request->created_at?->format('F j, Y'),
                'asked' => $commission ? self::answers($request) : self::chosen($request),
                'message' => $request->message,
                // What Cornelia wrote to her when declining, as the email said it.
                'declineNote' => $state === 'declined' ? $request->decline_note : null,
                'payUntil' => $state === 'quoted' && $quote !== null ? $quote->lastDay()->format('F j, Y') : null,
            ], fn (mixed $value): bool => $value !== null),
            'orderHref' => $state === 'paid' ? self::orderHref($request) : null,
            'contactHref' => $catalog->page('contact') !== null ? route('contact', absolute: false) : null,
            'galleryHref' => route('gallery', absolute: false),
        ])->toResponse($http);

        foreach (OrderController::HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    /**
     * Which of the page's states the request is in: what ended it first,
     * then how far it has come.
     */
    public static function state(PieceRequest $request): string
    {
        $quote = $request->lastQuote();

        return match (true) {
            $quote?->state === QuoteState::Paid => 'paid',
            $request->state === RequestState::Declined => 'declined',
            $request->state === RequestState::Closed => 'closed',
            $quote === null => 'received',
            $quote->isOpen() => 'quoted',
            $quote->hasRunOut() => 'ran-out',
            // Withdrawn, or being withdrawn or replaced: Cornelia will write.
            default => 'reviewing',
        };
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private static function answers(PieceRequest $request): array
    {
        $rows = [];

        foreach (CommissionForm::ANSWERS as $key => $label) {
            $answer = $request->answers[$key] ?? null;

            if (is_string($answer) && trim($answer) !== '') {
                $rows[] = ['label' => $label, 'value' => $key === 'needed_by' ? self::date($answer) : $answer];
            }
        }

        return $rows;
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private static function chosen(PieceRequest $request): array
    {
        $text = fn (string $key): ?string => is_string($request->chosen[$key] ?? null) && trim($request->chosen[$key]) !== '' ? trim($request->chosen[$key]) : null;

        return array_values(array_filter([
            $text('series') !== null ? ['label' => 'From the series', 'value' => (string) $text('series')] : null,
            $text('style') !== null ? ['label' => 'Style', 'value' => (string) $text('style')] : null,
            ['label' => 'How many', 'value' => (string) $request->quantity],
        ]));
    }

    /** "2027-03-01" as "March 1, 2027"; anything else as it is. */
    public static function date(string $value): string
    {
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            $date = null;
        }

        return $date !== null ? $date->format('F j, Y') : $value;
    }

    /** The buyer's page of the order that paid this request's quote. */
    private static function orderHref(PieceRequest $request): ?string
    {
        $paid = $request->quotes->first(fn (Quote $quote): bool => $quote->state === QuoteState::Paid);
        $order = $paid !== null ? Order::query()->where('quote_id', $paid->id)->whereNotNull('paid_at')->first() : null;

        return $order !== null ? route('order.show', ['token' => $order->public_token], absolute: false) : null;
    }
}
