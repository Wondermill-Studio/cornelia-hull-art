<?php

namespace App\Models;

use App\Enums\PhotoFace;
use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Models\Concerns\TrashesNeverDeletes;
use App\Models\Contracts\HasPhotographs;
use Database\Factories\PhotographFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;

/**
 * One photograph of a piece or of a made-to-order series, or picture of a
 * page (plan section 6).
 *
 * The row describes three kinds of file, none of which it writes itself:
 * the source on the `originals` disk (App\Photos\SourceStore: written once,
 * never changed or deleted), the generated sizes on the `derivatives` disk
 * (App\Photos\PhotoSizes), and their public copies (App\Photos\PhotoPublisher,
 * the only writer of the public disk).
 *
 * Removing is a soft delete and nothing deletes the row for good
 * (TrashesNeverDeletes, D-064). Nothing is mass-assignable: the actions in
 * App\Actions\Photos set what they change.
 *
 * @property int $id
 * @property int|null $artwork_id
 * @property int|null $page_id
 * @property int|null $series_id
 * @property PhotoState $state
 * @property int $position
 * @property string|null $label Her working word for it; seen only in the studio (D-241).
 * @property string|null $caption What visitors are shown beside it, if she wrote anything.
 * @property PhotoFace|null $face The side of the piece it shows for "Turn it over" (D-297); kept only as one of a pair.
 * @property string|null $alt_text
 * @property string $source_path Relative to the originals disk.
 * @property string $original_name
 * @property string $mime_type
 * @property int $byte_size
 * @property string $checksum_sha256
 * @property int $width After the orientation flag is applied.
 * @property int $height
 * @property string|null $source_ref
 * @property SizesState $sizes_state
 * @property array<string, array{width: int, height: int, bytes: int}>|null $sizes
 * @property string|null $sizes_error Why the sizes could not be made (a reason key): with state failed, there are none; with state ready, new ones could not be made and the earlier ones were kept.
 * @property int $sizes_attempts
 * @property Carbon|null $sizes_generated_at
 * @property string $public_token
 * @property int|null $replaced_by_id Removed: the photo that replaced it. Live, on a piece on the site: the replacement waiting for her Save (ReplacePhoto).
 * @property string|null $upload_id
 * @property int|null $uploaded_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Artwork|null $artwork
 * @property-read Page|null $page
 * @property-read Series|null $series
 */
class Photograph extends Model
{
    /** @use HasFactory<PhotographFactory> */
    use HasFactory, TrashesNeverDeletes;

    /** @var list<string> */
    protected $guarded = ['*'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'state' => 'live',
        'position' => 0,
        'sizes_state' => 'pending',
        'sizes_attempts' => 0,
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'state' => PhotoState::class,
            'sizes_state' => SizesState::class,
            'face' => PhotoFace::class,
            'sizes' => 'array',
            'position' => 'integer',
            'byte_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'sizes_attempts' => 'integer',
            'sizes_generated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Photograph $photo): void {
            if (blank($photo->public_token)) {
                $photo->public_token = self::newToken();
            }
        });
    }

    /** A random 128-bit folder name for the public copies. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** @return BelongsTo<Artwork, $this> */
    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class)->withTrashed();
    }

    /** @return BelongsTo<Page, $this> */
    public function page(): BelongsTo
    {
        return $this->belongsTo(Page::class)->withTrashed();
    }

    /** @return BelongsTo<Series, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(Series::class)->withTrashed();
    }

    /**
     * The column that names the owner of a photograph of this piece, page
     * or series: exactly one of the three is set on every row (checked by
     * the database).
     */
    public static function ownerColumn(Model&HasPhotographs $owner): string
    {
        return match (true) {
            $owner instanceof Artwork => 'artwork_id',
            $owner instanceof Page => 'page_id',
            $owner instanceof Series => 'series_id',
            default => throw new LogicException(class_basename($owner).' cannot have photographs.'),
        };
    }

    /**
     * The piece, page or series it belongs to, even one in the trash.
     */
    public function owner(): (Model&HasPhotographs)|null
    {
        return match (true) {
            $this->artwork_id !== null => $this->artwork,
            $this->page_id !== null => $this->page,
            default => $this->series,
        };
    }

    public function belongsToOwner(Model&HasPhotographs $owner): bool
    {
        return $this->getAttribute(self::ownerColumn($owner)) === $owner->getKey();
    }

    /**
     * @param  Builder<Photograph>  $query
     */
    public function scopeInOrder(Builder $query): void
    {
        $query->orderBy($this->qualifyColumn('position'))->orderBy($this->qualifyColumn('id'));
    }

    /**
     * @param  Builder<Photograph>  $query
     */
    public function scopeOf(Builder $query, Model&HasPhotographs $owner): void
    {
        $query->where($this->qualifyColumn(self::ownerColumn($owner)), $owner->getKey());
    }

    public function isLive(): bool
    {
        return $this->state === PhotoState::Live && ! $this->trashed();
    }

    /**
     * Whether it has sizes to show: made (ready), or made before and being
     * made again (regenerating), when the earlier ones serve until the new
     * ones replace them.
     */
    public function hasSizes(): bool
    {
        return in_array($this->sizes_state, [SizesState::Ready, SizesState::Regenerating], true)
            && is_array($this->sizes) && $this->sizes !== [];
    }

    /**
     * The address parameters of one of its sizes on a private studio route:
     * the photograph, the size, and `v`, when the sizes were made, so that
     * sizes made again get a new address and a browser never shows the old
     * picture from its cache.
     *
     * @return array{photo: int, size: string, v?: int}
     */
    public function sizeRouteParameters(string $size): array
    {
        $parameters = ['photo' => (int) $this->id, 'size' => $size];

        if ($this->sizes_generated_at !== null) {
            $parameters['v'] = $this->sizes_generated_at->getTimestamp();
        }

        return $parameters;
    }

    /** live, staged or removed: what the studio shows. */
    public function standing(): string
    {
        return $this->trashed() ? 'removed' : $this->state->value;
    }

    /** The source's file extension, from its decided type. */
    public function sourceExtension(): string
    {
        return Str::after($this->mime_type, 'image/') === 'jpeg' ? 'jpg' : Str::after($this->mime_type, 'image/');
    }
}
