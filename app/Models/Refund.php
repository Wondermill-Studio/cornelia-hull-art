<?php

namespace App\Models;

use App\Enums\RefundState;
use Database\Factories\RefundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Money given back for an order, or for one item of it (D-175): a row of
 * its own, never a column of the order.
 *
 * Today refunds are made in the payment provider's dashboard and written
 * here from the gateway's messages, found by `gateway_reference` (unique),
 * so the same refund reported twice is one row. One day the studio may ask
 * for one itself: it would write the row first, with an `idempotency_key`
 * and no reference yet, and wait for the same messages. That is what the
 * two nullable columns are for; nothing uses them yet.
 *
 * A refund never makes a sold original available again and never gives
 * print stock back (plan section 6).
 *
 * @property int $id
 * @property int $order_id
 * @property int|null $order_item_id
 * @property int $amount_cents
 * @property string $currency
 * @property string $gateway
 * @property string|null $gateway_reference
 * @property string|null $idempotency_key
 * @property RefundState $state
 * @property int|null $requested_by
 * @property Carbon|null $refunded_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 * @property-read OrderItem|null $item
 */
class Refund extends Model
{
    /** @use HasFactory<RefundFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => 'USD',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'state' => RefundState::class,
            'refunded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Refunds are never deleted.'));
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<OrderItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }
}
