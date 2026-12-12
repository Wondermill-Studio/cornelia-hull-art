<?php

namespace App\Shop\Orders;

use App\Enums\ActivityAction;
use App\Enums\PaymentState;
use App\Enums\SendingState;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Shop\ShopBusy;
use App\Shop\ShopTransaction;
use App\Support\ActivityRecorder;

/**
 * "This will not be sent": one item of a paid order that the studio will
 * not make or send, marked on its own, the rest of the order untouched
 * (D-175, as far as it is built).
 *
 * It moves no money. The refund is made in the payment provider's
 * dashboard and recorded when the provider confirms it; until what was
 * given back covers the item's price the order says "To refund"
 * (OrderStatus). Nothing is released either: putting an original back on
 * sale is a decision of its own (PutBackOnSale).
 *
 * Each way is one conditional UPDATE under the order's lock, so pressed
 * twice it happens once. Only an item that has not been sent, of an
 * order that is paid and not wholly refunded.
 */
final class Declining
{
    /**
     * @throws ShopBusy
     */
    public function decline(Order $order, OrderItem $item, User $by): bool
    {
        return $this->change($order, $item, $by, true);
    }

    /**
     * @throws ShopBusy
     */
    public function takeBack(Order $order, OrderItem $item, User $by): bool
    {
        return $this->change($order, $item, $by, false);
    }

    private function change(Order $order, OrderItem $item, User $by, bool $decline): bool
    {
        return ShopTransaction::run(function () use ($order, $item, $by, $decline): bool {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! in_array($order->payment_state, [PaymentState::Paid, PaymentState::PartlyRefunded], true)) {
                return false;
            }

            $changed = OrderItem::query()->whereKey($item->id)->where('order_id', $order->id)
                ->where('sending_state', '!=', SendingState::Sent)
                ->when($decline, fn ($items) => $items->whereNull('declined_at'), fn ($items) => $items->whereNotNull('declined_at'))
                ->toBase()->update([
                    'declined_at' => $decline ? now() : null,
                    'declined_by' => $decline ? $by->id : null,
                    'updated_at' => now(),
                ]) === 1;

            if ($changed) {
                ActivityRecorder::record(
                    $decline ? ActivityAction::OrderItemDeclined : ActivityAction::OrderItemNotDeclined,
                    $order,
                    sprintf('Order %s: said %s %s', $order->number, $item->named(), match (true) {
                        $item->isMadeToOrder() => $decline ? 'will not be made' : 'will be made after all',
                        default => $decline ? 'will not be sent' : 'will be sent after all',
                    }),
                    $by,
                );
            }

            return $changed;
        });
    }
}
