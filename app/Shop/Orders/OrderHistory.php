<?php

namespace App\Shop\Orders;

use App\Enums\ActivityAction;
use App\Enums\CheckoutState;
use App\Enums\RefundState;
use App\Models\ActivityLogEntry;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderEmail;
use App\Models\OrderItem;
use App\Models\Shipment;
use App\Models\User;
use App\Shop\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * What happened to an order, oldest first, in sentences (plan section
 * 11). Built from what the order itself records, never from the payment
 * provider's messages:
 *
 * - its own times (started, paid, closed unpaid, cancelled), its
 *   checkouts (could not be started, ended by hand), its refunds and what
 *   it says of needing attention;
 * - the emails the site set out to send about it, each with what became
 *   of it: an email withheld on a test site is said to be withheld, never
 *   "emailed" (D-167, D-180);
 * - what people did to it in the studio, from the activity log, which
 *   names the order and never the buyer.
 *
 * No provider's reference, event name or code appears here. Those are
 * under "Details for the person who looks after the site" on the screen.
 */
final class OrderHistory
{
    /** What people do to an order in the studio that only the activity log remembers. */
    private const FROM_THE_LOG = [
        ActivityAction::OrderSent,
        ActivityAction::OrderNotSentAfterAll,
        ActivityAction::OrderPaymentChecked,
        ActivityAction::OrderItemDeclined,
        ActivityAction::OrderItemNotDeclined,
        ActivityAction::OrderPutBackOnSale,
        ActivityAction::OrderBuyerDetailsRemoved,
    ];

    private const EMAILS = [
        'confirmed' => 'the order confirmation',
        'sent' => 'the news that the order was sent',
        'refunded' => 'the news of the refund',
        'cancelled' => 'the news that the order was cancelled',
        'new_order' => 'the news of the new order',
        'attention' => 'the news that the order needs attention',
    ];

    /**
     * @return list<array{at: string, text: string}>
     */
    public static function of(Order $order): array
    {
        /** @var list<array{0: CarbonInterface, 1: int, 2: string}> $lines */
        $lines = [];
        $add = function (?CarbonInterface $at, string $text) use (&$lines): void {
            if ($at !== null) {
                $lines[] = [$at, count($lines), $text];
            }
        };

        $checkouts = $order->checkouts()->get();
        $ended = $checkouts->first(fn (Checkout $checkout): bool => $checkout->state === CheckoutState::Ended);
        $givenBack = $checkouts->contains(fn (Checkout $checkout): bool => $checkout->state === CheckoutState::Closed && $checkout->payment_reference !== null);
        $people = User::query()->whereKey(array_filter([$order->cancelled_by, $order->attention_resolved_by, $ended?->ended_by]))->pluck('name', 'id');
        $who = fn (?int $id): string => $id === null ? 'Someone' : (string) ($people[$id] ?? 'Someone who is no longer here');

        $add($order->created_at, $order->quote_id !== null
            ? 'The buyer started paying for a quote on the website.'
            : 'The order was started on the website.');

        foreach ($checkouts as $checkout) {
            if ($checkout->state === CheckoutState::Failed) {
                $add($checkout->failed_at, 'The payment provider could not open a payment page, so the order ended there. Nothing was charged.');
            }
        }

        $add($order->paid_at, 'The payment provider confirmed the payment of '.Money::cents($order->total_cents)->formatExact().'.');

        if ($ended !== null) {
            $add($ended->ended_at, $who($ended->ended_by).' ended the order by hand: no payment page was ever offered to its buyer. What it held was let go. '
                .'The reason given: “'.$ended->ended_why.'”');
        } elseif ($order->cancelled_at !== null) {
            $add($order->cancelled_at, ($order->cancelled_by !== null ? $who($order->cancelled_by) : 'The buyer')
                .' cancelled the order before it was paid. The payment page was closed and what was on hold was let go.');
        } elseif ($order->not_completed_at !== null && $checkouts->doesntContain(fn (Checkout $checkout): bool => $checkout->state === CheckoutState::Failed)) {
            $add($order->not_completed_at, $givenBack
                ? 'The payment provider confirmed that everything it had taken for this order was returned. The order was closed and what was on hold was let go.'
                : 'The payment page closed without a payment. What was on hold was let go.');
        }

        foreach ($order->refunds()->get() as $refund) {
            $amount = Money::cents($refund->amount_cents)->formatExact();

            match ($refund->state) {
                RefundState::Succeeded => $add($refund->refunded_at ?? $refund->created_at, 'The payment provider confirmed a refund of '.$amount.'.'),
                RefundState::Pending => $add($refund->created_at, 'A refund of '.$amount.' is on its way. The payment provider has not confirmed it yet.'),
                RefundState::Failed => $add($refund->updated_at ?? $refund->created_at, 'A refund of '.$amount.' did not go through.'),
                RefundState::Cancelled => $add($refund->updated_at ?? $refund->created_at, 'A refund of '.$amount.' was cancelled before it went through.'),
            };
        }

        if ($order->attention_reason !== null) {
            $add($order->attention_at, 'The site asked for a person to look at the order: '.lcfirst($order->attention_reason->label()).'.');
            $add($order->attention_resolved_at, $who($order->attention_resolved_by).' marked that as settled: “'.$order->attention_resolution.'”');
        }

        foreach ($order->emails()->get() as $email) {
            $add($email->created_at, self::email($email, self::howMuchWasSent($order, $email)));
        }

        $log = ActivityLogEntry::query()->with('user')
            ->where('subject_type', class_basename($order))->where('subject_id', $order->id)
            ->whereIn('action', self::FROM_THE_LOG)->orderBy('id')->get();

        foreach ($log as $entry) {
            $name = $entry->user_id === null ? 'The site' : ($entry->user->name ?? 'Someone who is no longer here');
            $did = Str::after($entry->summary, ': ');

            $add($entry->created_at, match ($entry->action) {
                ActivityAction::OrderPaymentChecked => $name.' asked the payment provider about the payment again.',
                ActivityAction::OrderBuyerDetailsRemoved => $name.' removed the buyer’s name, email address and postal address from the order.',
                default => $name.' '.$did.'.',
            });
        }

        usort($lines, fn (array $a, array $b): int => [$a[0]->getTimestamp(), $a[1]] <=> [$b[0]->getTimestamp(), $b[1]]);

        return array_map(fn (array $line): array => ['at' => $line[0]->toIso8601String(), 'text' => $line[2]], $lines);
    }

