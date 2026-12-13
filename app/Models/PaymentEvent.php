<?php

namespace App\Models;

use App\Payments\CheckoutFacts;
use App\Payments\GatewayEvent;
use App\Payments\GatewayEventKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;

/**
 * One signed message from the gateway, kept (plan sections 5 and 6).
 *
 * A message is finished only when `applied_at` is set, and that is set in
 * the same transaction as the message's effects. One that is stored and
 * not applied is never passed over because its identifier is known: it is
 * applied when it comes again, or by the reconciliation run.
 *
 * What is kept of it (`payload`) is the facts it stated, as
 * CheckoutFacts::toStoredArray() gives them: the checkout's reference and
 * status, whether it was paid, the amounts, the currency, the order's
 * number and the refunds. The message's raw bytes are not kept, and
 * nothing about the buyer is: no name, email or address, and there is no
 * card data in such a message to begin with. A buyer's details are on the
 * order alone, fetched from the gateway when the message is applied.
 *
 * @property int $id
 * @property string $gateway
 * @property string $event_id The gateway's identifier; the same when it sends the message again.
 * @property GatewayEventKind $kind
 * @property string|null $reference The checkout it names, if any.
 * @property string|null $payment_reference The payment it names, if any.
 * @property array<string, mixed> $payload
 * @property Carbon $received_at
 * @property Carbon|null $applied_at
 * @property int $attempts
 * @property Carbon|null $next_attempt_at When the reconciliation run tries it next; a delivery from the gateway is tried whenever it comes.
 * @property string|null $last_error
 */
class PaymentEvent extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'attempts' => 0,
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'kind' => GatewayEventKind::class,
            'payload' => 'array',
            'received_at' => 'datetime',
            'applied_at' => 'datetime',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Messages from the gateway are never deleted.'));
    }

    /**
     * Store a verified message, once. Sent again, the row there already is
     * comes back, applied or not: the caller looks at isApplied(), never at
     * whether the identifier was known.
     */
    public static function keep(string $gateway, GatewayEvent $event): self
    {
        try {
            self::query()->toBase()->insert([
                'gateway' => $gateway,
                'event_id' => $event->id,
                'kind' => $event->kind->value,
                'reference' => $event->reference,
                'payment_reference' => $event->paymentReference,
                'payload' => json_encode($event->facts?->toStoredArray() ?? [], JSON_THROW_ON_ERROR),
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Stored before, by an earlier delivery or by one arriving at
            // this very moment. Only that is passed over: any other error
            // (an identifier too long to store whole) is an error.
        }

        return self::query()->where('gateway', $gateway)->where('event_id', $event->id)->firstOrFail();
    }

    /** The facts the message stated when it was made, without the buyer. */
    public function facts(): ?CheckoutFacts
    {
        return CheckoutFacts::fromArray($this->payload);
    }

    public function isApplied(): bool
    {
        return $this->applied_at !== null;
    }

    /**
     * Received and never applied, oldest first: what reconciliation takes up.
     *
     * @param  Builder<PaymentEvent>  $query
     */
    public function scopeUnapplied(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('applied_at'))
            ->orderBy($this->qualifyColumn('received_at'))
            ->orderBy($this->qualifyColumn('id'));
    }

    /**
     * Say the message's effects are made. Called inside the transaction
     * that makes them, so that the two are stored together or not at all.
     * Conditional, so it happens once: false if it was applied before.
     */
    public function markApplied(): bool
    {
        $at = now();

        $applied = self::query()->whereKey($this->id)->whereNull('applied_at')
            ->toBase()->update(['applied_at' => $at, 'last_error' => null]) === 1;

        if ($applied) {
            $this->forceFill(['applied_at' => $at, 'last_error' => null])->syncOriginalAttributes(['applied_at', 'last_error']);
        }

        return $applied;
    }

    /** Past this many failures the count stands still: it is a number for people, not a clock. */
    public const MOST_ATTEMPTS = 1_000_000;

    /**
     * Note that applying it failed, and when the reconciliation run is to
     * try it next: after a minute, then two, four… up to six hours, so
     * that a message that can never be applied does not cost a question
     * to the gateway every minute for ever. Called outside the
     * transaction that was undone, so that the note is kept.
     *
     * @param  string  $error  For the log and the studio. Never a buyer's details.
     */
    public function noteFailure(string $error): void
    {
        $wait = min(360, 2 ** min(9, $this->attempts));

        self::query()->whereKey($this->id)->toBase()->update([
            'attempts' => $this->getConnection()->raw('least(attempts + 1, '.self::MOST_ATTEMPTS.')'),
            'next_attempt_at' => now()->addMinutes($wait),
            'last_error' => Str::limit($error, 480, '…'),
        ]);

        $this->refresh();
    }
}
