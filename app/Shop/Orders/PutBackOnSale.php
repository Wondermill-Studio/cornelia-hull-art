<?php

namespace App\Shop\Orders;

use App\Enums\ActivityAction;
use App\Enums\OrderItemKind;
use App\Enums\PaymentState;
use App\Enums\ReservationState;
use App\Models\Artwork;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintOption;
use App\Models\Reservation;
use App\Models\User;
use App\Shop\PieceAvailability;
use App\Shop\ShopBusy;
use App\Shop\ShopTransaction;
use App\Support\ActivityRecorder;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Put this back on sale": a person's decision that something an order
 * paid for can be sold again (plan section 6, "Refunds"; D-165). A refund
 * never does this by itself.
 *
 * What it does is give back the order's hold on the thing
 * (Reservation::giveBack(), from "taken" only): an original becomes
 * Available again (PieceAvailability::givenBack()); a print's copies
 * count as unsold again, simply by no longer counting as taken.
 *
 * Offered only when the buyer no longer has a claim to it that the site
 * knows of: the whole order was refunded, or this item was marked "will
 * not be sent" and what has been refunded covers its price. One
 * conditional change under the shop's locks, in their one order (the
 * order, the piece, the print size, the hold): pressed twice, it happens
 * once.
 */
final class PutBackOnSale
{
    /**
     * Whether the action is offered for this item. A plain read, for
     * showing; item() decides again under the locks.
     */
    public static function allows(Order $order, OrderItem $item): bool
    {
        return self::mayBeGivenBack($order, $item) && self::holdOf($order, $item)->where('state', ReservationState::Taken)->exists();
    }

    /**
     * @return bool Whether this call gave it back.
     *
     * @throws ShopBusy
     */
    public function item(Order $order, OrderItem $item, User $by): bool
    {
        return ShopTransaction::run(function () use ($order, $item, $by): bool {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $item = OrderItem::query()->whereKey($item->id)->where('order_id', $order->id)->first();

            if ($item === null || ! self::mayBeGivenBack($order->load('items'), $item)) {
                return false;
            }

            if ($item->artwork_id !== null) {
                Artwork::withTrashed()->whereKey($item->artwork_id)->lockForUpdate()->toBase()->get(['id']);
            }

            if ($item->kind === OrderItemKind::Print && $item->print_option_id !== null) {
                PrintOption::query()->whereKey($item->print_option_id)->lockForUpdate()->toBase()->get(['id']);
            }

            $hold = self::holdOf($order, $item)->lockForUpdate()->first();

            if ($hold === null || ! $hold->giveBack()) {
                return false;
            }

            if ($hold->artwork_id !== null) {
                PieceAvailability::givenBack($hold->artwork_id);
            }

            ActivityRecorder::record(ActivityAction::OrderPutBackOnSale, $order, sprintf(
                'Order %s: put “%s” (%s) back on sale',
                $order->number,
                $item->title,
                mb_strtolower($item->kindInWords()),
            ), $by);

            return true;
        });
    }

    private static function mayBeGivenBack(Order $order, OrderItem $item): bool
    {
        if ($item->kind === OrderItemKind::MadeToOrder) {
            return false;
        }

        if ($order->payment_state === PaymentState::Refunded) {
            return true;
        }

        return $order->payment_state === PaymentState::PartlyRefunded
            && $item->isDeclined()
            && OrderStatus::owedCents($order) === 0;
    }

    /**
     * The order's hold on what the item is: the original, or the print size.
     *
     * @return Builder<Reservation>
     */
    private static function holdOf(Order $order, OrderItem $item)
    {
        return Reservation::query()->where('order_id', $order->id)
            ->when(
                $item->kind === OrderItemKind::Print,
                fn ($holds) => $holds->where('print_option_id', $item->print_option_id)->whereNotNull('print_option_id'),
                fn ($holds) => $holds->where('artwork_id', $item->artwork_id)->whereNotNull('artwork_id')->whereNull('print_option_id'),
            );
    }
}
