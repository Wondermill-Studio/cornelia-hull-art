<?php

namespace App\Shop\Orders;

use App\Enums\ActivityAction;
use App\Models\Order;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Support\Facades\DB;

/**
 * Blanks an order's buyer details and keeps the order: her name, her
 * email address and the address it was sent to become empty, and the
 * order says when that was done. What was ordered, what was paid, the
 * shipments, the refunds and the history all stay.
 *
 * Groundwork only. How long buyers' details are kept is not decided
 * (D-168): nothing calls this by itself, and no screen offers it yet.
 * Whatever is decided, this is the one place that removes them.
 *
 * One conditional UPDATE: done twice, it happens once. Afterwards a
 * payment message that still carries the buyer's details does not write
 * them back (App\Shop\Checkout\ApplyPayment::recordBuyer()), and no email
 * can be addressed to the order.
 *
 * Not touched: a note the buyer wrote on a made-to-order item, which is
 * part of what was ordered; and anything the payment provider keeps.
 */
final class RemoveBuyerDetails
{
    /**
     * @return bool Whether this call removed them.
     */
    public function from(Order $order, ?User $by = null): bool
    {
        return DB::transaction(function () use ($order, $by): bool {
            $values = [
                ...array_fill_keys(Order::BUYER_DETAILS, null),
                'buyer_details_removed_at' => now(),
                'updated_at' => now(),
            ];

            $removed = Order::query()->whereKey($order->id)->whereNull('buyer_details_removed_at')
                ->toBase()->update($values) === 1;

            if ($removed) {
                // The email kept with a payment page's stored request
                // (App\Payments\CheckoutRequest::toStoredArray()) goes too.
                foreach (DB::table('checkouts')->where('order_id', $order->id)->whereNotNull('request')->get(['id', 'request']) as $checkout) {
                    $stored = json_decode((string) $checkout->request, true);

                    if (is_array($stored) && ($stored['customer_email'] ?? null) !== null) {
                        DB::table('checkouts')->where('id', $checkout->id)
                            ->update(['request' => json_encode([...$stored, 'customer_email' => null], JSON_THROW_ON_ERROR)]);
                    }
                }

                $order->forceFill($values)->syncOriginalAttributes(array_keys($values));
                ActivityRecorder::record(ActivityAction::OrderBuyerDetailsRemoved, $order, 'Order '.$order->number, $by);
            }

            return $removed;
        });
    }
}
