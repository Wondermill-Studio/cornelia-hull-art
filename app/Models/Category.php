<?php

namespace App\Models;

use App\Models\Concerns\HasStableSlug;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
 * @property bool $on_home_page Shown among the home page's collections (D-305). Nothing else follows it.
 * @property int|null $cover_artwork_id The piece she chose to stand for it there. Kept while the piece is off the site or in the trash, but used only while it qualifies (PublicCatalog::covers()); replaced when the piece is moved to another collection (D-306).
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Artwork|null $coverArtwork The chosen piece, one in the trash included.
 */
#[Fillable(['name', 'singular', 'description', 'sort_order'])]
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory, HasStableSlug, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['on_home_page' => true];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'on_home_page' => 'boolean', 'cover_artwork_id' => 'integer'];
    }

    /** @return HasMany<Artwork, $this> */
    public function artworks(): HasMany
    {
        return $this->hasMany(Artwork::class);
    }

    /** @return BelongsTo<Artwork, $this> */
    public function coverArtwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class, 'cover_artwork_id')->withTrashed();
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
