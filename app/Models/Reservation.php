<?php

namespace App\Models;

use App\Enums\ReservationState;
use App\Shop\StateChange;
use Database\Factories\ReservationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * What an order holds: one original, or a number of one print size (plan
 * section 5, D-169). Exactly one of the two, by the database's own check.
 *
 * - The database allows one held or taken reservation per original,
 *   whatever the code does: `live_artwork_id` is the piece while the state
 *   is held or taken and nothing otherwise, and is unique. A second buyer
 *   of the same piece is refused there if nowhere sooner.
 * - A print size's free stock is its recorded stock less what is held or
 *   taken (App\Shop\PrintStock). Releasing gives it back by no longer
 *   counting.
 * - `close_after` is when it is time to close the payment page. Its
 *   passing proves nothing about the payment: a hold is released only once
 *   its checkout is known to be closed, never on time alone (D-165).
 * - The state changes only through take(), release() and giveBack(), each
 *   one conditional UPDATE (App\Shop\StateChange).
 *
 * @property int $id
 * @property int $order_id
 * @property int|null $artwork_id
 * @property int|null $print_option_id
 * @property int $quantity
 * @property ReservationState $state
 * @property Carbon $close_after
 * @property Carbon|null $taken_at
 * @property Carbon|null $released_at
 * @property int|null $live_artwork_id Set by the database.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 * @property-read Artwork|null $artwork
 * @property-read PrintOption|null $printOption
 */
class Reservation extends Model
{
    /** @use HasFactory<ReservationFactory> */
    use HasFactory;

    /** Set by the database, never by the application. */
    protected $guarded = ['id', 'live_artwork_id'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'quantity' => 1,
        'state' => 'held',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'state' => ReservationState::class,
            'close_after' => 'datetime',
            'taken_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Reservation $reservation): void {
            if ($reservation->isDirty(['state', 'order_id', 'artwork_id', 'print_option_id', 'quantity'])) {
                throw new LogicException('A reservation changes only through take(), release() and giveBack().');
            }
        });

        static::deleting(fn () => throw new LogicException('Reservations are released, never deleted.'));
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Artwork, $this> */
    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class)->withTrashed();
    }

    /** @return BelongsTo<PrintOption, $this> */
    public function printOption(): BelongsTo
    {
        return $this->belongsTo(PrintOption::class);
    }

    /**
     * Held or taken: counting against the piece or the stock.
     *
     * @param  Builder<Reservation>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereIn($this->qualifyColumn('state'), [ReservationState::Held->value, ReservationState::Taken->value]);
    }

    /**
     * Held, with the time to close the payment page come: what the closing
     * run looks at. Not "to be released": that needs the gateway's word.
     *
     * @param  Builder<Reservation>  $query
     */
    public function scopeDueToClose(Builder $query): void
    {
        $query->where($this->qualifyColumn('state'), ReservationState::Held)
            ->where($this->qualifyColumn('close_after'), '<=', now());
    }

    // Each change happens once, and says whether this call did it.

    /** Paid for: held becomes taken. */
    public function take(): bool
    {
        return StateChange::apply($this, 'state', ReservationState::Taken, [ReservationState::Held], ['taken_at' => now()]);
    }

    /**
     * Give up a hold. The caller has the gateway's word that the checkout
     * is closed, or that no payment page was ever made.
     */
    public function release(): bool
    {
        return StateChange::apply($this, 'state', ReservationState::Released, [ReservationState::Held], ['released_at' => now()]);
    }

    /**
     * Give back something that was paid for, so that it can be sold again.
     * Only ever by a person's decision in the studio: a refund does not do
     * it, and no message from the gateway does (plan section 6, "Refunds").
     */
    public function giveBack(): bool
    {
        return StateChange::apply($this, 'state', ReservationState::Released, [ReservationState::Taken], ['released_at' => now()]);
    }
}
