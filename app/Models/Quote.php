<?php

namespace App\Models;

use App\Enums\QuoteState;
use App\Security\LinkToken;
use App\Shop\StateChange;
use Carbon\CarbonInterface;
use Database\Factories\QuoteFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * What Cornelia agreed to make and for how much, and its invitation to pay
 * (plan section 9, D-166).
 *
 * - Its description, choices, price and conditions are its own copy and
 *   never change once written: a different offer is a new quote that
 *   replaces this one. The model refuses to save a change to them.
 * - The invitation's token is kept only as a SHA-256, like every emailed
 *   link (App\Security\LinkToken). withToken() makes one and returns it
 *   once, for the email; it cannot be read back.
 * - Its state changes only through the named methods below, each one
 *   conditional UPDATE (App\Shop\StateChange). Whether it is paid is also
 *   the database's to guard: an order made from it holds it while that
 *   order is paid or may still be paid, and there can be only one such
 *   order (`orders.live_quote_id`).
 *
 * @property int $id
 * @property int $request_id
 * @property string $title
 * @property string $description
 * @property array<int|string, mixed>|null $options
 * @property int $price_cents
 * @property int $shipping_cents
 * @property string $currency
 * @property string|null $conditions
 * @property string|null $lead_time
 * @property Carbon|null $first_opened_at
 * @property int|null $live_request_id Set by the database: the request, while this quote is sent, being withdrawn or paid.
 * @property Carbon $valid_until
 * @property string $token_hash
 * @property QuoteState $state
 * @property int|null $replaced_by_id
 * @property int|null $created_by
 * @property Carbon|null $being_withdrawn_at
 * @property Carbon|null $withdrawn_at
 * @property Carbon|null $replaced_at
 * @property Carbon|null $expired_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PieceRequest $request
 * @property-read Collection<int, Order> $orders
 */
class Quote extends Model
{
    /** @use HasFactory<QuoteFactory> */
    use HasFactory;

    /** How long after the end (UTC) of its last day a quote stays open: see lastDay(). */
    public const HOURS_PAST_THE_LAST_DAY = 12;

    /** What was agreed: written once. */
    public const TERMS = ['request_id', 'title', 'description', 'options', 'price_cents', 'shipping_cents', 'currency', 'conditions', 'lead_time', 'valid_until'];

    protected $guarded = ['id', 'live_request_id'];

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'state' => 'sent',
        'currency' => 'USD',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'options' => 'array',
            'price_cents' => 'integer',
            'shipping_cents' => 'integer',
            'first_opened_at' => 'datetime',
            'valid_until' => 'datetime',
            'state' => QuoteState::class,
            'being_withdrawn_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'replaced_at' => 'datetime',
            'expired_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Quote $quote): void {
            if ($quote->isDirty(self::TERMS)) {
                throw new LogicException('A quote is never changed once written. Write a new one to replace it.');
            }

