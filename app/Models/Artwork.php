<?php

namespace App\Models;

use App\Actions\Studio\ManageCollections;
use App\Casts\CleanRichText;
use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Enums\SalesMethod;
use App\Enums\StudioPermission;
use App\Models\Concerns\HasLockVersion;
use App\Models\Concerns\HasPhotographs;
use App\Models\Concerns\HasStableSlug;
use App\Models\Concerns\TrashesNeverDeletes;
use App\Models\Contracts\HasPhotographs as PhotoOwner;
use Carbon\CarbonInterface;
use Database\Factories\ArtworkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One piece in the catalog.
 *
 * Status, address and first-publication time are changed only by publish(),
 * unpublish() and archive(), never by mass assignment or as a side effect of
 * save(). The address (`slug`) is NULL until the first publication, is made
 * from the title then, and never changes again. `published_at` is likewise set
 * once. Public code reads pieces only through scopePublished(). The private
 * note is hidden from serialization, so a model handed to a page never leaks
 * it; studio code that needs it calls makeVisible('private_note').
 *
 * @property int $id
 * @property int|null $category_id
 * @property string $title
 * @property string|null $slug
 * @property string|null $summary
 * @property string|null $description Rich text, cleaned on write.
 * @property ListingStatus $status
 * @property Availability $availability
 * @property SalesMethod $sales_method How it is offered, apart from whether it can be had (D-178).
 * @property string|null $year
 * @property string|null $medium
 * @property string|null $support
 * @property string|null $dimensions
 * @property int|null $price_cents
 * @property bool $is_featured
 * @property bool $summary_featured_only Her sentence is for the home page alone, not the piece's page (D-300).
 * @property int|null $sort_order
 * @property string|null $private_note
 * @property string|null $source_ref
 * @property int $lock_version
 * @property string|null $last_save_id The last save that changed it (App\Saving\RecordSaver).
 * @property Carbon|null $published_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Category|null $category
 * @property-read Collection<int, Subject> $subjects
 * @property-read Collection<int, PrintOption> $printOptions
 * @property-read Collection<int, Photograph> $photographs Not removed, in order.
 * @property-read ArtworkThumbnail|null $thumbnail Her authored thumbnail, if she made one.
 */
#[Fillable([
    'category_id', 'title', 'summary', 'summary_featured_only', 'description', 'availability', 'sales_method', 'year', 'medium',
    'support', 'dimensions', 'price_cents', 'is_featured', 'sort_order', 'private_note',
])]
#[Hidden(['private_note'])]
class Artwork extends Model implements PhotoOwner
{
    /** @use HasFactory<ArtworkFactory> */
    use HasFactory, HasLockVersion, HasPhotographs, HasStableSlug, TrashesNeverDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'title' => '',
        'status' => 'draft',
        'availability' => 'not_for_sale',
        // A new piece is shown only until she says it is for sale. Only new
        // pieces: the stored value of an existing one is never reread from
        // this (the column's own default, fixed_price, is what pieces made
        // before there was a choice were given, D-178).
        'sales_method' => 'display_only',
        'is_featured' => false,
        'summary_featured_only' => false,
        'lock_version' => 0,
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            // No pictures by address: the editor offers none, and every
            // image the site shows comes from the photo publisher.
            'description' => CleanRichText::using(pictures: false),
            'status' => ListingStatus::class,
            'availability' => Availability::class,
            'sales_method' => SalesMethod::class,
            'price_cents' => 'integer',
            'is_featured' => 'boolean',
            'summary_featured_only' => 'boolean',
            'sort_order' => 'integer',
            'lock_version' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // A collection whose cover is moved away gets another (D-306).
        static::updated(function (Artwork $artwork): void {
            $from = $artwork->getOriginal('category_id');

            if ($from !== null && $artwork->wasChanged('category_id')) {
                app(ManageCollections::class)->pieceMoved($artwork, (int) $from);
            }
        });

        static::saving(function (Artwork $artwork): void {
            if ($artwork->status === ListingStatus::Published && ($artwork->slug === null || $artwork->published_at === null)) {
                throw new LogicException('A piece goes on the site with publish(), which gives it its address and first-published time.');
            }

            if ($artwork->exists && $artwork->isDirty('published_at') && $artwork->getOriginal('published_at') !== null) {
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

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsToMany<Subject, $this> */
    public function subjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class)->orderBy('subjects.sort_order')->orderBy('subjects.id');
    }

    /** @return HasMany<PrintOption, $this> */
    public function printOptions(): HasMany
    {
        return $this->hasMany(PrintOption::class)->orderBy('sort_order')->orderBy('id');
    }

    // Photographs ----------------------------------------------------------

    /**
     * The authored thumbnail, if she made one: a definition of which part
     * of one of its photographs stands for the piece in lists
     * (App\Site\PieceMedia decides where it is shown).
     *
     * @return HasOne<ArtworkThumbnail, $this>
     */
    public function thumbnail(): HasOne
    {
        return $this->hasOne(ArtworkThumbnail::class);
    }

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
        return 'artwork';
    }

