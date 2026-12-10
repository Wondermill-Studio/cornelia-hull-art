<?php

namespace App\Models;

use App\Models\Concerns\HasStableSlug;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A collection of the gallery (Stones, Painted objects, Paintings and
 * drawings, ...). Three are seeded; they are managed in Site settings
 * afterwards. Removing one keeps it (D-064): its pieces still point at it,
 * and everything that reads collections passes over it until it is brought
 * back.
 *
 * @property int $id
 * @property string $name
 * @property string $singular
 * @property string $slug
 * @property string|null $description
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
#[Fillable(['name', 'singular', 'description', 'sort_order'])]
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory, HasStableSlug, SoftDeletes;

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    /** @return HasMany<Artwork, $this> */
    public function artworks(): HasMany
    {
        return $this->hasMany(Artwork::class);
    }

    /**
     * @param  Builder<Category>  $query
     */
    public function scopeInOrder(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('id');
    }

    protected function slugSourceColumn(): string
    {
        return 'name';
    }
}
