<?php

namespace App\Models;

use App\Enums\CheckoutState;
use App\Payments\RefusalCode;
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
 * @property RefusalCode|null $failure_code Why the gateway refused, as a code of the site's own. Never the gateway's words.
 * @property string|null $payment_reference The gateway's reference for the payment itself, once paid.
 * @property array<string, mixed>|null $request The request for the payment page as first made, less the buyer's email.
 * @property Carbon|null $ended_at
 * @property int|null $ended_by
 * @property string|null $ended_why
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
            'failure_code' => RefusalCode::class,
            'request' => 'array',
            'ended_at' => 'datetime',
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
            if ($checkout->isDirty(['state', 'order_id', 'gateway', 'idempotency_key', 'gateway_reference', 'payment_reference', 'closes_at', 'request'])) {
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

    /**
     * The gateway made the page: record its reference and address. A page
     * recovered after it stopped taking payment has no address any more
     * (an empty one): none is kept, and it is never offered to anyone.
     */
    public function markOpen(string $reference, string $url): bool
    {
        return $this->become(CheckoutState::Open, [
            'gateway_reference' => $reference,
            'page_url' => $url !== '' ? $url : null,
            'opened_at' => now(),
        ]);
    }

    public function markPaid(): bool
    {
        // Paid on facts fetched this moment: that counts as having asked.
        return $this->become(CheckoutState::Paid, ['paid_at' => now(), 'last_checked_at' => now()]);
    }

    /** The gateway says the page is closed and was not paid. */
    public function markClosed(): bool
    {
        return $this->become(CheckoutState::Closed, ['closed_at' => now()]);
    }

    /** The gateway refused outright to make a page; none exists. */
    public function markFailed(RefusalCode $code): bool
    {
        return $this->become(CheckoutState::Failed, ['failed_at' => now(), 'failure_code' => $code->value]);
    }

    /**
     * A person in the studio ended it before any page was offered
     * (App\Shop\Checkout\CloseCheckout::endUnoffered()). From "starting"
     * only, and for good: an ended checkout never becomes open.
     *
     * @param  string  $why  The person's own reason. Never a buyer's details.
     */
    public function markEnded(?User $by, string $why): bool
    {
        return $this->become(CheckoutState::Ended, [
            'ended_at' => now(),
            'ended_by' => $by?->id,
            'ended_why' => Str::limit(trim($why), 480, '…'),
        ]);
    }

    /**
     * The gateway's reference for the payment itself, recorded once, when
     * the gateway first states it. Refunds and disputes name it.
     */
    public function notePayment(string $paymentReference): bool
    {
        $noted = self::query()->whereKey($this->id)->whereNull('payment_reference')
            ->toBase()->update(['payment_reference' => $paymentReference]) === 1;

        if ($noted) {
            $this->forceFill(['payment_reference' => $paymentReference])->syncOriginalAttribute('payment_reference');
        }

        return $noted;
    }

    /**
     * An ended checkout turned out to have a page after all: keep the
     * page's reference, so that what the gateway says of it finds this
     * checkout. It stays ended; nothing is offered.
     */
    public function notePageOfEnded(string $reference): bool
    {
        $noted = self::query()->whereKey($this->id)->where('state', CheckoutState::Ended)->whereNull('gateway_reference')
            ->toBase()->update(['gateway_reference' => $reference]) === 1;

        if ($noted) {
            $this->forceFill(['gateway_reference' => $reference])->syncOriginalAttribute('gateway_reference');
        }

        return $noted;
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
