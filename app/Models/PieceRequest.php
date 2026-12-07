<?php

namespace App\Models;

use App\Enums\RequestKind;
use App\Enums\RequestState;
use Database\Factories\PieceRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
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

    protected $table = 'requests';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['private_notes'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'state' => 'waiting',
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
            'quoted_at' => 'datetime',
            'declined_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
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

    /**
     * @param  Builder<PieceRequest>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->where($this->qualifyColumn('state'), RequestState::Waiting);
    }
}
