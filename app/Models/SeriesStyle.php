<?php

namespace App\Models;

use Database\Factories\SeriesStyleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A style within a series (Pig, Sheep, Chicken), with what it adds to or
 * takes off the series' price, in whole cents (D-173).
 *
 * Which of the series' photographs show the style is a list of its own
 * (`photograph_series_style`), in the style's own order: its first is the
 * main one when the style is chosen. One photograph may show several
 * styles; no file is stored twice. Only photographs of its own series
 * belong in the list; whoever writes it checks that.
 *
 * @property int $id
 * @property int $series_id
 * @property string $label
 * @property int $price_adjustment_cents May be negative.
 * @property bool $is_active
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Series $series
 */
#[Fillable(['series_id', 'label', 'price_adjustment_cents', 'is_active', 'sort_order'])]
class SeriesStyle extends Model
{
    /** @use HasFactory<SeriesStyleFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'price_adjustment_cents' => 0,
        'is_active' => true,
        'sort_order' => 0,
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'price_adjustment_cents' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<Series, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(Series::class)->withTrashed();
    }

    /**
     * The photographs that show this style and are not removed, in the
     * style's order.
     *
     * @return BelongsToMany<Photograph, $this>
     */
    public function photographs(): BelongsToMany
    {
        return $this->belongsToMany(Photograph::class, 'photograph_series_style')
            ->withPivot('position')
            ->orderBy('photograph_series_style.position')
            ->orderBy('photographs.id');
    }
}
