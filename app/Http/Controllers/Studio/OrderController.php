<?php

namespace App\Http\Controllers\Studio;

use App\Enums\ActivityAction;
use App\Enums\PaymentState;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\Shop\OrderCancelled;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\Closing;
use App\Shop\Checkout\Reconcile;
use App\Shop\Money;
use App\Shop\Orders\Declining;
use App\Shop\Orders\OrderEmails;
use App\Shop\Orders\OrderScreen;
use App\Shop\Orders\OrderStatus;
use App\Shop\Orders\PutBackOnSale;
use App\Shop\Orders\Sending;
use App\Shop\ShopBusy;
use App\Support\ActivityRecorder;
use App\Support\MailNotSent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Orders in the studio (plan section 11), for owners and administrators
 * only (D-164): the list with what needs doing first, and one order with
 * everything that can be done to it.
 *
 * Nothing here decides anything about money. Each action hands over to
 * the service that owns it, and tells her in a sentence what came of it:
 *
 * - "Mark as sent" and "Not sent after all": App\Shop\Orders\Sending.
 * - "Cancel this order" (unpaid), "End this order" (never offered) and
 *   "Check this payment again": App\Shop\Checkout\CloseCheckout and
 *   Reconcile, which close at the payment provider first and change the
 *   order only on its word.
 * - "Mark as settled": Order::resolveAttention(), one conditional update.
 * - "This will not be sent" and its undo: App\Shop\Orders\Declining.
 * - "Put this back on sale": App\Shop\Orders\PutBackOnSale.
 * - The private note: saved when she presses Save, and only if the note
 *   is still what her page showed, so two people do not write over each
 *   other without knowing.
 *
 * There is no refund button: refunds are made in the payment provider's
 * dashboard and shown here when the provider confirms them (D-164).
 *
 * Every action that changes something is written to the activity log
 * with the order's number and never the buyer's name or address.
 */
class OrderController extends Controller
{
    public const PER_PAGE = 25;

    public const NOTE_MAX = 5000;

    public const SETTLED_MAX = 1000;

    public const REASON_MAX = 480;

    /** The flash key the order's page shows as the answer to an action. */
    public const ANSWER = 'orderAnswer';

    public const BUSY = 'The shop was busy with this order at that moment, so nothing was changed. Please try again.';

    public const KEPT = 'The payment page could not be closed just now, so the order is not cancelled and what it holds stays on hold. Nothing is wrong; please try again shortly.';

