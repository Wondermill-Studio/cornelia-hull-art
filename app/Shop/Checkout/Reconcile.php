<?php

namespace App\Shop\Checkout;

use App\Enums\AttentionReason;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Payments\Exceptions\CheckoutNotFound;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\Gateways;
use App\Shop\Announcements;
use App\Shop\ShopBusy;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * The reconciliation run (plan section 6): everything that should have
 * been settled by a request or a message and was not. Run each minute by
 * the scheduler (`shop:reconcile`), and for one order from the studio
 * ("Check this payment again").
 *
 * 0. Delivers what is still to be told about orders (App\Shop\Announcements):
 *    what a process that stopped, or a queue that could not be written,
 *    left undelivered.
 * 1. Applies every stored message that was never applied and whose turn
 *    has come (one that keeps failing is tried less and less often).
 * 2. Settles every checkout that has stayed "starting" for longer than a
 *    visitor's own retry would leave it: the visitor is taken to have
 *    given up, so its page is recovered with its key and closed.
 * 3. Closes every open checkout whose closing time, and a margin, have
 *    passed; one that turns out to have been paid is applied as paid.
 * 4. Asks again, slowly, about orders paid in the last
 *    `shop.reconcile.refund_window_days`: each at most once in
 *    `refund_check_hours`, a few per run. A refund or a dispute whose
 *    message never came is found this way.
 * 5. Reports what it could not settle, and does nothing about it: what an
 *    order holds is never given up because the gateway could not be asked.
 *
 * Every message and every checkout is handled on its own: whatever one of
 * them throws is reported and the run goes on with the next. And a run is
 * bounded (`shop.reconcile.max_seconds`, `max_asks`): when the gateway is
 * slow or down it stops taking up new work and leaves the rest to the next
 * run, so that runs never outlast the scheduler's guard against two at
 * once and pile up. Each checkout is noted as asked about before the
 * gateway is asked, so one that cannot be asked about goes to the back of
 * the line instead of standing in front of the others for ever.
 *
 * It decides nothing itself. Every change is ApplyPayment's, under the
 * order's lock and conditional on the state it starts from, so a run can
 * overlap another run, a webhook or a visitor's retry: whoever comes
 * second finds the change made and makes none. No transaction is open
 * while the gateway is asked. Each run takes up a limited number of each
 * kind (`shop.reconcile.batch`), least recently checked first, and leaves
 * the rest to the next.
 */
