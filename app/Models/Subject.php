<?php

namespace App\Models;

use App\Models\Concerns\HasStableSlug;
use Database\Factories\SubjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A subject a piece can be tagged with (Landscapes, Wildlife, ...). Managed in
 * Site settings; removing one moves it to the trash.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
#[Fillable(['name', 'sort_order'])]
class Subject extends Model
{
    /** @use HasFactory<SubjectFactory> */
    use HasFactory, HasStableSlug, SoftDeletes;

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    /** @return BelongsToMany<Artwork, $this> */
    public function artworks(): BelongsToMany
    {
        return $this->belongsToMany(Artwork::class);
    }

    /**
     * @param  Builder<Subject>  $query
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
