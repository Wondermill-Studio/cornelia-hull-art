<?php

namespace App\Shop\Requests;

use App\Enums\ActivityAction;
use App\Enums\PaymentState;
use App\Enums\QuoteState;
use App\Enums\RequestKind;
use App\Enums\RequestState;
use App\Models\Order;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Models\RequestEmail;
use App\Models\User;
use App\Notifications\Shop\Requests\QuoteInvitation;
use App\Notifications\Shop\Requests\QuoteWithdrawn;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Gateways;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\Closing;
use App\Shop\Orders\OrderEmails;
use App\Shop\ShopBusy;
use App\Shop\ShopTransaction;
use App\Support\ActivityRecorder;
use App\Support\ReadCommittedTransaction;
use App\Support\SiteSettings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sending, withdrawing and replacing a quote, and letting one run out
 * (plan section 9, "Guarding a quote"; D-166).
 *
 * **A quote is written once.** send() makes a row of `quotes` from the
 * draft on the request: its own copy of the title, the description, the
 * price, the shipping, the lead time, the conditions and the date. Nothing
 * afterwards changes those (the model refuses). A different offer is a new
 * draft and a new quote, which takes the earlier one's place only after
 * the earlier one is safely over.
 *
 * **One at a time.** A request has at most one quote that can be paid, is
 * being withdrawn or was paid: the database's own rule
 * (`quotes.live_request_id`), behind a lock on the request's row here. And
 * a quote has at most one order that is paid or may still be paid
 * (`orders.live_quote_id`).
 *
 * **Withdrawing is closing first.** A buyer may have a payment page open
 * for the quote. So:
 *
 * 1. Under the quote's lock it becomes "being withdrawn". From that
 *    moment no new order can be made from it: StartCheckout reads the
 *    quote under the same lock.
 * 2. Outside any transaction, the order it has waiting, if any, is closed
 *    at the payment provider (App\Shop\Checkout\CloseCheckout).
 * 3. Only on the provider's word that the page is closed and unpaid does
 *    the quote become "withdrawn" (or "replaced"). If the provider says
 *    it was paid, the payment stands on the terms the buyer saw, the
 *    quote is paid, and the order asks for a person
 *    (App\Shop\Checkout\ApplyPayment). If the provider cannot be reached,
 *    the quote stays "being withdrawn", Cornelia is told so, and sweep()
 *    tries again each minute.
 *
 * **The invitation is recoverable.** The quote is written in one
 * transaction and its invitation handed to the mail queue after it, so a
 * process that stops in between leaves a quote that can be paid and that
 * nobody was told of; and since only the token's hash is kept, its link
 * could not be had again. invite() mends that: for a quote that is still
 * open and whose invitation no row says was handed over, it makes a new
 * token (nobody has the old one), stores its hash and hands the email
 * over, all under the request's lock and in one transaction, so that a
 * stop at any step leaves either the old state or the new, never a new
 * link without its email. It is what send() itself uses, what a second
 * press of "Send to the buyer" does, what the minute's run does
 * (App\Shop\OwedEmails), and what "Send the quote’s email again" does in the
 * studio after an invitation that could not be sent.
 *
 * **Running out.** A quote past its date cannot be opened to pay
 * (Quote::isOpen()). sweep() marks it "ran out" once no payment page is
 * open for it. A buyer who opened her payment page before the date and
 * pays on it afterwards has simply paid: the page lives half an hour,
 * and the order is an ordinary paid order with nothing for anyone to
 * decide. So a quote with such a page is left as it is until the page is
 * paid or closed, which the reconciliation run sees to.
 */
final class Quotes
{
    public function __construct(
        private readonly CloseCheckout $close,
        private readonly RequestEmails $emails,
        private readonly SiteSettings $settings,
        private readonly Gateways $gateways,
    ) {}

    /** Whether a buyer could pay a quote today: the shop is on and can take payment. */
    public function canBePaid(): bool
    {
        if (! $this->settings->shopEnabled()) {
            return false;
        }

        try {
            $this->gateways->current();
        } catch (GatewayNotAvailable) {
            return false;
        }

        return true;
    }

