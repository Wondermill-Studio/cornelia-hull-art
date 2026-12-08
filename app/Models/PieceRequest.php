<?php

namespace App\Models;

use App\Enums\RequestKind;
use App\Enums\RequestState;
use App\Security\LinkToken;
use Database\Factories\PieceRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;

/**
 * What a visitor asked Cornelia to make, and how to reply (plan section 9):
 * a row of `requests`. Either a piece from a series, with the style and
 * choices as they were when she asked (`chosen`), or an individual
 * commission, with the guided form's answers (`answers`). The class is not
 * called Request so that it is never mistaken for an HTTP request.
 *
 * Everything in it but the private notes was typed by a stranger: plain
 * text, shown escaped everywhere. It holds a person's name and address for
 * replies, so only those who may see orders see it. A request is never an
 * order and never a price: a quote (Quote) is what Cornelia agrees to, and
 * an order what was paid for (D-166). Nothing deletes one.
 *
 * @property int $id
 * @property RequestKind $kind
 * @property string $public_token
 * @property int $quantity
 * @property array<string, mixed>|null $draft
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property Carbon|null $requester_details_removed_at
 * @property int|null $series_id
 * @property int|null $series_style_id
 * @property array<string, mixed>|null $chosen
 * @property array<string, mixed>|null $answers
 * @property string|null $message
 * @property string $name
 * @property string $email
 * @property RequestState $state
 * @property string|null $private_notes
 * @property string|null $decline_note
 * @property Carbon|null $quoted_at
 * @property Carbon|null $declined_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Series|null $series
 * @property-read SeriesStyle|null $style
 * @property-read Collection<int, Quote> $quotes
 */
class PieceRequest extends Model
{
    /** @use HasFactory<PieceRequestFactory> */
    use HasFactory;

    use Notifiable;

    /** What says who asked: blanked by App\Shop\Requests\RemoveRequesterDetails. */
    public const REQUESTER_DETAILS = ['name', 'email'];

    /** How many of a piece from a series one request may ask for. */
    public const MAX_QUANTITY = 5;

    protected $table = 'requests';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['private_notes', 'public_token', 'draft'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'state' => 'waiting',
        'quantity' => 1,
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'kind' => RequestKind::class,
            'state' => RequestState::class,
            'chosen' => 'array',
            'answers' => 'array',
            'draft' => 'array',
            'quantity' => 'integer',
            'closed_at' => 'datetime',
            'requester_details_removed_at' => 'datetime',
            'quoted_at' => 'datetime',
            'declined_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (PieceRequest $request): void {
            if (blank($request->public_token)) {
                $request->public_token = Str::random(LinkToken::LENGTH);
            }
        });

        static::deleting(fn () => throw new LogicException('Requests from visitors are never deleted.'));
    }

    /**
     * The series asked about, also when it has since been moved to the trash.
     *
     * @return BelongsTo<Series, $this>
     */
    public function series(): BelongsTo
    {
        return $this->belongsTo(Series::class)->withTrashed();
    }

    /** @return BelongsTo<SeriesStyle, $this> */
    public function style(): BelongsTo
    {
        return $this->belongsTo(SeriesStyle::class, 'series_style_id');
    }

    /** @return HasMany<Quote, $this> */
    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class, 'request_id')->orderBy('id');
    }

    /** @return HasMany<RequestEmail, $this> */
    public function emails(): HasMany
    {
        return $this->hasMany(RequestEmail::class, 'request_id')->orderBy('id');
    }

    /**
     * The request the address of a requester's page opens, or null. Only
     * a value with the shape of a token is looked up at all.
     */
    public static function findByToken(mixed $token): ?self
    {
        if (LinkToken::hashIfWellFormed($token) === null) {
            return null;
        }

        return self::query()->where('public_token', $token)->first();
    }

    /**
     * The quote that can be paid, is being withdrawn or was paid: at most
     * one (`quotes.live_request_id`).
     */
    public function liveQuote(): ?Quote
    {
        return $this->quotes->first(fn (Quote $quote): bool => $quote->state->isLive());
    }

    /** The quote sent last, whatever became of it. */
    public function lastQuote(): ?Quote
    {
        return $this->quotes->last();
    }

    /**
     * Where an email to the requester goes: nowhere once her details were
     * removed.
     *
     * @return array<string, string>|string|null
     */
    public function routeNotificationForMail(): array|string|null
    {
        if (blank($this->email) || $this->requester_details_removed_at !== null) {
            return null;
        }

        return filled($this->name) ? [(string) $this->email => (string) $this->name] : (string) $this->email;
    }

    /** "A request for a piece from “Farmyard Animals”" or "A commission request": never who asked. */
    public function inWords(): string
    {
        if ($this->kind === RequestKind::Commission) {
            return 'Commission request';
        }

        $series = is_string($this->chosen['series'] ?? null) ? trim($this->chosen['series']) : '';

        return $series === '' ? 'Request for a made-to-order piece' : 'Request for a piece from “'.$series.'”';
    }

    /**
     * @param  Builder<PieceRequest>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->where($this->qualifyColumn('state'), RequestState::Waiting);
    }
}
