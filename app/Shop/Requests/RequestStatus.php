<?php

namespace App\Shop\Requests;

use App\Enums\QuoteState;
use App\Enums\RequestState;
use App\Models\PieceRequest;
use App\Models\Quote;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one plain status Cornelia sees for a request, made from what is
 * kept apart in the data: the request's own state, the quote she is
 * writing, and the last quote she sent (plan sections 8 and 11, D-167).
 * Each comes with a sentence saying what to do next.
 *
 * Chosen in this order, the first that applies:
 *
 * | Status                 | When                                                             | Waiting for |
 * | ---------------------- | ---------------------------------------------------------------- | ----------- |
 * | Paid                   | a quote of the request was paid                                  | (Orders)    |
 * | Declined               | she declined it; the requester was told                          | nobody      |
 * | Closed                 | she closed it without a quote                                    | nobody      |
 * | Quote being withdrawn  | she withdrew or replaced a quote and the buyer's payment page    | the site,   |
 * |                        | could not yet be confirmed closed                                | then her    |
 * | Quote not sent yet     | a quote is written and saved, not sent                           | her         |
 * | Waiting for the buyer  | a quote is sent and can be paid                                  | the buyer   |
 * | Quote ran out          | the last quote's date passed unpaid                              | her         |
 * | Quote withdrawn        | the last quote was withdrawn and nothing replaced it             | her         |
 * | New                    | nothing has been done with it yet                                | her         |
 */
enum RequestStatus: string
{
    case New = 'new';
    case Draft = 'draft';
    case BeingWithdrawn = 'being_withdrawn';
    case RanOut = 'ran_out';
    case Withdrawn = 'withdrawn';
    case Quoted = 'quoted';
    case Paid = 'paid';
    case Declined = 'declined';
    case Closed = 'closed';

    /** What the list can show. */
    public const FILTERS = ['open', 'done', 'all'];

    /**
     * @param  PieceRequest  $request  With its quotes loaded.
     */
    public static function of(PieceRequest $request): self
    {
        $last = $request->lastQuote();
        $paid = $request->quotes->contains(fn (Quote $quote): bool => $quote->state === QuoteState::Paid);

        return match (true) {
            $paid => self::Paid,
            $request->state === RequestState::Declined => self::Declined,
            $request->state === RequestState::Closed => self::Closed,
            $last?->state === QuoteState::BeingWithdrawn => self::BeingWithdrawn,
            $request->draft !== null => self::Draft,
            $last === null => self::New,
            $last->isOpen() => self::Quoted,
            $last->hasRunOut() => self::RanOut,
            default => self::Withdrawn,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Draft => 'Quote not sent yet',
            self::BeingWithdrawn => 'Quote being withdrawn',
            self::RanOut => 'Quote ran out',
            self::Withdrawn => 'Quote withdrawn',
            self::Quoted => 'Quote sent, not paid yet',
            self::Paid => 'Paid',
            self::Declined => 'Declined',
            self::Closed => 'Closed',
        };
    }

    /** What to do next, in a sentence. */
    public function next(): string
    {
        return match ($this) {
            self::New => 'Read it and write to them by email if you need to. Then write a quote, or decline.',
            self::Draft => 'Your quote is saved but has not been sent. Finish it and send it.',
            self::BeingWithdrawn => 'The person who asked has a payment page open that could not be closed yet, so the quote may still turn out paid. The site keeps trying; you can also try again.',
            self::RanOut => 'The quote was not paid in time. Write a new one if they still want the piece, or close the request.',
            self::Withdrawn => 'No quote is open. Write a new one, or close the request.',
            self::Quoted => 'The quote has been sent. Nothing to do until they pay or its date passes.',
            self::Paid => 'The buyer has paid. The order is in Orders, to make and then send.',
            self::Declined => 'You declined this request, and the person who asked was told. Nothing to do.',
            self::Closed => 'You closed this request. Nothing to do. It can be opened again.',
        };
    }

    /** Whether it waits for her. */
    public function needsDoing(): bool
    {
        return in_array($this, [self::New, self::Draft, self::BeingWithdrawn, self::RanOut, self::Withdrawn], true);
    }

    /** Where it comes in the list: what waits for her first, in the order she would take it up. */
    public function rankInList(): int
    {
        return match ($this) {
            self::BeingWithdrawn => 0,
            self::New => 1,
            self::Draft => 2,
            self::RanOut => 3,
            self::Withdrawn => 4,
            self::Quoted => 5,
            self::Paid => 6,
            self::Declined => 7,
            self::Closed => 8,
        };
    }

    /**
     * Narrows a list to requests that are still going ("open": not
     * declined, not closed, not paid) or that are over ("done").
     *
     * @param  Builder<PieceRequest>  $requests
     */
    public static function only(Builder $requests, string $show): void
    {
        $paid = fn (Builder $quotes) => $quotes->where('state', QuoteState::Paid);

        if ($show === 'open') {
            $requests->whereIn('requests.state', [RequestState::Waiting, RequestState::Quoted])->whereDoesntHave('quotes', $paid);
        } elseif ($show === 'done') {
            $requests->where(fn (Builder $over) => $over
                ->whereIn('requests.state', [RequestState::Declined, RequestState::Closed])
                ->orWhereHas('quotes', $paid));
        }
    }
}