    /**
     * "Send to the buyer": the draft becomes a quote, and its invitation
     * to pay is emailed. Pressed twice, by one person or two, it writes
     * one quote and sends one email.
     */
    public function send(PieceRequest $request, User $by): Sending
    {
        if (! $this->canBePaid()) {
            return new Sending(Sending::SHOP_OFF);
        }

        // The quotes first, then the request. A press that commits between
        // the two reads clears the draft and adds its quote at once, so a
        // draft still there means no quote was missed. Read the other way
        // round, a draft from before that commit could meet the quote it had
        // just become, which then looked like an earlier quote to replace.
        $quotes = $request->quotes()->get();
        $request = PieceRequest::query()->whereKey($request->id)->firstOrFail()->setRelation('quotes', $quotes);
        $draft = QuoteDraft::of($request);

        if ($draft === null) {
            $last = $request->load('quotes')->lastQuote();

            return $last !== null && $last->state->isLive() ? $this->alreadySent($last, $by) : new Sending(Sending::NOT_READY);
        }

        if (in_array($request->state, [RequestState::Declined, RequestState::Closed], true)) {
            return new Sending(Sending::REQUEST_OVER);
        }

        if ($draft->missing() !== []) {
            return new Sending(Sending::NOT_READY);
        }

        // The earlier quote gives way first, safely; only then is the new
        // one written.
        $earlier = $request->liveQuote();

        if ($earlier !== null) {
            $withdrawal = $earlier->state === QuoteState::Paid ? Withdrawal::Paid : $this->withdraw($earlier, $by, replacing: true);

            if ($withdrawal !== Withdrawal::Withdrawn && $withdrawal !== Withdrawal::NotOpen) {
                return new Sending(Sending::EARLIER_IN_THE_WAY, $earlier, earlier: $withdrawal);
            }
        }

        try {
            $written = DB::transaction(function () use ($request, $by): ?array {
                // The request's row is the lock two presses meet at.
                $locked = PieceRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
                $draft = QuoteDraft::of($locked);

                if ($draft === null || $draft->missing() !== [] || in_array($locked->state, [RequestState::Declined, RequestState::Closed], true)) {
                    return null;
                }

                $quote = new Quote([
                    'request_id' => $locked->id,
                    'title' => $draft->title,
                    'description' => $draft->description,
                    'options' => self::options($locked),
                    'price_cents' => $draft->priceCents,
                    'shipping_cents' => $draft->shippingCents,
                    'conditions' => $draft->conditions,
                    'lead_time' => $draft->leadTime,
                    'valid_until' => $draft->validUntilMoment(),
                    'created_by' => $by->id,
                ]);
                $token = $quote->withToken();
                $quote->save();

                PieceRequest::query()->whereKey($locked->id)->toBase()->update([
                    'draft' => null,
                    'state' => RequestState::Quoted->value,
                    'quoted_at' => $locked->quoted_at ?? now(),
                    'updated_at' => now(),
                ]);

                return [$quote, $token];
            });
        } catch (UniqueConstraintViolationException) {
            // Another quote took the request's one place at this moment.
            $written = null;
        }

        if ($written === null) {
            $request = PieceRequest::query()->with('quotes')->whereKey($request->id)->firstOrFail();
            $last = $request->lastQuote();

            return $last !== null && $last->state->isLive() && $request->draft === null
                ? $this->alreadySent($last, $by)
                : new Sending(Sending::NOT_READY);
        }

        [$quote, $token] = $written;
        $replaces = $earlier !== null || $request->quotes->isNotEmpty();

        // Every earlier quote that gave way and names no successor yet.
        Quote::query()->where('request_id', $request->id)->where('id', '<', $quote->id)
            ->where('state', QuoteState::Replaced)->whereNull('replaced_by_id')
            ->toBase()->update(['replaced_by_id' => $quote->id]);

        $request = PieceRequest::query()->whereKey($request->id)->firstOrFail();
        ActivityRecorder::record(ActivityAction::QuoteSent, $request, $request->inWords().': a quote was sent'.($replaces ? ', replacing the earlier one' : ''), $by);

        $invited = $this->invite($quote, $token);

        // Null only if the minute's run sent it in this very moment.
        return $invited === null
            ? new Sending(Sending::ALREADY_SENT, $quote)
            : new Sending(Sending::SENT, $quote, $invited['token'], $invited['email'], replaced: $replaces);
    }

    /**
     * What a press of "Send to the buyer" finds when the quote is already
     * written: nothing to do, unless its invitation never went (the
     * process that wrote it stopped before handing the email over). Then
     * this press sends it.
     */
    private function alreadySent(Quote $quote, User $by): Sending
    {
        if ($quote->isOpen() && self::invitationState($quote) === self::INVITATION_OWED) {
            $invited = $this->invite($quote);

            if ($invited !== null) {
                return new Sending(Sending::SENT, $quote, $invited['token'], $invited['email'], replaced: Quote::query()->where('request_id', $quote->request_id)->where('id', '<', $quote->id)->exists());
            }
        }

        return new Sending(Sending::ALREADY_SENT, $quote);
    }

