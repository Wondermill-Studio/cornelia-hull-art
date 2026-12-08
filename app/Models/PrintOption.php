<?php

namespace App\Models;

use Database\Factories\PrintOptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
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

    /** @return BelongsTo<Artwork, $this> */
    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class);
    }
}
