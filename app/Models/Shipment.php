<?php

namespace App\Models;

use App\Enums\ShipmentSender;
use App\Enums\ShipmentStatus;
use Database\Factories\ShipmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * One parcel of an order, with the items it carries (D-176). "Mark as
 * sent" in the studio writes one. An order may have several, and sending
 * never shares a column with payment.
 *
 * The studio sends everything today. The columns for a provider, its
 * reference and its status are room for a print service that may one day
 * make and post reproductions; none is chosen and nothing uses them.
 *
 * @property int $id
 * @property int $order_id
 * @property ShipmentSender $sender
 * @property string|null $provider
 * @property string|null $provider_reference
 * @property string|null $carrier
 * @property string|null $tracking_number
 * @property ShipmentStatus $status
 * @property Carbon|null $sent_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $buyer_told_at When the buyer was emailed that it was sent, if she was.
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 * @property-read User|null $creator
 */
class Shipment extends Model
{
    /** @use HasFactory<ShipmentFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'sender' => 'studio',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'sender' => ShipmentSender::class,
            'status' => ShipmentStatus::class,
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'buyer_told_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Who marked it as sent.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Whether "Not sent after all" may still take it back: one the studio
     * itself marked as sent. Once a provider is involved its parcel is
     * the provider's to report on, not the studio's to remove.
     */
    public function canBeTakenBack(): bool
    {
        return $this->sender === ShipmentSender::Studio
            && $this->provider === null && $this->provider_reference === null
            && $this->status === ShipmentStatus::Sent;
    }

    /**
     * The items it carries, and how many of each.
     *
     * @return BelongsToMany<OrderItem, $this>
     */
    public function items(): BelongsToMany
    {
        return $this->belongsToMany(OrderItem::class, 'order_item_shipment')->withPivot('quantity');
    }
}
