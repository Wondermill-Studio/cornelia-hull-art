<?php

namespace App\Shop;

use App\Enums\AnnouncementKind;
use App\Enums\AttentionReason;
use App\Jobs\Shop\DeliverOrderAnnouncements;
use App\Models\Order;
use App\Models\OrderAnnouncement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * What follows a change to an order (the emails of plan section 4, the
 * studio being told) must not be lost because a process stopped a moment
 * after the change was stored. So it is not left to an event fired after
 * the transaction:
 *
 * 1. **Written with the change.** The transaction that marks an order
 *    paid, not completed, refunded or needing attention writes a row here
 *    (record()). Both are stored or neither is.
 * 2. **Handed to the queue** when that transaction has committed
 *    (handOver(), from App\Shop\ShopTransaction). If handing over fails,
 *    or the process stops first, nothing is lost: the row is there.
 * 3. **Delivered** (deliverPending()) by the queued job and, every minute,
 *    by the reconciliation run, which is what makes good a hand-over that
 *    never happened. Delivering is firing the order's event
 *    (App\Events\Shop) with the row's number in it, then marking the row
 *    delivered.
 *
 * Each row is taken up by one deliverer at a time: taking it sets the
 * time before which nobody else may, in one conditional UPDATE. If a
 * listener throws, the row stays undelivered and is tried again later,
 * less and less often; the others are delivered all the same, and the
 * failure is the announcement's alone: it is never the failure of the
 * payment or the message that caused it.
 *
 * So an event is delivered at least once, and now and then twice (a
 * process that stopped between firing it and marking the row; one
 * listener that threw after another had finished). **Listeners must
 * therefore be queued and must do their work once per announcement
 * number** (`announcementId` on every event), as work package 5 will
 * write them.
 */
final class Announcements
{
    /** Whether something was written that has not been handed over yet. */
    private static bool $waiting = false;

    /**
     * Write down what is to be told, inside the transaction that makes
     * the change.
     *
     * @param  array<string, mixed>  $detail
     */
    public static function record(int $orderId, AnnouncementKind $kind, array $detail = []): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('What is to be told about an order is written in the transaction that changes it.');
        }

        OrderAnnouncement::query()->create([
            'order_id' => $orderId,
            'kind' => $kind,
            'detail' => $detail === [] ? null : $detail,
            'created_at' => now(),
        ]);

        self::$waiting = true;
    }

    /**
     * Say that an order needs a person, and write down that this is to be
     * told, together. False when it already says so for a reason at least
     * as grave (App\Models\Order::raiseAttention()).
     */
    public static function attention(Order $order, AttentionReason $reason, string $note): bool
    {
        return ShopTransaction::run(function () use ($order, $reason, $note): bool {
            if (! $order->raiseAttention($reason, $note)) {
                return false;
            }

            self::record($order->id, AnnouncementKind::NeedsAttention, ['reason' => $reason->value]);

            return true;
        });
    }

    /**
     * After the transaction: ask the queue to deliver. Never throws; what
     * could not be handed over is delivered by the reconciliation run.
     */
    public static function handOver(): void
    {
        if (! self::$waiting) {
            return;
        }

        self::$waiting = false;

        try {
            DeliverOrderAnnouncements::dispatch();
        } catch (Throwable $error) {
            Log::error('What follows a change to an order could not be handed to the queue; the reconciliation run will deliver it.', [
                'error' => $error::class,
            ]);
        }
    }

    /**
     * Deliver what is waiting, oldest first. Never throws.
     *
     * @return int How many were delivered.
     */
    public static function deliverPending(int $limit = 100): int
    {
        $delivered = 0;

        try {
            $waiting = OrderAnnouncement::query()->whereNull('delivered_at')
                ->where(fn ($due) => $due->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
                ->orderBy('id')->limit(max(1, $limit))->get();
        } catch (Throwable $error) {
            Log::error('What is to be told about orders could not be read.', ['error' => $error::class]);

            return 0;
        }

        foreach ($waiting as $announcement) {
            try {
                // Taken by one deliverer: nobody else before the time set
                // here, which is also when it is tried again if this fails.
                $taken = OrderAnnouncement::query()->whereKey($announcement->id)->whereNull('delivered_at')
                    ->where(fn ($due) => $due->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
                    ->toBase()->update([
                        'attempts' => DB::raw('least(attempts + 1, 1000000)'),
                        'retry_at' => now()->addMinutes(min(360, 2 ** min(9, $announcement->attempts))),
                    ]);

                if ($taken !== 1) {
                    continue;
                }

                event($announcement->toEvent());

                OrderAnnouncement::query()->whereKey($announcement->id)->toBase()->update(['delivered_at' => now(), 'retry_at' => null]);
                $delivered++;
            } catch (Throwable $error) {
                // Not the error's own words, which may quote a buyer.
                Log::error('Something that follows a change to an order failed; it will be tried again.', [
                    'announcement' => $announcement->id,
                    'kind' => $announcement->kind->value,
                    'error' => $error::class,
                    'at' => basename($error->getFile()).':'.$error->getLine(),
                ]);
            }
        }

        return $delivered;
    }
}
