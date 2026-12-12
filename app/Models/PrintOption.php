<?php

namespace App\Models;

use App\Shop\PrintStock;
use Database\Factories\PrintOptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A print offered for a piece, at a price in whole cents. A NULL stock means
 * unlimited.
 *
 * @property int $id
 * @property int $artwork_id
 * @property string $label
 * @property int $price_cents
 * @property int|null $stock
 * @property bool $is_active
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Artwork $artwork
 */
#[Fillable(['artwork_id', 'label', 'price_cents', 'stock', 'is_active', 'sort_order'])]
class PrintOption extends Model
{
    /** @use HasFactory<PrintOptionFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'sort_order' => 0,
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'stock' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Print sizes on offer: active, named, priced, and not sold out. The
     * rule isOnOffer() applies to one size, written for the database.
     *
     * @param  Builder<PrintOption>  $query
     */
    public function scopeOnOffer(Builder $query): void
    {
        $query->where($this->qualifyColumn('is_active'), true)
            ->whereRaw("trim(print_options.label) <> ''")
            ->where($this->qualifyColumn('price_cents'), '>', 0);

        PrintStock::whereNotSoldOut($query);
    }

    /**
     * Whether this size is on offer: active, named, priced, and with some
     * left (PrintStock::isSoldOut()).
     *
     * @param  array<int, int>  $reserved  From PrintStock::reservedFor().
     */
    public function isOnOffer(array $reserved): bool
    {
        return $this->is_active && trim($this->label) !== '' && $this->price_cents > 0 && ! PrintStock::isSoldOut($this, $reserved);
    }

    /** @return BelongsTo<Artwork, $this> */
    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class);
    }
}