    /** No row says what became of the invitation: it was never handed over. */
    public const INVITATION_OWED = 'owed';

    /** The queue gave the invitation up after a day of tries. */
    public const INVITATION_FAILED = 'failed';

    /**
     * Whether an open quote's invitation still has to be sent: "owed",
     * "failed", or null when a row says it was handed over (or withheld,
     * or there was no address: then the studio was shown the link).
     *
     * @return self::INVITATION_OWED|self::INVITATION_FAILED|null
     */
    public static function invitationState(Quote $quote): ?string
    {
        $outcomes = self::invitationRows($quote)->pluck('outcome');

        return match (true) {
            $outcomes->isEmpty() => self::INVITATION_OWED,
            $outcomes->every(fn (string $outcome): bool => $outcome === OrderEmails::FAILED) => self::INVITATION_FAILED,
            default => null,
        };
    }

    /**
     * Hand over the invitation of a quote that can be paid and whose
     * invitation no row says was handed over. See the class comment.
     *
     * @param  string|null  $token  The token the quote was just written with. Left out, a new one is made and takes its place: nobody has the old one.
     * @return array{token: string, email: string}|null The link's token, the one time it can be had, and what became of the email; null when there was nothing to send (not open any more, or sent meanwhile).
     */
    public function invite(Quote $quote, ?string $token = null): ?array
    {
        // At READ COMMITTED, like the counting of the email inside it
        // (RequestEmails::once()), which then runs at this transaction's level.
        return ReadCommittedTransaction::run(function () use ($quote, $token): ?array {
            // The request's row is the lock, as in send(): two who would
            // both invite go one after the other, and the second finds
            // the first one's row.
            $request = PieceRequest::query()->whereKey($quote->request_id)->lockForUpdate()->firstOrFail();
            $quote = Quote::query()->whereKey($quote->id)->firstOrFail();

            if (! $quote->isOpen() || self::invitationState($quote) === null) {
                return null;
            }

            // A marker is for ever, so a further try has one of its own
            // and the history keeps the try that failed.
            $tries = self::invitationRows($quote)->count();
            $marker = 'invitation:'.$quote->id.($tries > 0 ? ':again:'.$tries : '');

            if ($token === null && ($token = $quote->renewToken()) === null) {
                return null;
            }

            $replaces = Quote::query()->where('request_id', $quote->request_id)->where('id', '<', $quote->id)->exists();
            $email = $this->emails->fromStudio($request, 'invitation', $marker, new QuoteInvitation($quote, $token, $replaces));

            return $email === null ? null : ['token' => $token, 'email' => $email];
        });
    }

    /**
     * The rows that say what became of a quote's invitation: the first
     * try's and any further one's.
     *
     * @return Collection<int, RequestEmail>
     */
    private static function invitationRows(Quote $quote): Collection
    {
        $marker = 'invitation:'.$quote->id;

        return RequestEmail::query()->where('request_id', $quote->request_id)
            ->where(fn ($rows) => $rows->where('marker', $marker)->orWhere('marker', 'like', $marker.':again:%'))
            ->orderBy('id')->get();
    }