    // Scopes ---------------------------------------------------------------

    /**
     * The only way public code reads pieces: on the site and not in the trash.
     * Holds even on a query that asked for trashed rows.
     *
     * @param  Builder<Artwork>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), ListingStatus::Published)
            ->whereNull($this->qualifyColumn('deleted_at'));
    }

    /**
     * The default order everywhere (D-083): curation position where set, lowest
     * first and unset last; then most recently first-published; then most
     * recently created; then newest row, so the order is never ambiguous.
     *
     * @param  Builder<Artwork>  $query
     */
    public function scopeInDefaultOrder(Builder $query): void
    {
        $query->orderByRaw('artworks.sort_order is null')
            ->orderBy($this->qualifyColumn('sort_order'))
            ->orderByRaw('artworks.published_at is null')
            ->orderByDesc($this->qualifyColumn('published_at'))
            ->orderByDesc($this->qualifyColumn('created_at'))
            ->orderByDesc($this->qualifyColumn('id'));
    }

    /**
     * Pieces whose original is offered for sale: at a set price, with a
     * price, and still to be had. The same rule as isOriginalOnOffer(),
     * written for the database. A piece a buyer holds this minute is still
     * on offer; it only cannot be put in a second cart (canBeBought()).
     *
     * @param  Builder<Artwork>  $query
     */
    public function scopeOriginalOnOffer(Builder $query): void
    {
        $query->where($this->qualifyColumn('sales_method'), SalesMethod::FixedPrice)
            ->whereIn($this->qualifyColumn('availability'), [Availability::Available, Availability::OnHold])
            ->where($this->qualifyColumn('price_cents'), '>', 0);
    }

    /**
     * Pieces with at least one print that is on offer (PrintOption::scopeOnOffer()),
     * whatever has become of the original.
     *
     * @param  Builder<Artwork>  $query
     */
    public function scopeWithPrintsOnOffer(Builder $query): void
    {
        $query->whereHas('printOptions', fn (Builder $prints) => $prints->onOffer());
    }

    // Selling --------------------------------------------------------------

    /**
     * Whether the original is offered for sale: at a set price, priced,
     * and available or held by a buyer for the moment. A piece that is
     * shown only is never on offer, whatever its availability says.
     */
    public function isOriginalOnOffer(): bool
    {
        return $this->sales_method === SalesMethod::FixedPrice
            && in_array($this->availability, [Availability::Available, Availability::OnHold], true)
            && $this->price_cents !== null && $this->price_cents > 0;
    }

    /**
     * Her sentence as the piece's own page may use it: under the title and
     * as the page's description for search engines. None when she keeps the
     * sentence for the home page alone (D-300); the Featured part of the
     * home page and "Turn it over" read `summary` itself.
     */
    public function summaryForItsPage(): ?string
    {
        return $this->summary_featured_only ? null : $this->summary;
    }

    /**
     * Whether the original was offered for sale and has been sold. A piece
     * that is shown only is not "sold" on the site: it was never for sale
     * there.
     */
    public function isOriginalSold(): bool
    {
        return $this->sales_method === SalesMethod::FixedPrice && $this->availability === Availability::Sold;
    }

    /**
     * Whether the piece must have a price: only one offered at a fixed
     * price that can be had. A piece that is shown only, or not for sale,
     * needs none (D-178).
     */
    public function needsPrice(): bool
    {
        return $this->sales_method === SalesMethod::FixedPrice && $this->availability === Availability::Available;
    }

    /**
     * Whether the shop may sell the original as it stands: offered at a
     * fixed price, available, and priced. Whether it is on the site, and
     * whether someone else is buying it this minute, are asked elsewhere.
     */
    public function canBeBought(): bool
    {
        return $this->needsPrice() && $this->price_cents !== null && $this->price_cents > 0;
    }

    // Lifecycle ------------------------------------------------------------

    /**
     * Put the piece on the site. The first time, this also gives it its address
     * (made from the title now, unique) and its first-published time; neither
     * changes on later publications. Checking that the piece is complete enough
     * to publish is the caller's job.
     *
     * @param  CarbonInterface|null  $at  The first-published time, if it is not now. Ignored after the first publication.
     * @param  int|null  $ifVersion  Save only if the stored lock version is still this.
     */
    public function publish(?CarbonInterface $at = null, ?int $ifVersion = null): static
    {
        if ($this->trashed()) {
            throw new LogicException('A piece in the trash cannot be published. Restore it first.');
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

    /**
     * Take the piece off the site and back to being a draft. Address and
     * first-published time are kept.
     */
    public function unpublish(?int $ifVersion = null): static
    {
        $this->status = ListingStatus::Draft;

        return $this->persist($ifVersion);
    }

    /**
     * Keep the piece but hide it ("Hidden"). Address and first-published time
     * are kept.
     */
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
