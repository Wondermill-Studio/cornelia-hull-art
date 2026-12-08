<?php

namespace App\Shop\Orders;

use App\Enums\ActivityAction;
use App\Enums\PaymentState;
use App\Enums\SendingState;
use App\Enums\ShipmentSender;
use App\Enums\ShipmentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\Shop\OrderSent;
use App\Shop\ShopBusy;
use App\Shop\ShopTransaction;
use App\Support\ActivityRecorder;

/**
 * "Mark as sent" and "Not sent after all" (plan section 11, D-176).
 *
 * Sending is recorded as a shipment: one parcel, with the items in it,
 * who sent it (the studio), and the carrier and tracking number if she
 * gave them. An order may have several, so two parcels, or a print sent
 * apart from an original, are two shipments. An item is sent whole: a
 * line of three prints goes in one parcel. Payment is never touched here.
 *
 * markSent() is one transaction under the order's lock: the items are
 * read under it, and only if every one asked for is waiting to be sent
 * are they marked and the shipment written. Pressed twice, or by
 * two people at once, it makes one shipment; the second is told the
 * items were already sent. The email to the buyer, if she is to be told,
 * is tied to the shipment and handed over in the same transaction
 * (OrderEmails), and the shipment records that she was told.
 *
 * takeBack() undoes a shipment the studio marked by mistake: its items
 * wait to be sent again and the shipment is removed. Allowed for any
 * shipment the studio itself made, at any time: such a shipment is only
 * the studio's own note that a parcel was posted, and nothing outside the
 * site depends on it. Not once a provider is involved
 * (Shipment::canBeTakenBack()). An email already sent is not unsent; the
 * screen says so, and the activity log keeps both steps.
 */
final class Sending
{
    public const CARRIER_MAX = 60;

    public const TRACKING_MAX = 100;

    public function __construct(private readonly OrderEmails $emails) {}

    /**
     * @param  list<int>  $itemIds  The items in this parcel.
     * @return array{shipment: Shipment, email: string|null}|null Null: nothing was marked (not paid, or the items are not all waiting to be sent).
     *
     * @throws ShopBusy
     */
    public function markSent(Order $order, array $itemIds, ?string $carrier, ?string $tracking, bool $tellBuyer, User $by): ?array
    {
        $itemIds = array_values(array_unique(array_map(intval(...), $itemIds)));

        if ($itemIds === []) {
            return null;
        }

        return ShopTransaction::run(function () use ($order, $itemIds, $carrier, $tracking, $tellBuyer, $by): ?array {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! in_array($order->payment_state, [PaymentState::Paid, PaymentState::PartlyRefunded], true)) {
                return null;
            }

            // Under the order's lock, which everything that changes an
            // item holds: read, then change. If any of them is not waiting
            // to be sent (sent already, declined, another order's),
            // nothing is marked.
            $items = OrderItem::query()->where('order_id', $order->id)->whereKey($itemIds)
                ->where('sending_state', SendingState::ToSend)->whereNull('declined_at')
                ->orderBy('position')->orderBy('id')->lockForUpdate()->get();

            if ($items->count() !== count($itemIds)) {
                return null;
            }

            OrderItem::query()->whereKey($items->modelKeys())
                ->toBase()->update(['sending_state' => SendingState::Sent->value, 'sent_at' => now(), 'updated_at' => now()]);

            $shipment = Shipment::query()->create([
                'order_id' => $order->id,
                'sender' => ShipmentSender::Studio,
                'carrier' => self::tidy($carrier, self::CARRIER_MAX),
                'tracking_number' => self::tidy($tracking, self::TRACKING_MAX),
                'status' => ShipmentStatus::Sent,
                'sent_at' => now(),
                'created_by' => $by->id,
            ]);

            $shipment->items()->attach($items->mapWithKeys(fn (OrderItem $item): array => [$item->id => ['quantity' => $item->quantity]])->all());

            $everything = $items->count() === OrderItem::query()->where('order_id', $order->id)->whereNull('declined_at')->count();

            ActivityRecorder::record(ActivityAction::OrderSent, $order, sprintf(
                'Order %s: marked %s as sent%s',
                $order->number,
                $everything ? 'everything' : ($items->count() === 1 ? '1 item' : $items->count().' items'),
                $shipment->tracking_number !== null ? ', with a tracking number' : '',
            ), $by);

            $email = null;

            if ($tellBuyer) {
                $email = $this->emails->toBuyer($order, 'sent', 'shipment:'.$shipment->id, new OrderSent($shipment));

                if ($email === OrderEmails::SENT) {
                    $shipment->forceFill(['buyer_told_at' => now()])->save();
                }
            }

            return ['shipment' => $shipment, 'email' => $email];
        });
    }

    /**
     * @return bool Whether this call removed the shipment.
     *
     * @throws ShopBusy
     */
    public function takeBack(Order $order, Shipment $shipment, User $by): bool
    {
        return ShopTransaction::run(function () use ($order, $shipment, $by): bool {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $shipment = Shipment::query()->whereKey($shipment->id)->where('order_id', $order->id)->lockForUpdate()->first();

            if ($shipment === null || ! $shipment->canBeTakenBack()) {
                return false;
            }

            $itemIds = $shipment->items()->pluck('order_items.id')->all();

            OrderItem::query()->where('order_id', $order->id)->whereKey($itemIds)
                ->where('sending_state', SendingState::Sent)
                ->toBase()->update(['sending_state' => SendingState::ToSend->value, 'sent_at' => null, 'updated_at' => now()]);

            $shipment->items()->detach();
            $shipment->delete();

            ActivityRecorder::record(ActivityAction::OrderNotSentAfterAll, $order, sprintf(
                'Order %s: said %s not sent after all',
                $order->number,
                count($itemIds) === 1 ? '1 item was' : count($itemIds).' items were',
            ), $by);

            return true;
        });
    }

    private static function tidy(?string $value, int $max): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