    /**
     * "Withdraw this quote", and the first half of replacing one. See the
     * three steps above. Safe to call again at any time: it goes on from
     * wherever the quote is.
     *
     * @param  User|null  $by  Who asked; nobody for the scheduled run.
     * @param  bool  $replacing  A newer quote follows in the same action: the buyer is told by its invitation, not by a note of withdrawal.
     */
    public function withdraw(Quote $quote, ?User $by = null, bool $replacing = false): Withdrawal
    {
        try {
            // Step 1: under the quote's lock.
            $state = ShopTransaction::run(function () use ($quote): QuoteState {
                $locked = Quote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();

                if ($locked->state === QuoteState::Sent) {
                    $locked->beginWithdrawing();
                }

                return $locked->state;
            });
        } catch (ShopBusy) {
            return Withdrawal::Busy;
        }

        if ($state === QuoteState::Paid) {
            return Withdrawal::Paid;
        }

        if ($state !== QuoteState::BeingWithdrawn) {
            return Withdrawal::NotOpen;
        }

        // Step 2: outside any transaction. No new order can appear now.
        $order = Order::query()->where('quote_id', $quote->id)->where('payment_state', PaymentState::Waiting)->first();

        if ($order !== null) {
            $closing = $by !== null ? $this->close->cancel($order, $by) : $this->closeQuietly($order);

            if ($closing === Closing::Kept) {
                return Withdrawal::BeingWithdrawn;
            }

            if ($closing === Closing::NeedsAttention && ! $this->isPaid($quote)) {
                return Withdrawal::NeedsAttention;
            }

            if ($closing === Closing::Closed && $by !== null) {
                ActivityRecorder::record(ActivityAction::OrderCancelled, $order, 'Order '.$order->number.': cancelled before it was paid, because its quote was withdrawn', $by);
            }
        }

        // Step 3: on the provider's word, or with no page ever opened.
        if ($this->isPaid($quote)) {
            return Withdrawal::Paid;
        }

        if (Order::query()->where('quote_id', $quote->id)->where('payment_state', PaymentState::Waiting)->exists()) {
            // Still waiting after all (another closing was under way).
            return Withdrawal::BeingWithdrawn;
        }

        $quote = Quote::query()->whereKey($quote->id)->firstOrFail();
        $done = $replacing ? $quote->markReplaced() : $quote->withdraw();

        if (! $done) {
            return $this->isPaid($quote) ? Withdrawal::Paid : Withdrawal::NotOpen;
        }

        $request = $quote->request;
        ActivityRecorder::record(ActivityAction::QuoteWithdrawn, $request, $request->inWords().': the quote was withdrawn'.($replacing ? ' to be replaced' : ''), $by);

        if (! $replacing) {
            $this->emails->fromStudio($request, 'withdrawn', 'withdrawn:'.$quote->id, new QuoteWithdrawn($quote));
        }

        return Withdrawal::Withdrawn;
    }

    /**
     * The scheduled run's part (with the payments' reconciliation, each
     * minute): finishes withdrawals that could not be finished when they
     * were asked for, and marks as run out the quotes whose date has
     * passed and that have no payment page open. One quote that fails
     * does not stop the others.
     *
     * @return array{withdrawn: int, waiting: int, ranOut: int}
     */
    public function sweep(): array
    {
        $counts = ['withdrawn' => 0, 'waiting' => 0, 'ranOut' => 0];

        foreach (Quote::query()->where('state', QuoteState::BeingWithdrawn)->orderBy('id')->limit(50)->get() as $quote) {
            try {
                $this->withdraw($quote) === Withdrawal::BeingWithdrawn ? $counts['waiting']++ : $counts['withdrawn']++;
            } catch (Throwable $error) {
                $counts['waiting']++;
                Log::error('A quote that is being withdrawn could not be settled this time.', ['quote' => $quote->id, 'error' => $error::class]);
            }
        }

        foreach (Quote::query()->where('state', QuoteState::Sent)->where('valid_until', '<=', now())->orderBy('id')->limit(200)->get() as $quote) {
            try {
                if ($this->runOut($quote)) {
                    $counts['ranOut']++;
                }
            } catch (Throwable $error) {
                Log::error('A quote past its date could not be marked as run out this time.', ['quote' => $quote->id, 'error' => $error::class]);
            }
        }

        return $counts;
    }

    /**
     * Marks a quote past its date as run out, unless a payment page is
     * still open for it. Under the quote's lock, so no order can be made
     * from it at the same moment (it could not anyway: its date has passed).
     */
    public function runOut(Quote $quote): bool
    {
        try {
            return ShopTransaction::run(function () use ($quote): bool {
                $locked = Quote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();

                if ($locked->state !== QuoteState::Sent || $locked->valid_until->isFuture()) {
                    return false;
                }

                if (Order::query()->where('quote_id', $locked->id)->where('payment_state', PaymentState::Waiting)->exists()) {
                    return false;
                }

                return $locked->expire();
            });
        } catch (ShopBusy) {
            return false;
        }
    }

    /**
     * What the quote says of what was asked for, kept with it: whether it
     * is a commission or a piece from a series, the style and how many.
     * The request's own words at this moment; later changes to the
     * request or the series do not reach it.
     *
     * @return array<string, int|string>
     */
    private static function options(PieceRequest $request): array
    {
        $style = is_string($request->chosen['style'] ?? null) ? trim($request->chosen['style']) : '';

        return array_filter([
            'kind' => $request->kind->value,
            'kind_line' => QuoteDraft::kindLine($request),
            'style' => $request->kind === RequestKind::Series && $style !== '' ? $style : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    private function isPaid(Quote $quote): bool
    {
        return Quote::query()->whereKey($quote->id)->value('state') === QuoteState::Paid;
    }

    private function closeQuietly(Order $order): Closing
    {
        try {
            return $this->close->close($order);
        } catch (ShopBusy) {
            return Closing::Kept;
        }
    }
}
