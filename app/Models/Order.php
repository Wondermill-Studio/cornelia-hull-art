<?php

namespace App\Models;

use App\Enums\AttentionReason;
use App\Enums\OrderOrigin;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Enums\SendingState;
use App\Security\LinkToken;
use App\Shop\StateChange;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\RoutesNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;

/**
 * What was ordered and by whom, with its own copy of every description and
 * price (plan section 5). Made from a cart or from a quote.
 *
 * - `number` is what people say to each other: eight random digits,
 *   "4827-1936". It is not a secret and opens nothing.
 * - `public_token` is the secret in the address of the buyer's own page. It
 *   is kept as it is, not as a hash, because that address must be written
 *   again into later emails ("your order was sent") and shown in the
 *   studio; and whoever could read this column could read the order's own
 *   row, which is all the page shows. It is hidden from serialization.
 * - `submission_key` is the form's: the same form sent twice finds the
 *   same order (unique).
 * - Payment, sending and cancelling are kept apart (plan section 8).
 *   `payment_state` changes only through the named methods below, on the
 *   gateway's word; sending is each item's own; `cancelled_at` says when
 *   and `cancelled_by` who.
 * - The buyer's name, email and address may each be empty: the gateway
 *   supplies them, and they can be removed without breaking the order.
 * - Nothing deletes an order.
 *
 * @property int $id
 * @property string $number
 * @property string $public_token
 * @property string $submission_key
 * @property OrderOrigin $origin
 * @property int|null $quote_id
 * @property string|null $source_hash Which visitor it came from, as an HMAC: never who.
 * @property string|null $address_hash Which network address it was started from, as a keyed HMAC: never the address.
 * @property string|null $name
 * @property string|null $email
 * @property string|null $shipping_name
 * @property string|null $shipping_line1
 * @property string|null $shipping_line2
 * @property string|null $shipping_city
 * @property string|null $shipping_state
 * @property string|null $shipping_postal_code
 * @property string|null $shipping_country
 * @property Carbon|null $buyer_details_removed_at
 * @property int $subtotal_cents
 * @property int $shipping_cents
 * @property int $tax_cents
 * @property int $total_cents
 * @property string $currency
 * @property PaymentState $payment_state
 * @property Carbon|null $paid_at
 * @property Carbon|null $not_completed_at
 * @property Carbon|null $refunded_at
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by
 * @property AttentionReason|null $attention_reason
 * @property string|null $attention_note What happened and what the site did, in sentences.
 * @property Carbon|null $attention_at
 * @property string|null $attention_resolution What was done about it.
 * @property Carbon|null $attention_resolved_at
 * @property int|null $attention_resolved_by
 * @property string|null $studio_note
 * @property int|null $live_quote_id Set by the database: the quote, unless the order was not completed.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, OrderItem> $items
 * @property-read Collection<int, Reservation> $reservations
 * @property-read Collection<int, Checkout> $checkouts
 * @property-read Collection<int, Refund> $refunds
 * @property-read Collection<int, Shipment> $shipments
 * @property-read Quote|null $quote
 * @property-read Collection<int, OrderEmail> $emails
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    use RoutesNotifications;

    /** The buyer's own details: the columns that may one day be emptied. */
    public const BUYER_DETAILS = [
        'name', 'email', 'shipping_name', 'shipping_line1', 'shipping_line2',
        'shipping_city', 'shipping_state', 'shipping_postal_code', 'shipping_country',
    ];

    /** Set by the database, never by the application. */
    protected $guarded = ['id', 'live_quote_id'];

    /** @var list<string> */
    protected $hidden = ['public_token', 'studio_note'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'payment_state' => 'waiting',
        'tax_cents' => 0,
        'currency' => 'USD',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'origin' => OrderOrigin::class,
            'payment_state' => PaymentState::class,
            'attention_reason' => AttentionReason::class,
            'subtotal_cents' => 'integer',
            'shipping_cents' => 'integer',
            'tax_cents' => 'integer',
            'total_cents' => 'integer',
            'buyer_details_removed_at' => 'datetime',
            'paid_at' => 'datetime',
            'not_completed_at' => 'datetime',
            'refunded_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'attention_at' => 'datetime',
            'attention_resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            if (blank($order->number)) {
                $order->number = self::newNumber();
            }

            if (blank($order->public_token)) {
                $order->public_token = LinkToken::generate();
            }

            if (blank($order->submission_key)) {
                $order->submission_key = (string) Str::uuid();
            }
        });

        static::updating(function (Order $order): void {
            if ($order->isDirty('payment_state')) {
                throw new LogicException('An order\'s payment state changes only through its named methods.');
            }

            if ($order->isDirty(['number', 'public_token', 'submission_key'])) {
                throw new LogicException('An order\'s number, address and submission key never change.');
            }
        });

        static::deleting(fn () => throw new LogicException('Orders are never deleted.'));
    }

    /**
     * Eight random digits in two groups, not beginning with zero and not
     * in use: short, and read aloud without doubt (no letters that sound
     * or look alike). Random, so it does not say how many orders there
     * have been. The unique index is the last word should two be drawn at
     * once.
     */
    public static function newNumber(): string
    {
        do {
            $number = random_int(1000, 9999).'-'.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } while (self::query()->where('number', $number)->exists());

        return $number;
    }

    /**
     * The order whose page a token opens, or null.
     */
    public static function findByToken(mixed $token): ?self
    {
        if (LinkToken::hashIfWellFormed($token) === null) {
            return null;
        }

        return self::query()->where('public_token', $token)->first();
    }

    // Relations ------------------------------------------------------------

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<Reservation, $this> */
    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class)->orderBy('id');
    }

    /** @return HasMany<Checkout, $this> */
    public function checkouts(): HasMany
    {
        return $this->hasMany(Checkout::class)->orderBy('id');
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->orderBy('id');
    }

    /** @return HasMany<Shipment, $this> */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class)->orderBy('id');
    }

    /** @return BelongsTo<Quote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    /**
     * The emails about it that the site set out to send, oldest first.
     *
     * @return HasMany<OrderEmail, $this>
     */
    public function emails(): HasMany
    {
        return $this->hasMany(OrderEmail::class)->orderBy('id');
    }

    /**
     * Where an email to the buyer goes. An email is addressed to the
     * order, not to an address: what waits in the queue then names the
     * order's row and nothing of the buyer's (App\Shop\Orders\OrderEmails).
     *
     * @return array<string, string>|string|null
     */
    public function routeNotificationForMail(): array|string|null
    {
        if (blank($this->email)) {
            return null;
        }

        return filled($this->name) ? [(string) $this->email => (string) $this->name] : (string) $this->email;
    }

    // What it is -----------------------------------------------------------

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** Someone has to look at it, and has not yet said what was done. */
    public function needsAttention(): bool
    {
        return $this->attention_reason !== null && $this->attention_resolved_at === null;
    }

    /** What has been given back so far: the refunds that went through. */
    public function refundedCents(): int
    {
        return (int) $this->refunds()->where('state', RefundState::Succeeded)->sum('amount_cents');
    }

    /**
     * Sending for the order as a whole, from its items that were not
     * declined: sent when every one is, to send when any waits to be,
     * otherwise nothing to do yet.
     */
    public function sendingState(): SendingState
    {
        $states = $this->items->where('declined_at', null)->pluck('sending_state');

        return match (true) {
            $states->contains(SendingState::ToSend) => SendingState::ToSend,
            $states->isNotEmpty() && $states->every(fn (SendingState $state): bool => $state === SendingState::Sent) => SendingState::Sent,
            default => SendingState::NotYet,
        };
    }

    /**
     * @param  Builder<Order>  $query
     */
    public function scopeNeedingAttention(Builder $query): void
    {
        $query->whereNotNull($this->qualifyColumn('attention_reason'))
            ->whereNull($this->qualifyColumn('attention_resolved_at'));
    }

    // Payment: each change happens once, and says whether this call did it.

    public function markPaid(): bool
    {
        return $this->becomePayment(PaymentState::Paid, 'paid_at');
    }

    /** Only once its payment page is known to be closed unpaid. */
    public function markNotCompleted(): bool
    {
        return $this->becomePayment(PaymentState::NotCompleted, 'not_completed_at');
    }

    public function markPartlyRefunded(): bool
    {
        return $this->becomePayment(PaymentState::PartlyRefunded, 'refunded_at');
    }

    public function markRefunded(): bool
    {
        return $this->becomePayment(PaymentState::Refunded, 'refunded_at');
    }

    private function becomePayment(PaymentState $to, string $stamp): bool
    {
        return StateChange::apply($this, 'payment_state', $to, PaymentState::thatCanBecome($to), [$stamp => now()]);
    }

    // Attention ------------------------------------------------------------

    /**
     * Say that the order needs a person, why, and what happened.
     *
     * - Nothing open: the reason is recorded. True.
     * - A lesser reason is open (AttentionReason::gravity()): the graver
     *   one takes its place, with the earlier sentences kept below the
     *   new ones. True, so that it is announced: "the provider cannot be
     *   reached" must not swallow "money was taken and it does not add up".
     * - The same reason, or a graver one, is open: nothing changes.
     *   False, so a message delivered twice raises it once.
     *
     * Whoever calls this announces it when it answers true, in the same
     * transaction (App\Shop\Announcements::attention()).
     *
     * @param  string  $note  What happened and what the site did, in sentences. Never a buyer's address.
     */
    public function raiseAttention(AttentionReason $reason, string $note): bool
    {
        $values = [
            'attention_reason' => $reason->value,
            'attention_note' => $note,
            'attention_at' => now(),
            'attention_resolution' => null,
            'attention_resolved_at' => null,
            'attention_resolved_by' => null,
            'updated_at' => now(),
        ];

        $raised = self::query()->whereKey($this->id)
            ->where(fn (Builder $open) => $open->whereNull('attention_reason')->orWhereNotNull('attention_resolved_at'))
            ->toBase()->update($values) === 1;

        $lesser = array_map(fn (AttentionReason $other): string => $other->value, $reason->lesser());

        if (! $raised && $lesser !== []) {
            // One statement: the graver reason over a lesser one that is
            // still open, the earlier sentences kept below the new ones.
            $raised = $this->getConnection()->update(
                'update orders set attention_reason = ?, attention_note = concat(?, coalesce(attention_note, \'\')), attention_at = ?, updated_at = ? '
                .'where id = ? and attention_resolved_at is null and attention_reason in ('.implode(', ', array_fill(0, count($lesser), '?')).')',
                [$reason->value, $note."\n\nBefore that: ", now(), now(), $this->id, ...$lesser],
            ) === 1;

            if ($raised) {
                $values['attention_note'] = $note."\n\nBefore that: ".$this->attention_note;
            }
        }

        if ($raised) {
            $this->forceFill($values)->syncOriginalAttributes(array_keys($values));
        }

        return $raised;
    }

    /**
     * Say what was done about it. The reason and what happened stay on the
     * order as its history.
     */
    public function resolveAttention(?User $by, string $whatWasDone): bool
    {
        $values = [
            'attention_resolution' => $whatWasDone,
            'attention_resolved_at' => now(),
            'attention_resolved_by' => $by?->id,
            'updated_at' => now(),
        ];

        $resolved = self::query()->whereKey($this->id)
            ->whereNotNull('attention_reason')->whereNull('attention_resolved_at')
            ->toBase()->update($values) === 1;

        if ($resolved) {
            $this->forceFill($values)->syncOriginalAttributes(array_keys($values));
        }

        return $resolved;
    }
}
