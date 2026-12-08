<?php

namespace App\Shop;

use App\Enums\ActivityAction;
use App\Enums\QuoteState;
use App\Enums\RequestState;
use App\Models\Order;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Notifications\Shop\OrderCancelled;
use App\Notifications\Shop\Requests\QuoteWithdrawn;
use App\Notifications\Shop\Requests\RequestDeclined;
use App\Security\MailOnlyTo;
use App\Shop\Orders\OrderEmails;
use App\Shop\Requests\Quotes;
use App\Shop\Requests\RequestEmails;
use App\Support\ActivityRecorder;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The emails the studio's own actions owe, sent by the minute's run
 * (`shop:reconcile`) when the request that made the change did not get
 * as far as sending them.
 *
 * Declining a request, withdrawing a quote, sending one and cancelling an
 * order each change the state first and email after, outside that
 * change: a process that stops in between, or a queue that cannot be
 * reached at that moment, left the person on the other side never told,
 * with nothing to show that an email was missing. Here "owed" is read
 * from what is stored, each time: **the state says the email should have
 * gone, and no row says what became of it** (`request_emails`,
 * `order_emails`: one row per email, by its marker). Sending goes through
 * the same RequestEmails and OrderEmails as ever, so each is still sent
 * once, whoever gets there first, and a row is written whatever becomes
 * of it (sent, withheld, no address): it is then no longer owed.
 *
 * What is looked at:
 *
 * - a quote that gave way to a replacement which was then never written
 *   (the writing failed after the earlier one was closed). It would say
 *   "replaced by a newer quote" for ever, and its requester would hold a
 *   dead link without a word. After SETTLE_AFTER_MINUTES with no newer
 *   quote it becomes "withdrawn", which is true, and so owes the note
 *   below. If a newer quote exists but was never named on it (a stop
 *   between the two), it is named;
 * - a withdrawn quote: the short note to the requester;
 * - a declined request: the email with Cornelia's message;
 * - a quote that can be paid: its invitation (Quotes::invite(), which
 *   makes a new link, since nobody has the old one). Only where the
 *   email can really go: if it would be withheld on a test site, or the
 *   request has no address, the link would be shown to nobody, so that
 *   is left for the studio, whose page offers to send it and shows the
 *   link;
 * - an order the studio cancelled: the note to its buyer.
 *
 * Nothing here decides anything about money or about what is held.
 *
 * Only what happened in the last WINDOW_DAYS is looked at, and not in the
 * first GRACE_SECONDS, which belong to the request that made the change.
 * One that fails does not stop the others; it is tried again next minute.
 */
final class OwedEmails
{
    public const GRACE_SECONDS = 120;

    public const WINDOW_DAYS = 3;

    /** How long a quote may say "replaced" with no newer quote before it is called withdrawn: she may be sending again. */
    public const SETTLE_AFTER_MINUTES = 10;

    private const EACH = 20;

    public function __construct(
        private readonly Quotes $quotes,
        private readonly RequestEmails $requestEmails,
        private readonly OrderEmails $orderEmails,
        private readonly MailOnlyTo $onlyTo,
    ) {}

