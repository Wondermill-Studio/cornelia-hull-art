<?php

namespace App\Shop\Checkout;

use App\Enums\CheckoutState;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Exceptions\GatewayUnreachable;
use App\Payments\Gateways;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The reconciliation run (plan section 6): everything that should have
 * been settled by a request or a message and was not. Run each minute by
 * the scheduler (`shop:reconcile`), and for one order from the studio
 * ("Check this payment again").
 *
 * 1. Applies every stored message that was never applied.
 * 2. Settles every checkout that has stayed "starting" for longer than a
 *    visitor's own retry would leave it: the visitor is taken to have
 *    given up, so its page is recovered with its key and closed.
 * 3. Closes every open checkout whose closing time, and a margin, have
 *    passed; one that turns out to have been paid is applied as paid.
 * 4. Reports what it could not settle, and does nothing about it: what an
 *    order holds is never given up because the gateway could not be asked.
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

    public function run(?int $batch = null): ReconcileReport
    {
        $batch = max(1, $batch ?? (int) config('shop.reconcile.batch'));
        $report = new ReconcileReport;

        // A message this young is being applied by the request that
        // received it. Those that have failed least are taken first, so
        // that one which never applies does not stand in front of the rest.
        $waiting = PaymentEvent::query()->whereNull('applied_at')
            ->where('received_at', '<=', now()->subSeconds((int) config('shop.reconcile.message_grace_seconds')))
            ->orderBy('attempts')->orderBy('received_at')->orderBy('id')
            ->limit($batch)->get();

        foreach ($waiting as $message) {
            $this->settleMessage($message, $report);
        }

        $givenUp = $this->leastRecentlyChecked(Checkout::query()->starting()
            ->where('created_at', '<=', now()->subMinutes((int) config('shop.checkout.give_up_minutes'))))
            ->limit($batch)->get();

        foreach ($givenUp as $checkout) {
            $this->closeUnpaid($checkout, $report);
        }

        $due = $this->leastRecentlyChecked(Checkout::query()
            ->openPast(now()->subMinutes((int) config('shop.checkout.close_margin_minutes'))))
            ->limit($batch)->get();

        foreach ($due as $checkout) {
            $this->closeUnpaid($checkout, $report);
        }

        return $report;
    }

    /**
     * Check one order's payment again, now: apply its stored messages,
     * recover a page that was never recorded, and ask the gateway where
     * its checkout stands (paid, closed, refunded). A page that is still
     * open is closed only if its time has come.
     */
    public function order(Order $order): ReconcileReport
    {
        $report = new ReconcileReport;
        $checkouts = Checkout::query()->where('order_id', $order->id)->orderBy('id')->get();
        $references = $checkouts->pluck('gateway_reference')->filter()->values()->all();

        if ($references !== []) {
            $waiting = PaymentEvent::query()->whereNull('applied_at')->whereIn('reference', $references)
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

            if (! in_array($checkout->state, [CheckoutState::Open, CheckoutState::Paid], true) || $checkout->gateway_reference === null) {
                continue;
            }

            $due = $checkout->state === CheckoutState::Open
                && $checkout->closes_at->lessThanOrEqualTo(now()->subMinutes((int) config('shop.checkout.close_margin_minutes')));

            if ($due) {
                $this->closeUnpaid($checkout, $report);

                continue;
            }

            try {
                $facts = $this->gateways->named($checkout->gateway)->facts($checkout->gateway_reference);
            } catch (GatewayUnreachable|GatewayNotAvailable) {
                $checkout->touchChecked();
                $report->unsettled[] = $this->line($order, 'the payment provider could not be asked about it');

                continue;
            }

            $checkout->touchChecked();
            $this->count($this->payments->apply($checkout->gateway, $facts), $order, $report);
        }

        return $report;
    }

    private function settleMessage(PaymentEvent $message, ReconcileReport $report): void
    {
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
            Applied::Refunded, Applied::NoChange => null,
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