            if ($quote->isDirty('state')) {
                throw new LogicException('A quote changes state only through its named methods.');
            }
        });

        static::deleting(fn () => throw new LogicException('Quotes are never deleted.'));
    }

    /**
     * Gives an unsaved quote its invitation token and returns the token,
     * the only time it can be had.
     */
    public function withToken(): string
    {
        if ($this->exists) {
            throw new LogicException('A quote gets its invitation when it is written.');
        }

        $token = LinkToken::generate();
        $this->token_hash = LinkToken::hash($token);

        return $token;
    }

    /**
     * The quote an invitation's token opens, in whatever state it is, or
     * null. Whether it can still be paid is isOpen()'s to say.
     */
    public static function findByToken(mixed $token): ?self
    {
        $hash = LinkToken::hashIfWellFormed($token);

        return $hash === null ? null : self::query()->where('token_hash', $hash)->first();
    }

    /**
     * A new invitation token for a quote that can still be paid, in place
     * of the one it had: for an invitation that never reached anyone
     * (App\Shop\Requests\Quotes::invite()). The earlier link stops
     * working at once. Returned once, like the first; null if the quote
     * is no longer "sent".
     */
    public function renewToken(): ?string
    {
        $token = LinkToken::generate();
        $hash = LinkToken::hash($token);

        $renewed = self::query()->whereKey($this->id)->where('state', QuoteState::Sent)
            ->toBase()->update(['token_hash' => $hash, 'updated_at' => now()]) === 1;

        if (! $renewed) {
            return null;
        }

        $this->forceFill(['token_hash' => $hash])->syncOriginalAttribute('token_hash');

        return $token;
    }

    /** @return BelongsTo<PieceRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(PieceRequest::class, 'request_id');
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class)->orderBy('id');
    }

    /** Whether its invitation can be opened to pay: sent, and not past its date. */
    public function isOpen(): bool
    {
        return $this->state === QuoteState::Sent && $this->valid_until->isFuture();
    }

    // Changes of state: each happens once, and says whether this call did it.

    public function markPaid(): bool
    {
        return $this->become(QuoteState::Paid, 'paid_at');
    }

    /**
     * It was withdrawn, replaced or ran out, but a payment page is open for
     * it that the gateway has not yet confirmed closed.
     */
    public function beginWithdrawing(): bool
    {
        return $this->become(QuoteState::BeingWithdrawn, 'being_withdrawn_at');
    }

    public function withdraw(): bool
    {
        return $this->become(QuoteState::Withdrawn, 'withdrawn_at');
    }

    public function markReplacedBy(Quote $newer): bool
    {
        return $this->become(QuoteState::Replaced, 'replaced_at', ['replaced_by_id' => $newer->id]);
    }

    /**
     * It gives way to a newer quote that is about to be written: a
     * request has one quote at a time, so this one ends first and is
     * told which replaced it afterwards (noteReplacement()).
     */
    public function markReplaced(): bool
    {
        return $this->become(QuoteState::Replaced, 'replaced_at');
    }

    /**
     * It gave way to a newer quote that was then never written
     * (markReplaced(), and the writing failed). "Replaced" would not be
     * true: it is withdrawn. The one change of state out of a final one,
     * and only for a quote that names no successor.
     */
    public function replacementDidNotFollow(): bool
    {
        $now = now();
        $changed = self::query()->whereKey($this->id)
            ->where('state', QuoteState::Replaced)->whereNull('replaced_by_id')
            ->toBase()->update(['state' => QuoteState::Withdrawn->value, 'withdrawn_at' => $now, 'updated_at' => $now]) === 1;

        if ($changed) {
            $this->setRawAttributes([...$this->getAttributes(), 'state' => QuoteState::Withdrawn->value, 'withdrawn_at' => $now->toDateTimeString()], true);
        }

        return $changed;
    }

    /** Which quote took this one's place. Not a term and not a state: said once. */
    public function noteReplacement(Quote $newer): void
    {
        self::query()->whereKey($this->id)->whereNull('replaced_by_id')
            ->toBase()->update(['replaced_by_id' => $newer->id]);
        $this->forceFill(['replaced_by_id' => $newer->id])->syncOriginalAttribute('replaced_by_id');
    }

    /** The first time its invitation's page was opened: noted once. */
    public function noteOpened(): void
    {
        if ($this->first_opened_at === null) {
            $now = now();
            self::query()->whereKey($this->id)->whereNull('first_opened_at')->toBase()->update(['first_opened_at' => $now]);
            $this->forceFill(['first_opened_at' => $now])->syncOriginalAttribute('first_opened_at');
        }
    }

    /**
     * The last day it can be paid, as the buyer and Cornelia are told
     * it. The quote itself stays open until noon (UTC) of the day after,
     * so that the named day lasts to its end wherever in the United
     * States the buyer is (QuoteDraft::validUntilMoment()).
     */
    public function lastDay(): CarbonInterface
    {
        return $this->valid_until->copy()->subHours(self::HOURS_PAST_THE_LAST_DAY)->subSecond()->startOfDay();
    }

    /** Price and shipping together: what the buyer pays before any tax. */
    public function totalCents(): int
    {
        return $this->price_cents + $this->shipping_cents;
    }

    /** Sent, and past its date: it can no longer be opened to pay. */
    public function hasRunOut(): bool
    {
        return $this->state === QuoteState::Expired || ($this->state === QuoteState::Sent && ! $this->valid_until->isFuture());
    }

    public function expire(): bool
    {
        return $this->become(QuoteState::Expired, 'expired_at');
    }

    /**
     * @param  array<string, mixed>  $also
     */
    private function become(QuoteState $to, string $stamp, array $also = []): bool
    {
        return StateChange::apply($this, 'state', $to, QuoteState::thatCanBecome($to), [$stamp => now(), ...$also]);
    }
}