    /**
     * Never throws.
     *
     * @return int How many emails were handed over, withheld or noted as having nobody to go to.
     */
    public function send(): int
    {
        $dealt = 0;
        $from = now()->subDays(self::WINDOW_DAYS);
        $until = now()->subSeconds(self::GRACE_SECONDS);

        $this->each('replaced quotes', fn () => Quote::query()
            ->where('state', QuoteState::Replaced)->whereNull('replaced_by_id')
            ->whereBetween('replaced_at', [$from, now()->subMinutes(self::SETTLE_AFTER_MINUTES)])
            ->orderBy('id')->limit(self::EACH)->get(), function (Quote $quote): void {
                $newer = Quote::query()->where('request_id', $quote->request_id)->where('id', '>', $quote->id)->orderBy('id')->first();

                if ($newer !== null) {
                    $quote->noteReplacement($newer);
                } elseif ($quote->replacementDidNotFollow()) {
                    ActivityRecorder::record(ActivityAction::QuoteWithdrawn, $quote->request, $quote->request->inWords().': the quote was withdrawn; the quote that was to replace it was never sent', null);
                }
            });

        $this->each('withdrawn quotes', fn () => Quote::query()
            ->where('state', QuoteState::Withdrawn)->whereBetween('withdrawn_at', [$from, $until])
            ->whereNotExists(fn ($row) => $row->from('request_emails')->whereRaw("request_emails.marker = concat('withdrawn:', quotes.id)"))
            ->orderBy('id')->limit(self::EACH)->get(), function (Quote $quote) use (&$dealt): void {
                $dealt += (int) ($this->requestEmails->fromStudio($quote->request, 'withdrawn', 'withdrawn:'.$quote->id, new QuoteWithdrawn($quote)) !== null);
            });

        $this->each('declined requests', fn () => PieceRequest::query()
            ->where('state', RequestState::Declined)->whereBetween('declined_at', [$from, $until])
            ->whereNotExists(fn ($row) => $row->from('request_emails')->whereRaw("request_emails.marker = concat('declined:', requests.id)"))
            ->orderBy('id')->limit(self::EACH)->get(), function (PieceRequest $request) use (&$dealt): void {
                $dealt += (int) ($this->requestEmails->fromStudio($request, 'declined', 'declined:'.$request->id, new RequestDeclined($request)) !== null);
            });

        $this->each('quotes to invite to', fn () => Quote::query()
            ->where('state', QuoteState::Sent)->where('valid_until', '>', now())
            ->whereBetween('created_at', [$from, $until])
            ->whereNotExists(fn ($row) => $row->from('request_emails')->whereColumn('request_emails.request_id', 'quotes.request_id')
                ->where(fn ($markers) => $markers->whereRaw("request_emails.marker = concat('invitation:', quotes.id)")
                    ->orWhereRaw("request_emails.marker like concat('invitation:', quotes.id, ':again:%')")))
            ->orderBy('id')->limit(self::EACH)->get(), function (Quote $quote) use (&$dealt): void {
                $request = $quote->request;

                // Where the email would not really go, the link would be
                // shown to nobody: left for the studio's own page.
                if ($request->routeNotificationForMail() === null || ! $this->onlyTo->allows((string) $request->email)) {
                    return;
                }

                $dealt += (int) ($this->quotes->invite($quote) !== null);
            });

        $this->each('cancelled orders', fn () => Order::query()
            ->whereNotNull('cancelled_by')->whereBetween('cancelled_at', [$from, $until])
            // Not one that ended because its quote was withdrawn or
            // replaced: the requester hears of that by the quote's own
            // note or the new invitation (Quotes::withdraw()).
            ->where(fn (Builder $own) => $own->whereNull('quote_id')
                ->orWhereHas('quote', fn (Builder $quote) => $quote->whereIn('state', [QuoteState::Sent, QuoteState::Expired])))
            ->whereNotExists(fn ($row) => $row->from('order_emails')->whereRaw("order_emails.marker = concat('cancelled:', orders.id)"))
            ->orderBy('id')->limit(self::EACH)->get(), function (Order $order) use (&$dealt): void {
                $dealt += (int) ($this->orderEmails->toBuyer($order, 'cancelled', 'cancelled:'.$order->id, new OrderCancelled($order)) !== null);
            });

        return $dealt;
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Closure(): iterable<T>  $find
     * @param  Closure(T): void  $handle
     */
    private function each(string $what, Closure $find, Closure $handle): void
    {
        try {
            $found = $find();
        } catch (Throwable $error) {
            Log::error('What the shop still owes an email for could not be read.', ['what' => $what, 'error' => $error::class]);

            return;
        }

        foreach ($found as $one) {
            try {
                $handle($one);
            } catch (Throwable $error) {
                // Not the error's own words, which may quote an address.
                Log::error('An email the shop owes could not be sent this time; the next run tries again.', [
                    'what' => $what, 'id' => $one->getKey(), 'error' => $error::class,
                ]);
            }
        }
    }
}
