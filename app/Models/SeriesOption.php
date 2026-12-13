<?php

namespace App\Models;

use Database\Factories\SeriesOptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One answer to one of a series' other choices: the choice it belongs to
 * (`group_label`, "Size") and the answer (`label`, "Large"), with what it
 * adds to or takes off the price, in whole cents.
 *
 * @property int $id
 * @property int $series_id
 * @property string $group_label
 * @property string $label
 * @property int $price_adjustment_cents May be negative.
 * @property bool $is_active
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Series $series
 */
#[Fillable(['series_id', 'group_label', 'label', 'price_adjustment_cents', 'is_active', 'sort_order'])]
class SeriesOption extends Model
{
    /** @use HasFactory<SeriesOptionFactory> */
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
}
