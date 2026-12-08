<?php

namespace App\Models;

use App\Casts\CleanRichText;
use App\Enums\ListingStatus;
use App\Enums\SeriesOrderMode;
use App\Enums\StudioPermission;
use App\Models\Concerns\HasLockVersion;
use App\Models\Concerns\HasPhotographs;
use App\Models\Concerns\HasStableSlug;
use App\Models\Concerns\TrashesNeverDeletes;
use App\Models\Contracts\HasPhotographs as PhotoOwner;
use Carbon\CarbonInterface;
use Database\Factories\SeriesFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A made-to-order series (plan section 9, D-171): a predefined collection
 * from which Cornelia makes a piece to order, in a chosen style. Always
 * "series", never "theme", which means the site's visual themes.
 *
 * A listing like a piece (Artwork), and it keeps the same rules: status,
 * address and first-publication time change only through publish(),
 * unpublish() and archive(); the address is made at the first publication
 * and never changes; public code reads series only through
 * scopePublished(); it is trashed, never deleted. It has photographs as a
 * piece has, and each style says which of them show it (SeriesStyle).
 *
 * @property int $id
 * @property string $title
 * @property string|null $slug
 * @property string|null $summary
 * @property string|null $description Rich text, cleaned on write.
 * @property ListingStatus $status
 * @property SeriesOrderMode $order_mode
 * @property int|null $base_price_cents
 * @property string|null $lead_time
 * @property bool $accepts_notes Whether a buyer may write a note with a piece from it (D-174).
 * @property string|null $note_prompt Her words above the note's box; empty, the site's own.
 * @property int|null $sort_order
 * @property string|null $source_ref Only on the development samples (App\Demo\SampleSeries).
 * @property int $lock_version
 * @property string|null $last_save_id The last save that changed it (App\Saving\RecordSaver).
 * @property Carbon|null $published_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, SeriesStyle> $styles
 * @property-read Collection<int, SeriesOption> $options
 * @property-read Collection<int, Photograph> $photographs Not removed, in order.
 */
#[Fillable(['title', 'summary', 'description', 'order_mode', 'base_price_cents', 'lead_time', 'accepts_notes', 'note_prompt', 'sort_order'])]
class Series extends Model implements PhotoOwner
{
    /** @use HasFactory<SeriesFactory> */
    use HasFactory, HasLockVersion, HasPhotographs, HasStableSlug, TrashesNeverDeletes;

    protected $table = 'series';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'title' => '',
        'status' => 'draft',
        'order_mode' => 'approved_first',
        'accepts_notes' => true,
        'lock_version' => 0,
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'description' => CleanRichText::using(pictures: false),
            'status' => ListingStatus::class,
            'order_mode' => SeriesOrderMode::class,
            'base_price_cents' => 'integer',
            'accepts_notes' => 'boolean',
            'sort_order' => 'integer',
            'lock_version' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Series $series): void {
            if ($series->status === ListingStatus::Published && ($series->slug === null || $series->published_at === null)) {
                throw new LogicException('A series goes on the site with publish(), which gives it its address and first-published time.');
            }

            if ($series->exists && $series->isDirty('published_at') && $series->getOriginal('published_at') !== null) {
                throw new LogicException('The first-published time never changes.');
            }
        });
    }

    /**
     * A draft may be saved before it has a title; an empty title is stored as ''.
     *
     * @return Attribute<string, string|null>
     */
    protected function title(): Attribute
    {
        return Attribute::set(fn (?string $value): string => trim((string) $value));
    }

    // Relations ------------------------------------------------------------

    /**
     * Every style, active or not, in order. Public code takes only the
     * active ones.
     *
     * @return HasMany<SeriesStyle, $this>
     */
    public function styles(): HasMany
    {
        return $this->hasMany(SeriesStyle::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<SeriesOption, $this> */
    public function options(): HasMany
    {
        return $this->hasMany(SeriesOption::class)->orderBy('sort_order')->orderBy('id');
    }

    // Photographs ----------------------------------------------------------

    /**
     * A series is catalog content, as a piece is: whoever may change
     * artwork may change it. It holds nothing about any buyer.
     */
    public function photoPermission(): StudioPermission
    {
        return StudioPermission::ManageArtwork;
    }

    public function isOnSite(): bool
    {
        return $this->status === ListingStatus::Published && ! $this->trashed();
    }

    public function photoOwnerKind(): string
    {
        return 'series';
    }

    // Scopes ---------------------------------------------------------------

    /**
     * The only way public code reads series: on the site and not in the
     * trash. Holds even on a query that asked for trashed rows.
     *
     * @param  Builder<Series>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), ListingStatus::Published)
            ->whereNull($this->qualifyColumn('deleted_at'));
    }

    /**
     * The studio's order, which the site's list follows: by `sort_order`,
     * those without one last, then the oldest first.
     *
     * @param  Builder<Series>  $query
     */
    public function scopeInListOrder(Builder $query): void
    {
        $query->orderByRaw('series.sort_order is null')
            ->orderBy('series.sort_order')
            ->orderBy('series.id');
    }

    // Lifecycle ------------------------------------------------------------

    public function isOrderedDirectly(): bool
    {
        return $this->order_mode === SeriesOrderMode::Direct;
    }

    /**
     * Put the series on the site. The first time, this also gives it its
     * address (made from the title now, unique) and its first-published
     * time; neither changes afterwards. Checking that it is complete enough
     * to publish is the caller's job.
     *
     * @param  int|null  $ifVersion  Save only if the stored lock version is still this.
     */
    public function publish(?CarbonInterface $at = null, ?int $ifVersion = null): static
    {
        if ($this->trashed()) {
            throw new LogicException('A series in the trash cannot be published. Restore it first.');
        }

        if ($this->slug === null) {
            $this->slug = static::uniqueSlugFor($this->title);
        }

        if ($this->published_at === null) {
            $this->setAttribute('published_at', $at ?? now());
        }

        $this->status = ListingStatus::Published;

        return $this->persist($ifVersion);
    }

    /** Off the site and back to a draft. Address and first-published time are kept. */
    public function unpublish(?int $ifVersion = null): static
    {
        $this->status = ListingStatus::Draft;

        return $this->persist($ifVersion);
    }

    /** Kept but hidden. Address and first-published time are kept. */
    public function archive(?int $ifVersion = null): static
    {
        $this->status = ListingStatus::Archived;

        return $this->persist($ifVersion);
    }

    private function persist(?int $ifVersion): static
    {
        $ifVersion === null ? $this->save() : $this->saveIfVersion($ifVersion);

        return $this;
    }

    protected function generatesSlugOnCreate(): bool
    {
        return false;
    }
}