final class Reconcile
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly ApplyPayment $payments,
        private readonly StartCheckout $start,
        private readonly CloseCheckout $close,
        private readonly ReceiveMessage $messages,
    ) {}

    /** When this run began, for its limit of time: the machine's own clock, which tests do not move. */
    private float $began = 0.0;

    private int $asked = 0;

    public function run(?int $batch = null): ReconcileReport
    {
        $batch = max(1, $batch ?? (int) config('shop.reconcile.batch'));
        $report = new ReconcileReport;
        $this->began = microtime(true);
        $this->asked = 0;

        Announcements::deliverPending();

        $this->each($report, 'the stored messages could not be read', fn () => PaymentEvent::query()->whereNull('applied_at')
            // A message this young is being applied by the request that
            // received it. Those that have failed least are taken first, so
            // that one which never applies does not stand in front of the rest.
            ->where('received_at', '<=', now()->subSeconds((int) config('shop.reconcile.message_grace_seconds')))
            ->where(fn (Builder $due) => $due->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('attempts')->orderBy('received_at')->orderBy('id')
            ->limit($batch)->get(), fn (PaymentEvent $message) => $this->settleMessage($message, $report));

        $this->each($report, 'the checkouts being set up could not be read', fn () => $this->leastRecentlyChecked(Checkout::query()->starting()
            ->where('created_at', '<=', now()->subMinutes((int) config('shop.checkout.give_up_minutes'))))
            ->limit($batch)->get(), fn (Checkout $checkout) => $this->closeUnpaid($checkout, $report));

        $this->each($report, 'the open checkouts could not be read', fn () => $this->leastRecentlyChecked(Checkout::query()
            ->openPast(now()->subMinutes((int) config('shop.checkout.close_margin_minutes'))))
            ->limit($batch)->get(), fn (Checkout $checkout) => $this->closeUnpaid($checkout, $report));

        $this->each($report, 'the paid checkouts could not be read', fn () => Checkout::query()
            ->where('state', CheckoutState::Paid)->whereNotNull('gateway_reference')
            ->where('paid_at', '>=', now()->subDays(max(1, (int) config('shop.reconcile.refund_window_days'))))
            ->where(fn (Builder $due) => $due->whereNull('last_checked_at')
                ->orWhere('last_checked_at', '<=', now()->subHours(max(1, (int) config('shop.reconcile.refund_check_hours')))))
            ->orderByRaw('last_checked_at is not null')->orderBy('last_checked_at')->orderBy('id')
            ->limit(max(1, min($batch, (int) config('shop.reconcile.refund_batch'))))->get(), fn (Checkout $checkout) => $this->askAgain($checkout, $report));

        // A checkout that closed with a payment noted: a payment that did
        // not add up and was given back, or one attempted on a page that
        // then ran out. Asked about for as long as a paid one, in case a
        // refund turns or money arrives after all.
        $this->each($report, 'the closed checkouts with a payment could not be read', fn () => Checkout::query()
            ->where('state', CheckoutState::Closed)->whereNotNull('gateway_reference')->whereNotNull('payment_reference')
            ->where('closed_at', '>=', now()->subDays(max(1, (int) config('shop.reconcile.refund_window_days'))))
            ->where(fn (Builder $due) => $due->whereNull('last_checked_at')
                ->orWhere('last_checked_at', '<=', now()->subHours(max(1, (int) config('shop.reconcile.refund_check_hours')))))
            ->orderByRaw('last_checked_at is not null')->orderBy('last_checked_at')->orderBy('id')
            ->limit(max(1, min($batch, (int) config('shop.reconcile.refund_batch'))))->get(), fn (Checkout $checkout) => $this->askAgain($checkout, $report));

        Announcements::deliverPending();

        return $report;
    }

    /**
     * Check one order's payment again, now: apply its stored messages,
     * recover a page that was never recorded, and ask the gateway where
     * its checkout stands (paid, closed, refunded, disputed). A page that
     * is still open is closed only if its time has come. For a checkout
     * the studio ended, the gateway is asked once more whether a page
     * exists after all; a payment found on one needs attention.
     */
    public function order(Order $order): ReconcileReport
    {
        $report = new ReconcileReport;
        $checkouts = Checkout::query()->where('order_id', $order->id)->orderBy('id')->get();
        $references = $checkouts->pluck('gateway_reference')->filter()->values()->all();
        $payments = $checkouts->pluck('payment_reference')->filter()->values()->all();

        if ($references !== [] || $payments !== []) {
            // A message names the checkout or the payment: found by either.
            $waiting = PaymentEvent::query()->whereNull('applied_at')
                ->where(fn (Builder $named) => $named->whereIn('reference', $references)->orWhereIn('payment_reference', $payments))
                ->orderBy('received_at')->orderBy('id')->get();

            foreach ($waiting as $message) {
                $this->settleMessage($message, $report);
            }
        }

        foreach ($checkouts as $checkout) {
            $checkout = Checkout::query()->whereKey($checkout->id)->firstOrFail();

            if ($checkout->state === CheckoutState::Starting) {
                match ($this->start->open($order, $checkout)) {
                    Opening::Opened => $report->recovered++,
                    Opening::Refused => $report->closed++,
                    Opening::Unknown => $report->unsettled[] = $this->line($order, 'its payment page could not be recovered: the payment provider did not answer'),
                };

                continue;
            }

            if ($checkout->state === CheckoutState::Ended) {
                $this->start->lookForPageOfEnded($order, $checkout);
            }

            $closedWithAPayment = $checkout->state === CheckoutState::Closed && $checkout->payment_reference !== null;

            if ((! $closedWithAPayment && ! in_array($checkout->state, [CheckoutState::Open, CheckoutState::Paid, CheckoutState::Ended], true)) || $checkout->gateway_reference === null) {
                continue;
            }

            $due = $checkout->state === CheckoutState::Open
                && $checkout->closes_at->lessThanOrEqualTo(now()->subMinutes((int) config('shop.checkout.close_margin_minutes')));

            if ($due) {
                $this->closeUnpaid($checkout, $report);

                continue;
            }

            $this->askAgain($checkout, $report);
        }

        Announcements::deliverPending();

        return $report;
    }

    /**
     * Check one order against the gateway because somebody is waiting to
     * know: the buyer, back from the payment page before the gateway's
     * message has arrived (work package 4 calls this from her order's
     * page). The same code as every other check, at most
     * `shop.reconcile.on_demand_per_minute` times a minute for one order,
     * whoever asks; beyond that nothing is asked and the order is
     * answered as the site has it.
     *
     * @return Order The order as it stands afterwards.
     */
    public function checkNow(Order $order): Order
    {
        $order = Order::query()->whereKey($order->id)->firstOrFail();
        $key = 'shop-check-order|'.$order->id;

        // Nothing to learn about an order that is settled either way.
        if ($order->payment_state !== PaymentState::Waiting || RateLimiter::tooManyAttempts($key, max(1, (int) config('shop.reconcile.on_demand_per_minute')))) {
            return $order;
        }

        RateLimiter::hit($key, 60);

        try {
            $this->order($order);
        } catch (Throwable $error) {
            Log::error('An order\'s payment could not be checked on demand.', ['order' => $order->number, 'error' => $error::class]);
        }

        return Order::query()->whereKey($order->id)->firstOrFail();
    }

    /**
     * Take up each of what a query finds, one at a time, until the run's
     * limits are reached. Whatever one of them throws, or the query does,
     * is reported, and the run goes on.
     *
     * @template TRow
     *
     * @param  Closure(): iterable<TRow>  $find
     * @param  Closure(TRow): void  $handle
     */
    private function each(ReconcileReport $report, string $ifUnreadable, Closure $find, Closure $handle): void
    {
        try {
            $rows = $find();
        } catch (Throwable $error) {
            Log::error('The reconciliation run could not read part of its work.', ['error' => $error::class]);
            $report->unsettled[] = ucfirst($ifUnreadable).' ('.class_basename($error).').';

            return;
        }

        foreach ($rows as $row) {
            if (microtime(true) - $this->began >= (float) config('shop.reconcile.max_seconds')
                || $this->asked >= (int) config('shop.reconcile.max_asks')) {
                $report->stoppedEarly = true;

                return;
            }

            $this->asked++;

            try {
                $handle($row);
            } catch (Throwable $error) {
                // Not the error's own words, which may quote what was being written.
                Log::error('The reconciliation run failed on one row and went on.', [
                    'error' => $error::class,
                    'at' => basename($error->getFile()).':'.$error->getLine(),
                ]);
                $report->unsettled[] = 'The site failed while checking one payment ('.class_basename($error).'); it will be tried again.';
            }
        }
    }

    /**
     * Ask the gateway where a checkout that is open, paid or ended stands
     * now, and apply what it says: a payment, a closing, a refund, a
     * dispute.
     */
    private function askAgain(Checkout $checkout, ReconcileReport $report): void
    {
        $order = Order::query()->whereKey($checkout->order_id)->firstOrFail();
        $checkout->touchChecked();

        try {
            $facts = $this->gateways->named($checkout->gateway)->facts((string) $checkout->gateway_reference);
            $applied = $this->payments->apply($checkout->gateway, $facts);
        } catch (CheckoutNotFound) {
            Announcements::attention($order, AttentionReason::PageNotFound, 'The payment provider says it has no record of this order\'s '
                .'payment page, though the site recorded one. Nothing on the order was changed. '
                .'This usually means the site is using different keys or a different account than when the order was placed.');
            $report->unsettled[] = $this->line($order, 'the payment provider says it has no record of its payment page; it needs your attention');

            return;
        } catch (GatewayUnreachable|GatewayNotAvailable) {
            $report->unsettled[] = $this->line($order, 'the payment provider could not be asked about it');

            return;
        } catch (ShopBusy) {
            $report->unsettled[] = $this->line($order, 'the shop was busy with it at that moment; it will be tried again');

            return;
        }

        $this->count($applied, $order, $report);
    }

    private function settleMessage(PaymentEvent $message, ReconcileReport $report): void
    {
        // Never throws (ReceiveMessage::settle()); and if it ever did, each() goes on.
        if ($this->messages->settle($message)) {
            $report->messagesApplied++;

            return;
        }

        $report->unsettled[] = sprintf(
            'A message from the payment provider (%s, received %s) is not applied yet: %s',
            $message->kind->value,
            $message->received_at->toDateTimeString(),
            (string) $message->last_error,
        );
    }

    /**
     * One checkout's failure (a lock held too long by another request, say)
     * is reported and left for the next run; the rest of this run goes on.
     */
    private function closeUnpaid(Checkout $checkout, ReconcileReport $report): void
    {
        $order = Order::query()->whereKey($checkout->order_id)->firstOrFail();

        try {
            // Before anything can fail: it has had its turn.
            $checkout->touchChecked();
            $closing = $this->close->close($order);
        } catch (Throwable $error) {
            // Not the error's own words, which may quote what was being written.
            Log::error('An order\'s payment could not be checked.', [
                'order' => $order->number,
                'error' => $error::class,
                'at' => basename($error->getFile()).':'.$error->getLine(),
            ]);
            $report->unsettled[] = $this->line($order, 'the site failed while checking it ('.class_basename($error).'); it will be tried again');

            return;
        }

        match ($closing) {
            Closing::Closed => $report->closed++,
            Closing::Paid => $report->paid++,
            Closing::NothingToClose => null,
            Closing::NeedsAttention => $report->unsettled[] = $this->line($order, 'what the payment provider says does not add up; it needs your attention'),
            Closing::Kept => $report->unsettled[] = $this->line($order, 'the payment provider could not be asked to close its payment page; what it holds is kept'),
        };
    }

    private function count(Applied $applied, Order $order, ReconcileReport $report): void
    {
        match ($applied) {
            Applied::Paid => $report->paid++,
            Applied::Closed => $report->closed++,
            Applied::NeedsAttention => $report->unsettled[] = $this->line($order, 'what the payment provider says does not add up; it needs your attention'),
            Applied::UnknownCheckout => $report->unsettled[] = $this->line($order, 'the payment provider answered about a different payment page'),
            Applied::Refunded => $report->refunded++,
            Applied::NoChange => null,
        };
    }

    private function line(Order $order, string $what): string
    {
        return 'Order '.$order->number.': '.$what.'.';
    }

    /**
     * Those to ask about now, least recently asked first. One that has
     * stayed unsettled past the time at which it was brought to the
     * studio's attention is asked about less often
     * (`shop.reconcile.slow_retry_minutes`), not each minute for ever.
     *
     * @param  Builder<Checkout>  $checkouts
     * @return Builder<Checkout>
     */
    private function leastRecentlyChecked(Builder $checkouts): Builder
    {
        $recent = now()->subMinutes((int) config('shop.checkout.attention_after_minutes'));
        $slowly = now()->subMinutes((int) config('shop.reconcile.slow_retry_minutes'));

        return $checkouts
            ->where(fn (Builder $due) => $due->whereNull('last_checked_at')
                ->orWhere('closes_at', '>', $recent)
                ->orWhere('last_checked_at', '<=', $slowly))
            ->orderByRaw('last_checked_at is not null')->orderBy('last_checked_at')->orderBy('id');
    }
}
