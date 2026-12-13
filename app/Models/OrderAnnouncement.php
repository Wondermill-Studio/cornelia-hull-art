<?php

namespace App\Models;

use App\Enums\AnnouncementKind;
use App\Enums\AttentionReason;
use App\Events\Shop\OrderNeedsAttention;
use App\Events\Shop\OrderNotCompleted;
use App\Events\Shop\OrderPaid;
use App\Events\Shop\OrderRefunded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One thing to be told about an order, written in the same transaction as
 * the change it tells of and delivered afterwards (App\Shop\Announcements).
 * It holds the order's number in the table and a reason or a yes/no:
 * nothing of the buyer's.
 *
 * @property int $id
 * @property int $order_id
 * @property AnnouncementKind $kind
 * @property array<string, mixed>|null $detail
 * @property int $attempts
 * @property Carbon|null $retry_at
 * @property Carbon|null $delivered_at
 * @property Carbon $created_at
 */
class OrderAnnouncement extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'kind' => AnnouncementKind::class,
            'detail' => 'array',
            'attempts' => 'integer',
            'retry_at' => 'datetime',
            'delivered_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** The event that tells it. It carries this row's number, so that whoever listens can tell a repeat. */
    public function toEvent(): object
    {
        return match ($this->kind) {
            AnnouncementKind::Paid => new OrderPaid($this->order_id, $this->id),
            AnnouncementKind::NotCompleted => new OrderNotCompleted($this->order_id, $this->id),
            AnnouncementKind::Refunded => new OrderRefunded($this->order_id, (bool) ($this->detail['in_full'] ?? false), $this->id),
            AnnouncementKind::NeedsAttention => new OrderNeedsAttention(
                $this->order_id,
                AttentionReason::tryFrom((string) ($this->detail['reason'] ?? '')) ?? AttentionReason::Other,
                $this->id,
            ),
        };
    }
}
