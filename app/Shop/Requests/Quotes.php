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
use App\Models\User;
use App\Notifications\Shop\Requests\QuoteInvitation;
use App\Notifications\Shop\Requests\QuoteWithdrawn;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Gateways;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\Closing;
use App\Shop\ShopBusy;
use App\Shop\ShopTransaction;
use App\Support\ActivityRecorder;
use App\Support\SiteSettings;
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

        $request = PieceRequest::query()->with('quotes')->whereKey($request->id)->firstOrFail();
        $draft = QuoteDraft::of($request);

        if ($draft === null) {
            $last = $request->lastQuote();

            return $last !== null && $last->state->isLive() ? new Sending(Sending::ALREADY_SENT, $last) : new Sending(Sending::NOT_READY);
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
                ? new Sending(Sending::ALREADY_SENT, $last)
                : new Sending(Sending::NOT_READY);
        }

        [$quote, $token] = $written;
        $replaces = $earlier !== null || $request->quotes->isNotEmpty();
        $earlier?->noteReplacement($quote);

        $request = PieceRequest::query()->whereKey($request->id)->firstOrFail();
        $email = $this->emails->fromStudio($request, 'invitation', 'invitation:'.$quote->id, new QuoteInvitation($quote, $token, $replaces));
        ActivityRecorder::record(ActivityAction::QuoteSent, $request, $request->inWords().': a quote was sent'.($replaces ? ', replacing the earlier one' : ''), $by);

        return new Sending(Sending::SENT, $quote, $token, $email, replaced: $replaces);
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
