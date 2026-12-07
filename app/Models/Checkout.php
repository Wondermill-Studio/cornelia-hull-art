<?php

namespace App\Models;

use App\Enums\CheckoutState;
use App\Shop\StateChange;
use Carbon\CarbonInterface;
use Database\Factories\CheckoutFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;

/**
 * One attempt to pay an order through the gateway (plan section 5).
 *
 * It is written "starting", with an idempotency key of its own, before the
 * gateway is asked for anything, so that whatever happens next there is a
 * row that says a payment page may exist and a key that finds it again.
 * The gateway's reference and the page's address are recorded when known
 * (markOpen()). A "starting" checkout with a key and no reference is
 * exactly the case of an answer that was lost.
 *
 * An order has at most one checkout that is starting, open or paid; the
 * database refuses a second (`live_order_id`, unique). The state changes
 * only through the named methods, each one conditional UPDATE
 * (App\Shop\StateChange).
 *
 * @property int $id
 * @property int $order_id
 * @property string $gateway
 * @property string $idempotency_key
 * @property string|null $gateway_reference
 * @property string|null $page_url
 * @property CheckoutState $state
 * @property Carbon $closes_at When the payment page was asked to close.
 * @property Carbon|null $opened_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $closed_at
 * @property Carbon|null $failed_at
 * @property string|null $failure_reason
 * @property Carbon|null $last_checked_at
 * @property int|null $live_order_id Set by the database.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 */
class Checkout extends Model
{
    /** @use HasFactory<CheckoutFactory> */
    use HasFactory;

    /** Set by the database, never by the application. */
    protected $guarded = ['id', 'live_order_id'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'state' => 'starting',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'state' => CheckoutState::class,
            'closes_at' => 'datetime',
            'opened_at' => 'datetime',
            'paid_at' => 'datetime',
            'closed_at' => 'datetime',
            'failed_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Checkout $checkout): void {
            if (blank($checkout->idempotency_key)) {
                $checkout->idempotency_key = self::newIdempotencyKey();
            }
        });

        static::updating(function (Checkout $checkout): void {
            if ($checkout->isDirty(['state', 'order_id', 'gateway', 'idempotency_key', 'gateway_reference', 'closes_at'])) {
                throw new LogicException('A checkout changes only through its named methods.');
            }
        });

        static::deleting(fn () => throw new LogicException('Checkouts are never deleted.'));
    }

    /** Random and long: it names one attempt to pay and nothing else. */
    public static function newIdempotencyKey(): string
    {
        return 'co_'.Str::lower(Str::random(40));
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Written but not known to the gateway's reference: to be settled by
     * asking again with the key.
     *
     * @param  Builder<Checkout>  $query
     */
    public function scopeStarting(Builder $query): void
    {
        $query->where($this->qualifyColumn('state'), CheckoutState::Starting);
    }

    /**
     * Open, with the time its page was asked to close (and a margin) gone.
     *
     * @param  Builder<Checkout>  $query
     */
    public function scopeOpenPast(Builder $query, CarbonInterface $time): void
    {
        $query->where($this->qualifyColumn('state'), CheckoutState::Open)
            ->where($this->qualifyColumn('closes_at'), '<=', $time);
    }

    // Each change happens once, and says whether this call did it.

    /** The gateway made the page: record its reference and address. */
    public function markOpen(string $reference, string $url): bool
    {
        return $this->become(CheckoutState::Open, [
            'gateway_reference' => $reference,
            'page_url' => $url,
            'opened_at' => now(),
        ]);
    }

    public function markPaid(): bool
    {
        return $this->become(CheckoutState::Paid, ['paid_at' => now()]);
    }

    /** The gateway says the page is closed and was not paid. */
    public function markClosed(): bool
    {
        return $this->become(CheckoutState::Closed, ['closed_at' => now()]);
    }

    /**
     * The gateway refused outright to make a page; none exists.
     *
     * @param  string  $reason  For the studio and the log. Never a buyer's details.
     */
    public function markFailed(string $reason): bool
    {
        return $this->become(CheckoutState::Failed, [
            'failed_at' => now(),
            'failure_reason' => Str::limit($reason, 480, '…'),
        ]);
    }

    /** Note that the gateway was asked about it just now, whatever it said. */
    public function touchChecked(): void
    {
        $at = now();

        self::query()->whereKey($this->id)->toBase()->update(['last_checked_at' => $at]);
        $this->forceFill(['last_checked_at' => $at])->syncOriginalAttribute('last_checked_at');
    }

    /**
     * @param  array<string, mixed>  $also
     */
    private function become(CheckoutState $to, array $also): bool
    {
        return StateChange::apply($this, 'state', $to, CheckoutState::thatCanBecome($to), $also);
    }
}