    /**
     * For the email about one parcel: whether it told the buyer that the
     * whole order was sent, part of it, or the rest, as
     * App\Notifications\Shop\OrderSent words it. Worked out from the
     * parcels up to and including this one, so what is said of an
     * earlier parcel does not change when a later one goes.
     *
     * @return 'all'|'part'|'rest'|null Null for any other email, or a parcel that is no longer there.
     */
    private static function howMuchWasSent(Order $order, OrderEmail $email): ?string
    {
        if ($email->kind !== 'sent' || preg_match('/\Ashipment:(\d+)\z/', (string) $email->marker, $found) !== 1) {
            return null;
        }

        $parcels = $order->shipments()->with('items')->orderBy('id')->get();
        $parcel = $parcels->firstWhere('id', (int) $found[1]);

        if ($parcel === null) {
            return null;
        }

        $toSend = $order->items()->get()->reject(fn (OrderItem $item): bool => $item->isDeclined())->modelKeys();
        $inThis = $parcel->items->modelKeys();
        $upToThis = $parcels->where('id', '<=', $parcel->id)->flatMap(fn (Shipment $one): array => $one->items->modelKeys())->unique()->all();

        return match (true) {
            array_diff($toSend, $inThis) === [] => 'all',
            array_diff($toSend, $upToThis) === [] => 'rest',
            default => 'part',
        };
    }

    /**
     * What became of one email, in a sentence.
     *
     * @param  'all'|'part'|'rest'|null  $howMuch  For the news of a parcel: how much of the order it said was sent.
     */
    public static function email(OrderEmail $email, ?string $howMuch = null): string
    {
        $what = match ($email->kind === 'sent' ? $howMuch : null) {
            'part' => 'the news that part of the order was sent',
            'rest' => 'the news that the rest of the order was sent',
            default => self::EMAILS[$email->kind] ?? 'an email about the order',
        };
        $to = $email->recipient === OrderEmails::STUDIO ? 'studio' : 'buyer';

        return match ($email->outcome) {
            OrderEmails::SENT => 'The '.$to.' was emailed '.$what.'.',
            OrderEmails::WITHHELD => 'An email to the '.$to.' was withheld: this test site only writes to listed addresses. It was '.$what.'.',
            OrderEmails::HELD_BACK => 'The '.$to.' was not emailed '.$what.': the day’s limit for emails about orders had been reached.',
            OrderEmails::FAILED => 'The site tried to email the '.$to.' '.$what.', but the email could not be sent.'.($to === 'buyer' ? ' You can write to them yourself.' : ''),
            default => $to === 'studio'
                ? 'The studio was not emailed '.$what.': the site has no contact email address. You can set one in Site settings.'
                : 'The buyer was not emailed '.$what.': the order has no email address for them.',
        };
    }
}
