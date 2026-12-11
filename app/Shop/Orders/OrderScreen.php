<?php

namespace App\Shop\Orders;

use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\PhotoState;
use App\Enums\SendingState;
use App\Enums\StudioPermission;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Photograph;
use App\Models\Refund;
use App\Models\Shipment;
use App\Models\User;
use App\Shop\Money;
use App\Shop\ShopAddresses;
use Illuminate\Support\Str;

/**
 * An order as the studio's screens show it (plan section 11): the row of
 * the list, and everything on the order's own page. Words, not codes:
 * one plain status with what to do next (OrderStatus), each item's own
 * state, the address ready to copy onto a label, the history in
 * sentences (OrderHistory), and, when the order needs a person, the
 * explanation (AttentionGuide).
 *
 * Which actions are offered is decided here from where the order stands,
 * so the screen never offers one that the service behind it would refuse
 * (each service decides again when it is pressed).
 *
 * Whatever the payment provider calls things stays in `technical`, which
 * the screen keeps folded away under "Details for the person who looks
 * after the site".
 */
final class OrderScreen
{
    /**
     * A row of the list. Expects `items` loaded.
     *
     * @return array<string, mixed>
     */
    public static function row(Order $order): array
    {
        $status = OrderStatus::of($order);
        $first = $order->items->first();
        $more = $order->items->count() - 1;

        return [
            'id' => $order->id,
            'number' => $order->number,
            'at' => $order->created_at?->toIso8601String(),
            'buyer' => $order->name,
            'what' => $first === null ? '' : $first->title.' ('.mb_strtolower($first->kindInWords()).')'
                .($more > 0 ? ' and '.$more.' more' : ''),
            'total' => Money::cents($order->total_cents)->formatExact(),
            'status' => ['key' => $status->value, 'label' => $status->label(), 'next' => $status->next($order)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(Order $order, User $viewer): array
    {
        $order->load(['items.artwork.photographs', 'items.photograph', 'shipments.items', 'shipments.creator', 'refunds']);

        $status = OrderStatus::of($order);
        $paid = $order->payment_state->wasPaid();
        $refunded = $paid ? $order->refundedCents() : 0;
        $checkouts = $order->checkouts()->get();
        $open = in_array($order->payment_state, [PaymentState::Paid, PaymentState::PartlyRefunded], true);
        $mayEditArtwork = $viewer->holds(StudioPermission::ManageArtwork);

        return [
            'id' => $order->id,
            'number' => $order->number,
            'at' => $order->created_at?->toIso8601String(),
            'status' => ['key' => $status->value, 'label' => $status->label(), 'next' => $status->nextOnItsPage($order)],
            'payment' => self::paymentInWords($order, $refunded, $status),
            'sending' => self::sendingInWords($order),
            'lines' => array_values($order->items->map(fn (OrderItem $item): array => [
                'id' => $item->id,
                'title' => $item->title,
                'detail' => $item->kindInWords(),
                'quantity' => $item->quantity,
                'unitPrice' => Money::cents($item->unit_price_cents)->formatExact(),
                'total' => Money::cents($item->lineTotalCents())->formatExact(),
                // Plain text, as the buyer wrote it; the page escapes it.
                'note' => $item->customer_note,
                'toMake' => $item->isMadeToOrder(),
                'leadTime' => $item->leadTime(),
                // Paid from a quote: what was agreed, as the quote said it.
                'agreed' => $item->agreed(),
                'state' => self::itemState($order, $item),
                'image' => self::picture($item),
                'pieceUrl' => $mayEditArtwork && $item->artwork !== null && ! $item->artwork->trashed()
                    ? route('studio.artwork.edit', $item->artwork->id)
                    : null,
                'canSend' => $open && ! $item->isDeclined() && $item->sending_state === SendingState::ToSend,
                'canDecline' => $canDecline = $open && ! $item->isDeclined() && $item->sending_state !== SendingState::Sent,
                // What saying so would leave to refund, for the question
                // to name before she answers it: null when what was
                // already refunded covers this item too.
                'owedIfDeclined' => $canDecline && ($after = OrderStatus::owedCentsIfDeclined($order, $item)) > 0
                    ? Money::cents($after)->formatExact()
                    : null,
                'canUndecline' => $open && $item->isDeclined(),
                'canPutBack' => PutBackOnSale::allows($order, $item),
            ])->all()),
            'totals' => [
                'subtotal' => Money::cents($order->subtotal_cents)->formatExact(),
                'shipping' => Money::cents($order->shipping_cents)->formatExact(),
                'tax' => $order->tax_cents > 0 ? Money::cents($order->tax_cents)->formatExact() : null,
                'total' => Money::cents($order->total_cents)->formatExact(),
                'refunded' => $refunded > 0 ? Money::cents($refunded)->formatExact() : null,
                'owed' => ($owed = OrderStatus::owedCents($order)) > 0 && $open ? Money::cents($owed)->formatExact() : null,
            ],
            'buyer' => [
                'name' => $order->name,
                'email' => $order->email,
                'removed' => $order->buyer_details_removed_at !== null,
                'address' => self::address($order),
                // Her own page for the order, to send her if she lost it.
                'page' => ShopAddresses::order($order),
            ],
            'shipments' => array_values($order->shipments->map(fn (Shipment $shipment): array => [
                'id' => $shipment->id,
                'at' => $shipment->sent_at?->toIso8601String(),
                'by' => $shipment->creator?->name,
                'carrier' => $shipment->carrier,
                'tracking' => $shipment->tracking_number,
                'items' => array_values($shipment->items->map(fn (OrderItem $item): string => $item->title.' ('.mb_strtolower($item->kindInWords()).')')->all()),
                'buyerTold' => $shipment->buyer_told_at !== null,
                'canTakeBack' => $shipment->canBeTakenBack(),
            ])->all()),
            // Made from a quote: the way back to the request it answers.
            'request' => $order->quote_id !== null && ($quote = $order->quote) !== null ? [
                'title' => $quote->request->inWords(),
                'url' => route('studio.requests.show', $quote->request_id),
            ] : null,
            'history' => OrderHistory::of($order),
            'note' => (string) $order->studio_note,
            'attention' => $order->needsAttention() ? [
                ...(array) AttentionGuide::for($order),
                'at' => $order->attention_at?->toIso8601String(),
            ] : null,
            'can' => [
                'send' => $open && $order->items->contains(fn (OrderItem $item): bool => ! $item->isDeclined() && $item->sending_state === SendingState::ToSend),
                'cancel' => $order->payment_state === PaymentState::Waiting && ! OrderStatus::cancelWaitsForAttention($order),
                'end' => self::canBeEnded($order, $checkouts->all()),
                'check' => $checkouts->isNotEmpty(),
            ],
            // Said in place of "Cancel this order" while cancelling would
            // be refused whatever she did (OrderStatus::NOT_CANCELLED_WHILE).
            'cannotCancel' => OrderStatus::cancelWaitsForAttention($order)
                ? 'This order cannot be cancelled here while its payment does not add up: the payment provider’s record has to be put right first. '
                    .'Follow the steps under “Needs your attention” above. If money was taken and is refunded there, the site closes the order by itself.'
                : null,
            'technical' => self::technical($order, $checkouts->all()),
        ];
    }

    /**
     * Whether "End this order" is offered: exactly when
     * CloseCheckout::endUnoffered() would do it.
     *
     * @param  array<int, Checkout>  $checkouts
     */
    public static function canBeEnded(Order $order, array $checkouts): bool
    {
        if ($order->payment_state !== PaymentState::Waiting) {
            return false;
        }

        $unsettled = collect($checkouts)
            ->filter(fn (Checkout $checkout): bool => in_array($checkout->state, [CheckoutState::Starting, CheckoutState::Open], true))
            ->sortByDesc('id')->first();

        return $unsettled !== null
            && $unsettled->state === CheckoutState::Starting
            && $unsettled->closes_at->lessThanOrEqualTo(now()->subMinutes((int) config('shop.checkout.close_margin_minutes')));
    }

    private static function paymentInWords(Order $order, int $refundedCents, OrderStatus $status): string
    {
        $total = Money::cents($order->total_cents)->formatExact();

        return match ($order->payment_state) {
            // An order that needs a person may have been paid at the
            // provider without the site knowing: it says only what it has.
            PaymentState::Waiting => $status === OrderStatus::Attention ? 'Not marked as paid.' : 'Not paid yet.',
            PaymentState::Paid => 'Paid: '.$total.'.',
            PaymentState::PartlyRefunded => 'Paid: '.$total.'. Refunded so far: '.Money::cents($refundedCents)->formatExact().'.',
            PaymentState::Refunded => 'Paid, and refunded in full ('.$total.').',
            PaymentState::NotCompleted => $order->isCancelled() ? 'Never paid: the order was cancelled.' : 'Never paid: the payment page closed without a payment.',
        };
    }

    private static function sendingInWords(Order $order): string
    {
        if (! $order->payment_state->wasPaid()) {
            return 'Nothing to send.';
        }

        $toSend = $order->items->filter(fn (OrderItem $item): bool => ! $item->isDeclined());
        $sent = $toSend->filter(fn (OrderItem $item): bool => $item->sending_state === SendingState::Sent)->count();
        $someDeclined = $toSend->count() < $order->items->count();

        return match (true) {
            $toSend->isEmpty() => 'Nothing to send: nothing in the order will be sent.',
            $sent === $toSend->count() => $someDeclined ? 'Everything else has been sent.' : 'Everything has been sent.',
            $sent === 0 => 'Nothing has been sent yet.',
            default => $sent.' of '.$toSend->count().' items '.($sent === 1 ? 'has' : 'have').' been sent.',
        };
    }

    /**
     * @return array{key: string, label: string}
     */
    private static function itemState(Order $order, OrderItem $item): array
    {
        return match (true) {
            $item->isDeclined() => ['key' => 'declined', 'label' => $item->isMadeToOrder() ? 'Will not be made' : 'Will not be sent'],
            $item->sending_state === SendingState::Sent => ['key' => 'sent', 'label' => 'Sent'],
            $item->sending_state === SendingState::ToSend && $order->payment_state->wasPaid() => ['key' => 'to_send', 'label' => $item->isMadeToOrder() ? 'To make, then send' : 'To send'],
            default => ['key' => 'not_yet', 'label' => $order->payment_state === PaymentState::Waiting ? 'Not paid yet' : 'Not paid'],
        };
    }

    /**
     * The address as it goes on a label: one part to a line.
     *
     * @return array{lines: list<string>, text: string}|null
     */
    private static function address(Order $order): ?array
    {
        $place = trim(implode(' ', array_filter([
            trim(implode(', ', array_filter([$order->shipping_city, $order->shipping_state]))),
            $order->shipping_postal_code,
        ])));

        $lines = array_values(array_filter([
            $order->shipping_name ?? $order->name,
            $order->shipping_line1,
            $order->shipping_line2,
            $place !== '' ? $place : null,
            $order->shipping_country === 'US' ? 'United States' : $order->shipping_country,
        ], fn (?string $part): bool => $part !== null && trim($part) !== ''));

        if ($order->shipping_line1 === null && $place === '') {
            return null;
        }

        return ['lines' => $lines, 'text' => implode("\n", $lines)];
    }

    /**
     * A small picture of what the item is, whole (never cropped): the
     * photograph a print reproduces, otherwise the piece's first.
     *
     * @return array{url: string, width: int, height: int}|null
     */
    private static function picture(OrderItem $item): ?array
    {
        $piece = $item->artwork;

        if ($piece === null || $piece->trashed()) {
            return null;
        }

        $usable = fn (?Photograph $photo): bool => $photo !== null && ! $photo->trashed()
            && $photo->state === PhotoState::Live && $photo->hasSizes() && isset($photo->sizes['thumbnail']);

        $photo = $usable($item->photograph) && $item->photograph?->artwork_id === $piece->id
            ? $item->photograph
            : $piece->photographs->first($usable);

        if ($photo === null) {
            return null;
        }

        return [
            'url' => route('studio.artwork.photos.size', ['artwork' => $piece->id, 'photo' => $photo->id, 'size' => 'thumbnail']),
            'width' => (int) $photo->sizes['thumbnail']['width'],
            'height' => (int) $photo->sizes['thumbnail']['height'],
        ];
    }

    /**
     * For the person who looks after the site: what the payment provider
     * calls things. Folded away on the screen.
     *
     * @param  array<int, Checkout>  $checkouts
     * @return list<array{label: string, value: string}>
     */
    private static function technical(Order $order, array $checkouts): array
    {
        $rows = [];

        foreach ($checkouts as $checkout) {
            $rows[] = ['label' => 'Payment provider', 'value' => Str::ucfirst($checkout->gateway)];
            $rows[] = ['label' => 'Payment page', 'value' => $checkout->state->label().($checkout->failure_code !== null ? ' ('.$checkout->failure_code->value.')' : '')];
            $rows[] = ['label' => 'Payment page reference', 'value' => $checkout->gateway_reference ?? 'None recorded'];

            if ($checkout->payment_reference !== null) {
                $rows[] = ['label' => 'Payment reference', 'value' => $checkout->payment_reference];
            }

            if ($checkout->last_checked_at !== null) {
                $rows[] = ['label' => 'Last asked about', 'value' => $checkout->last_checked_at->toDayDateTimeString()];
            }
        }

        foreach ($order->refunds as $refund) {
            /** @var Refund $refund */
            $rows[] = ['label' => 'Refund reference', 'value' => ($refund->gateway_reference ?? 'None').' ('.$refund->state->label().')'];
        }

        if ($order->attention_reason !== null) {
            $rows[] = ['label' => 'Reason code', 'value' => $order->attention_reason->value];

            if (AttentionGuide::noteIsTechnical($order->attention_reason) && filled($order->attention_note)) {
                $rows[] = ['label' => 'What the site recorded', 'value' => (string) $order->attention_note];
            }
        }

        return $rows;
    }
}
