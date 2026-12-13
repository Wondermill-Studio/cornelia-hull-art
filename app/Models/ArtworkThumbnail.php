<?php

namespace App\Models;

use App\Enums\SizesState;
use App\Photos\DerivativeStore;
use App\Photos\Thumbnails\ThumbnailCrop;
use App\Photos\Thumbnails\ThumbnailMask;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A piece's authored thumbnail (docs/plans/thumbnail-authoring.md): a
 * definition, never a picture. It names one of the piece's photographs as
 * its source and the part of it to show; the source file is only ever read.
 *
 * Like a photograph, the row describes files it does not write itself:
 * the cropped sizes on the `derivatives` disk (App\Photos\ThumbnailSizes)
 * and their public copies (App\Photos\PhotoPublisher, the only writer of
 * the public disk). `rendered` says what those files were made from; the
 * definition may have moved on since (a new crop waiting for the queue),
 * and then the earlier files serve until the new ones replace them.
 *
 * Written only by the piece's own save (App\Saving\ArtworkForm) and by
 * ThumbnailSizes. Nothing is mass-assignable.
 *
 * @property int $id
 * @property int $artwork_id
 * @property int $photograph_id The source: a photograph of the same piece.
 * @property float $crop_x
 * @property float $crop_y
 * @property float $crop_width
 * @property float $crop_height
 * @property string $preset square, landscape, portrait, original or free: a hint for the editor only.
 * @property array{type: string}|null $mask
 * @property bool $hides_source
 * @property array<string, mixed>|null $rendered What is on disk: `key`, `photograph_id`, `crop` and `sizes` (name => width, height, bytes).
 * @property SizesState $render_state
 * @property string|null $render_error
 * @property int $render_attempts
 * @property Carbon|null $rendered_at
 * @property string $public_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Artwork|null $artwork
 * @property-read Photograph|null $photograph
 */
class ArtworkThumbnail extends Model
{
    public const PRESETS = ['square', 'landscape', 'portrait', 'original', 'free'];

    /** @var list<string> */
    protected $guarded = ['*'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'preset' => 'free',
        'hides_source' => false,
        'render_state' => 'pending',
        'render_attempts' => 0,
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'crop_x' => 'float',
            'crop_y' => 'float',
            'crop_width' => 'float',
            'crop_height' => 'float',
            'mask' => 'array',
            'hides_source' => 'boolean',
            'rendered' => 'array',
            'render_state' => SizesState::class,
            'render_attempts' => 'integer',
            'rendered_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ArtworkThumbnail $thumbnail): void {
            if (blank($thumbnail->public_token)) {
                $thumbnail->public_token = Photograph::newToken();
            }
        });
    }

    /** @return BelongsTo<Artwork, $this> */
    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class)->withTrashed();
    }

    /** @return BelongsTo<Photograph, $this> */
    public function photograph(): BelongsTo
    {
        return $this->belongsTo(Photograph::class)->withTrashed();
    }

    public function crop(): ThumbnailCrop
    {
        return ThumbnailCrop::fit($this->crop_x, $this->crop_y, $this->crop_width, $this->crop_height);
    }

    /**
     * The mask, if it is one this version knows.
     *
     * @return array{type: string}|null
     */
    public function knownMask(): ?array
    {
        return ThumbnailMask::normalize($this->mask);
    }

    /**
     * Names what a render of the definition as it stands would be made
     * from: the source, the crop, and the widths and quality in
     * configuration. A render made with another key is out of date. The
     * mask, the preset and hiding the source change no file and are not
     * part of it.
     */
    public function definitionKey(): string
    {
        return hash('sha256', (string) json_encode([
            $this->photograph_id,
            $this->crop()->toArray(),
            DerivativeStore::thumbnailWidths(),
            (int) config('photos.webp_quality', 82),
        ]));
    }

    /**
     * Whether there are files to show: a render was made, of whichever
     * definition.
     */
    public function hasRender(): bool
    {
        return $this->renderedPhotographId() !== null && $this->renderedSizes() !== [];
    }

    /** Whether the files on disk are of the definition as it stands. */
    public function isCurrent(): bool
    {
        return $this->hasRender() && ($this->rendered['key'] ?? null) === $this->definitionKey();
    }

    /** The photograph the files on disk were cut from. */
    public function renderedPhotographId(): ?int
    {
        $id = $this->rendered['photograph_id'] ?? null;

        return is_int($id) ? $id : null;
    }

    /**
     * The sizes on disk with their true pixel sizes, by name.
     *
     * @return array<string, array{width: int, height: int}>
     */
    public function renderedSizes(): array
    {
        $sizes = [];
        $recorded = $this->rendered['sizes'] ?? [];

        foreach (is_array($recorded) ? $recorded : [] as $name => $size) {
            $width = is_array($size) && is_int($size['width'] ?? null) ? $size['width'] : 0;
            $height = is_array($size) && is_int($size['height'] ?? null) ? $size['height'] : 0;

            if ($width > 0 && $height > 0 && in_array((string) $name, DerivativeStore::thumbnailNames(), true)) {
                $sizes[(string) $name] = ['width' => $width, 'height' => $height];
            }
        }

        return $sizes;
    }
}