    public function index(Request $request): Response
    {
        $show = in_array($request->query('show'), OrderStatus::FILTERS, true) ? (string) $request->query('show') : 'open';
        $search = Str::limit(trim((string) $request->string('search')), 100, '');

        $orders = Order::query()->with(['items', 'refunds'])
            // A search looks through every order, whatever is being shown.
            ->when($search !== '', fn (Builder $query) => self::search($query, $search), fn (Builder $query) => OrderStatus::only($query, $show))
            ->orderByRaw(OrderStatus::RANK)
            // What needs doing: the longest-waiting first. The rest: newest first.
            ->orderByRaw(OrderStatus::OLDEST_FIRST_IF_TO_DO)
            ->orderByDesc('orders.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $toDo = Order::query();
        OrderStatus::only($toDo, 'to-do');

        return Inertia::render('studio/orders/index', [
            'orders' => $orders->getCollection()->map(fn (Order $order): array => OrderScreen::row($order))->values()->all(),
            'paging' => [
                'from' => $orders->firstItem(),
                'to' => $orders->lastItem(),
                'total' => $orders->total(),
                'page' => $orders->currentPage(),
                'lastPage' => $orders->lastPage(),
                'previousUrl' => $orders->previousPageUrl(),
                'nextUrl' => $orders->nextPageUrl(),
            ],
            'filters' => ['show' => $show, 'search' => $search],
            'toDo' => $toDo->count(),
            // To tell "none yet" from "none like that".
            'hasAny' => Order::query()->exists(),
        ]);
    }

    public function show(Request $request, Order $order): Response
    {
        return Inertia::render('studio/orders/show', [
            'order' => OrderScreen::detail($order, self::person($request)),
            'limits' => [
                'note' => self::NOTE_MAX,
                'settled' => self::SETTLED_MAX,
                'reason' => self::REASON_MAX,
                'carrier' => Sending::CARRIER_MAX,
                'tracking' => Sending::TRACKING_MAX,
            ],
        ]);
    }

    /** "Mark as sent": one parcel, with the items chosen. */
    public function send(Request $request, Order $order, Sending $sending): RedirectResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['integer', 'distinct'],
            'carrier' => ['nullable', 'string', 'max:'.Sending::CARRIER_MAX],
            'tracking' => ['nullable', 'string', 'max:'.Sending::TRACKING_MAX],
            'tell_buyer' => ['required', 'boolean'],
        ], [
            'items.required' => 'Choose at least one item that is in the parcel.',
            'items.min' => 'Choose at least one item that is in the parcel.',
            'carrier.max' => 'The carrier’s name is too long. Use at most '.Sending::CARRIER_MAX.' characters.',
            'tracking.max' => 'The tracking number is too long. Use at most '.Sending::TRACKING_MAX.' characters.',
        ]);

        try {
            $sent = $sending->markSent($order, array_values(array_map(intval(...), $data['items'])), $data['carrier'] ?? null, $data['tracking'] ?? null, (bool) $data['tell_buyer'], self::person($request));
        } catch (ShopBusy) {
            return self::answer($order, self::BUSY, 'warning');
        }

        if ($sent === null) {
            throw ValidationException::withMessages([
                'items' => 'Those items could not be marked as sent: they are not waiting to be sent any more. Look at the order below to see where it stands.',
            ]);
        }

        return match ($sent['email']) {
            OrderEmails::SENT => self::answer($order, 'Marked as sent. The buyer has been emailed.'),
            OrderEmails::WITHHELD => self::answer($order, 'Marked as sent. '.MailNotSent::words((string) $order->email), 'warning'),
            OrderEmails::HELD_BACK => self::answer($order, 'Marked as sent. The buyer was not emailed, because the day’s limit for emails about orders has been reached. You can write to them yourself.', 'warning'),
            OrderEmails::NO_ADDRESS => self::answer($order, 'Marked as sent. The buyer was not emailed, because the order has no email address for them.', 'warning'),
            default => self::answer($order, 'Marked as sent. The buyer was not emailed, as you chose.'),
        };
    }

    /** "Not sent after all": removes a parcel the studio marked by mistake. */
    public function unsend(Request $request, Order $order, Shipment $shipment, Sending $sending): RedirectResponse
    {
        if ($shipment->order_id !== $order->id) {
            throw new NotFoundHttpException;
        }

        $told = $shipment->buyer_told_at !== null;

        try {
            $taken = $sending->takeBack($order, $shipment, self::person($request));
        } catch (ShopBusy) {
            return self::answer($order, self::BUSY, 'warning');
        }

        if (! $taken) {
            return self::answer($order, 'That parcel could not be taken back. Look at the order below to see where it stands.', 'warning');
        }

        return self::answer($order, 'That parcel is no longer marked as sent, and what was in it is waiting to be sent again.'
            .($told ? ' The buyer was already emailed that it was sent: write to them if they should know.' : ''));
    }

    /**
     * "Cancel this order", for one that has not been paid: the payment
     * page is closed at the provider first, and the order is cancelled
     * only once the provider confirms it.
     */
    public function cancel(Request $request, Order $order, CloseCheckout $close, OrderEmails $emails): RedirectResponse
    {
        $by = self::person($request);

        // Only an order that still waits is cancelled: one whose page has
        // already run out is "not completed", and stays that.
        if (Order::query()->whereKey($order->id)->value('payment_state') !== PaymentState::Waiting) {
            return self::answer($order, 'There was nothing to cancel: this order is not waiting for a payment any more.', 'warning');
        }

        return match ($close->cancel($order, $by)) {
            Closing::Closed => $this->cancelled($order, $by, $emails),
            Closing::Kept => self::answer($order, self::KEPT, 'warning'),
            Closing::Paid => self::answer($order, 'This order turned out to have been paid just now, so it was not cancelled. It is now waiting to be sent. To give the money back, refund it at the payment provider.', 'warning'),
            Closing::NeedsAttention => self::answer($order, 'The order was not cancelled: what the payment provider says about its payment does not add up. See “Needs your attention” below for what to do.', 'warning'),
            Closing::NothingToClose => self::answer($order, 'There was nothing to cancel: this order is not waiting for a payment any more.', 'warning'),
        };
    }

    private function cancelled(Order $order, User $by, OrderEmails $emails): RedirectResponse
    {
        $order = Order::query()->whereKey($order->id)->firstOrFail();
        ActivityRecorder::record(ActivityAction::OrderCancelled, $order, 'Order '.$order->number.': cancelled before it was paid', $by);

        $email = $emails->toBuyer($order, 'cancelled', 'cancelled:'.$order->id, new OrderCancelled($order));
        $done = 'The order is cancelled. Its payment page is closed, and what it held can be bought again.';

        return match ($email) {
            OrderEmails::SENT => self::answer($order, $done.' The buyer has been emailed.'),
            OrderEmails::WITHHELD => self::answer($order, $done.' '.MailNotSent::words((string) $order->email), 'warning'),
            OrderEmails::HELD_BACK => self::answer($order, $done.' The buyer was not emailed, because the day’s limit for emails about orders has been reached.', 'warning'),
            default => self::answer($order, $done.' Nobody was emailed: the site does not know who the buyer was.'),
        };
    }

    /**
     * "End this order": for an unpaid order whose payment page was never
     * offered to its buyer and whose time has passed. Needs a reason, and
     * her word that she has read what it does.
     */
    public function end(Request $request, Order $order, CloseCheckout $close): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:'.self::REASON_MAX],
            'understood' => ['accepted'],
        ], [
            'reason.required' => 'Say in a few words why you are ending this order.',
            'reason.min' => 'Say in a few words why you are ending this order.',
            'reason.max' => 'That is too long. Use at most '.self::REASON_MAX.' characters.',
            'understood.accepted' => 'Tick the box to say you have read what ending the order does.',
        ]);

        $by = self::person($request);

        return match ($close->endUnoffered($order, $by, trim($data['reason']))) {
            Closing::Closed => $this->ended($order, $by),
            Closing::Kept => self::answer($order, 'The order could not be ended just now: either its time has not run out yet, or the shop was busy with it. Nothing was changed; please try again shortly.', 'warning'),
            default => self::answer($order, 'There was nothing to end: this order is not waiting to be set up any more. Look at the order below to see where it stands.', 'warning'),
        };
    }

    private function ended(Order $order, User $by): RedirectResponse
    {
        ActivityRecorder::record(ActivityAction::OrderEnded, $order, 'Order '.$order->number.': ended by hand; no payment page was ever offered', $by);

        return self::answer($order, 'The order is ended, and what it held can be bought again. If a payment for it ever turns up after all, the site will ask you to look at it.');
    }

    /** "Check this payment again": asks the payment provider now. */
    public function check(Request $request, Order $order, Reconcile $reconcile): RedirectResponse
    {
        $before = OrderStatus::of($order->load('items'));
        ActivityRecorder::record(ActivityAction::OrderPaymentChecked, $order, 'Order '.$order->number, self::person($request));

        try {
            $report = $reconcile->order($order);
        } catch (Throwable $error) {
            Log::error('An order\'s payment could not be checked from the studio.', ['order' => $order->number, 'error' => $error::class]);

            return self::answer($order, 'The payment could not be checked just now. Nothing was changed; please try again shortly.', 'warning');
        }

        $order = Order::query()->with('items')->whereKey($order->id)->firstOrFail();
        $after = OrderStatus::of($order);

        if ($after !== $before) {
            return self::answer($order, 'Checked with the payment provider. The order has changed: it is now “'.$after->label().'”. '.$after->nextOnItsPage($order));
        }

        if ($report->unsettled !== []) {
            $why = array_map(
                fn (string $line): string => str_starts_with($line, 'A message from the payment provider')
                    ? 'A message from the payment provider about this order could not be taken in yet; the site keeps trying.'
                    : Str::ucfirst(Str::after($line, 'Order '.$order->number.': ')),
                $report->unsettled,
            );

            return self::answer($order, 'The payment was asked about, but it could not be settled: '.implode(' ', array_unique($why)).' Nothing else was changed.', 'warning');
        }

        return self::answer($order, 'Checked with the payment provider just now. Nothing has changed: the order is still “'.$after->label().'”.');
    }

    /** "Mark as settled": what was done about an order that needed a person. */
    public function settle(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'done' => ['required', 'string', 'min:3', 'max:'.self::SETTLED_MAX],
        ], [
            'done.required' => 'Write a short note of what you did.',
            'done.min' => 'Write a short note of what you did.',
            'done.max' => 'That is too long. Use at most '.self::SETTLED_MAX.' characters.',
        ]);

        $by = self::person($request);
        $reason = $order->attention_reason;

        // One conditional update: two people settling at once do it once.
        if (! $order->resolveAttention($by, trim($data['done']))) {
            return self::answer($order, 'This was already marked as settled.', 'warning');
        }

        ActivityRecorder::record(ActivityAction::OrderAttentionSettled, $order, 'Order '.$order->number.': '.lcfirst((string) $reason?->label()), $by);

        return self::answer($order, 'Marked as settled. Your note is kept in the order’s history.');
    }

    /**
     * The private note, saved when she presses Save. Only if the stored
     * note is still what her page showed: otherwise someone else changed
     * it meanwhile, and she is told instead of writing over it.
     */
    public function note(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:'.self::NOTE_MAX],
            'was' => ['nullable', 'string', 'max:'.self::NOTE_MAX],
        ], [
            'note.max' => 'The note is too long. Use at most '.self::NOTE_MAX.' characters.',
        ]);

        $note = self::noteText($data['note'] ?? null);
        $was = self::noteText($data['was'] ?? null);

        if ($note === $was) {
            return self::answer($order, 'The note is as it was: nothing to save.');
        }

        $saved = Order::query()->whereKey($order->id)
            ->where(fn (Builder $same) => $was === null ? $same->whereNull('studio_note') : $same->where('studio_note', $was))
            ->toBase()->update(['studio_note' => $note, 'updated_at' => now()]) === 1;

        if (! $saved) {
            throw ValidationException::withMessages([
                'note' => 'Someone else changed this note while you were writing, so yours was not saved. Copy what you wrote, reload the page to see theirs, and add yours again.',
            ]);
        }

        ActivityRecorder::record(ActivityAction::OrderNoteSaved, $order, 'Order '.$order->number, self::person($request));

        return self::answer($order, 'The note is saved.');
    }

    /** "This will not be sent", for one item. */
    public function decline(Request $request, Order $order, OrderItem $item, Declining $declining): RedirectResponse
    {
        return $this->declined($request, $order, $item, $declining, true);
    }

    public function undecline(Request $request, Order $order, OrderItem $item, Declining $declining): RedirectResponse
    {
        return $this->declined($request, $order, $item, $declining, false);
    }

    private function declined(Request $request, Order $order, OrderItem $item, Declining $declining, bool $decline): RedirectResponse
    {
        self::mustBelong($order, $item);

        try {
            $changed = $decline
                ? $declining->decline($order, $item, self::person($request))
                : $declining->takeBack($order, $item, self::person($request));
        } catch (ShopBusy) {
            return self::answer($order, self::BUSY, 'warning');
        }

        if (! $changed) {
            return self::answer($order, 'That could not be changed. Look at the order below to see where it stands.', 'warning');
        }

        if (! $decline) {
            return self::answer($order, $item->isMadeToOrder() ? 'That item is waiting to be made and sent again.' : 'That item is waiting to be sent again.');
        }

        // The amount is the order's, as its "Still to refund" line now
        // has it: this item and any other that will not be sent, less
        // what has been given back already.
        $owed = OrderStatus::owedCents(Order::query()->with('items')->whereKey($order->id)->firstOrFail());

        return self::answer($order, 'Marked '.$item->named().' as “'.($item->isMadeToOrder() ? 'will not be made' : 'will not be sent').'”. No money has moved: '
            .($owed > 0
                ? 'refund '.Money::cents($owed)->formatExact().' at the payment provider, and this page will show the refund when the provider confirms it.'
                : 'what has already been refunded covers it.')
            .' The buyer has not been told; write to them yourself.');
    }

    /** "Put this back on sale": a sold original, or the copies of a print. */
    public function putBack(Request $request, Order $order, OrderItem $item, PutBackOnSale $putBack): RedirectResponse
    {
        self::mustBelong($order, $item);

        try {
            $done = $putBack->item($order, $item, self::person($request));
        } catch (ShopBusy) {
            return self::answer($order, self::BUSY, 'warning');
        }

        return $done
            ? self::answer($order, $item->named().' is back on sale: it can be bought again.')
            : self::answer($order, 'That could not be put back on sale. Look at the order below to see where it stands.', 'warning');
    }

    private static function mustBelong(Order $order, OrderItem $item): void
    {
        if ($item->order_id !== $order->id) {
            throw new NotFoundHttpException;
        }
    }

    private static function person(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new NotFoundHttpException;
        }

        return $user;
    }

    /** Line endings made one kind; an empty note is no note. */
    private static function noteText(?string $text): ?string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $text));

        return $text === '' ? null : $text;
    }

    /**
     * Back to the order, with what came of the action in a sentence.
     *
     * @param  'success'|'warning'  $type
     */
    private static function answer(Order $order, string $message, string $type = 'success'): RedirectResponse
    {
        Inertia::flash(self::ANSWER, ['type' => $type, 'message' => $message]);

        return to_route('studio.orders.show', $order->id);
    }

    /**
     * An order's number (with or without its hyphen), or part of the
     * buyer's name or email address.
     *
     * @param  Builder<Order>  $orders
     */
    private static function search(Builder $orders, string $search): void
    {
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
        $digits = (string) preg_replace('/\D+/', '', $search);

        $orders->where(function (Builder $found) use ($like, $digits): void {
            $found->where('orders.number', 'like', $like)
                ->orWhere('orders.name', 'like', $like)
                ->orWhere('orders.email', 'like', $like)
                ->orWhere('orders.shipping_name', 'like', $like);

            if (strlen($digits) >= 4) {
                $found->orWhereRaw("replace(orders.number, '-', '') like ?", ['%'.$digits.'%']);
            }
        });
    }
}
