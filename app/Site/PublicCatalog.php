<?php

namespace App\Site;

use App\Catalog\PurchaseFilter;
use App\Enums\PhotoFace;
use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\Series;
use App\Models\Subject;
use App\Support\SiteSettings;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Every read the public site makes of the catalog and the pages, in one
 * place (Phase 4 plan, section 3). Public controllers read nothing else.
 *
 * A piece is public when it is published and not in the trash (the model's
 * `published` scope) AND at least one of its photographs is public. A piece
 * on the site without a photograph that can be shown is treated as not
 * public at all: it is not listed, not counted and its address answers
 * "not found", like a draft. Pieces normally cannot reach the site without
 * one (D-129); this keeps the rule whole when one does (a fixture, a
 * future import, a failed regeneration).
 *
 * Whether a photograph is public is PhotoPublisher's decision; the query
 * below is the same rule written in SQL so lists can be filtered, counted
 * and paged in the database. PublicImages then asks PhotoPublisher for
 * every address, so nothing it would refuse is ever shown even if the two
 * disagreed; tests/Feature/Site/PublicPhotoRuleTest.php checks that they
 * agree for every state of a photograph.
 *
 * A made-to-order series is public by the same rule (seriesQuery()), and
 * of its styles only those that are offered are read.
 *
 * Only published fields are read. Staged edits of a piece that is on the
 * site do not exist on the server, except staged photographs, which are
 * not live and so never public (D-082).
 */
final class PublicCatalog
{
    public const PER_PAGE = 24;

    /** The most featured pieces the home page offers to choose among. */
    public const FEATURED_LIMIT = 6;

    /** How many of the newest pieces stand in while none is marked as featured. */
    public const FEATURED_FALLBACK = 3;

    /**
     * Public pieces, in no particular order.
     *
     * @return Builder<Artwork>
     */
    public function pieces(): Builder
    {
        return Artwork::query()
            ->published()
            ->whereHas('photographs', fn (Builder $photos) => self::publicPhotos($photos));
    }

    /**
     * Narrows a query of photographs (of a public piece) to the ones that
     * can be shown: live (not staged), not removed, with their sizes made.
     *
     * @param  Builder<Photograph>  $photos
     * @return Builder<Photograph>
     */
    public static function publicPhotos(Builder $photos): Builder
    {
        return $photos
            ->where('photographs.state', PhotoState::Live)
            ->whereIn('photographs.sizes_state', [SizesState::Ready, SizesState::Regenerating])
            ->whereNotNull('photographs.sizes')
            ->whereRaw('json_length(photographs.sizes) > 0');
    }

    /**
     * Eager-loads what a card or the artwork page needs: the collection,
     * the prints she offers (for the card's print flag), and the public
     * photographs in her order, each told its piece so that PhotoPublisher
     * does not read it again.
     *
     * @param  Builder<Artwork>  $query
     * @return Builder<Artwork>
     */
    public function withCardData(Builder $query): Builder
    {
        return $query->with([
            'category',
            // Her authored thumbnail, if any: PieceMedia decides whether it is shown.
            'thumbnail',
            'printOptions' => function (HasMany $prints): void {
                $prints->where('is_active', true);
            },
            'photographs' => function (HasMany $photos): void {
                /** @var HasMany<Photograph, Artwork> $photos */
                self::publicPhotos($photos->getQuery());
            },
        ]);
    }

    /**
     * @param  Collection<int, Artwork>  $pieces
     */
    public static function linkPhotosToPieces(Collection $pieces): void
    {
        foreach ($pieces as $piece) {
            foreach ($piece->photographs as $photo) {
                $photo->setRelation('artwork', $piece);
            }
        }
    }

    /**
     * One page of the gallery, in the studio's default order.
     *
     * @return LengthAwarePaginator<int, Artwork>
     */
    public function gallery(?Category $collection, ?Subject $subject, int $page, PurchaseFilter $purchase = PurchaseFilter::All): LengthAwarePaginator
    {
        /** @var LengthAwarePaginator<int, Artwork> $paginator */
        $paginator = $this->withCardData($this->filtered($collection, $subject, $purchase))
            ->inDefaultOrder()
            ->paginate(self::PER_PAGE, ['artworks.*'], 'page', $page);

        self::linkPhotosToPieces($paginator->getCollection());

        return $paginator;
    }

    /**
     * @return Builder<Artwork>
     */
    public function filtered(?Category $collection, ?Subject $subject, PurchaseFilter $purchase = PurchaseFilter::All): Builder
    {
        return $purchase->apply($this->pieces())
            ->when($collection, fn (Builder $query, Category $collection) => $query->where('artworks.category_id', $collection->id))
            ->when($subject, fn (Builder $query, Subject $subject) => $query->whereHas('subjects', fn (Builder $subjects) => $subjects->whereKey($subject->id)));
    }

    /**
     * The collection at this address, if at least one public piece is in
     * it; otherwise null, exactly as for an address that names nothing. A
     * collection with only drafts, hidden or trashed pieces is not shown
     * to exist.
     */
    public function collection(string $slug): ?Category
    {
        $collection = Category::query()->where('slug', $slug)->first();

        return $collection !== null && $this->filtered($collection, null)->exists() ? $collection : null;
    }

    /**
     * The subject at this address, if it is not in the trash and at least
     * one public piece has it; otherwise null, exactly as for an address
     * that names nothing. A subject made for (or used only by) unpublished
     * work is not shown to exist.
     */
    public function subject(string $slug): ?Subject
    {
        $subject = Subject::query()->where('slug', $slug)->first();

        return $subject !== null && $this->filtered(null, $subject)->exists() ? $subject : null;
    }

    /**
     * The collections in order, each with its number of public pieces,
     * within a subject if one is chosen.
     *
     * @return list<array{collection: Category, count: int}>
     */
    public function collectionCounts(?Subject $subject = null, PurchaseFilter $purchase = PurchaseFilter::All): array
    {
        /** @var array<int, int> $counts */
        $counts = $this->filtered(null, $subject, $purchase)
            ->toBase()
            ->reorder()
            ->selectRaw('artworks.category_id as category, count(*) as pieces')
            ->groupBy('artworks.category_id')
            ->pluck('pieces', 'category')
            ->map(intval(...))
            ->all();

        return array_values(Category::query()->inOrder()->get()
            ->map(fn (Category $collection) => ['collection' => $collection, 'count' => $counts[$collection->id] ?? 0])
            ->all());
    }

    /**
     * The subjects in order (not those in the trash), each with its number
     * of public pieces, within a collection if one is chosen.
     *
     * @return list<array{subject: Subject, count: int}>
     */
    public function subjectCounts(?Category $collection = null, PurchaseFilter $purchase = PurchaseFilter::All): array
    {
        /** @var array<int, int> $counts */
        $counts = DB::table('artwork_subject')
            ->whereIn('artwork_id', $this->filtered($collection, null, $purchase)->select('artworks.id'))
            ->selectRaw('subject_id, count(*) as pieces')
            ->groupBy('subject_id')
            ->pluck('pieces', 'subject_id')
            ->map(intval(...))
            ->all();

        return array_values(Subject::query()->inOrder()->get()
            ->map(fn (Subject $subject) => ['subject' => $subject, 'count' => $counts[$subject->id] ?? 0])
            ->all());
    }

    public function count(?Category $collection = null, ?Subject $subject = null, PurchaseFilter $purchase = PurchaseFilter::All): int
    {
        return $this->filtered($collection, $subject, $purchase)->count();
    }

    /**
     * One public piece by its address, with everything its page shows, or
     * null for any address that is not a public piece.
     */
    public function piece(string $slug): ?Artwork
    {
        $piece = $this->withCardData($this->pieces())
            ->with(['subjects'])
            ->where('artworks.slug', $slug)
            ->first();

        if ($piece !== null) {
            self::linkPhotosToPieces(new Collection([$piece]));
        }

        return $piece;
    }

    /**
     * The public pieces that follow this one in its collection, in the
     * gallery's own order, going round to the collection's first piece
     * after its last (the design audit's AU-19). So each piece's page
     * offers its neighbours, not the collection's same first few, and
     * following the strip walks the whole collection. Never the piece
     * itself, and never one piece twice: a small collection shows the
     * others it has.
     *
     * The order has six parts (Artwork::scopeInDefaultOrder), so "after
     * this one" is not written as a comparison: the collection's ids are
     * read in order (numbers only), and the neighbours' cards after them.
     *
     * @return Collection<int, Artwork>
     */
    public function related(Artwork $piece, int $limit = 4): Collection
    {
        if ($piece->category_id === null) {
            return new Collection;
        }

        /** @var list<int> $ids */
        $ids = $this->pieces()
            ->where('artworks.category_id', $piece->category_id)
            ->inDefaultOrder()
            ->pluck('artworks.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $at = array_search($piece->id, $ids, true);

        // From the one after this piece to the end, then from the start up
        // to it. A piece that is not in the list (it should be: its page
        // is only shown while it is public) is followed by the first ones.
        $others = $at === false
            ? $ids
            : [...array_slice($ids, $at + 1), ...array_slice($ids, 0, $at)];

        $next = array_slice($others, 0, $limit);

        if ($next === []) {
            return new Collection;
        }

        $place = array_flip($next);

        return $this->cards($this->pieces()->whereKey($next))
            ->sortBy(fn (Artwork $other): int => $place[$other->id])
            ->values();
    }

    /**
     * The pieces she marked "Featured on homepage" that are public, in the
     * default order (D-083), at most FEATURED_LIMIT of them: the home
     * page shows one at a time and a visitor chooses among them. If she
     * has marked none that is public, the most recently published stand in
     * (Phase 4 plan, question 2), FEATURED_FALLBACK of them.
     *
     * Marking a piece does nothing else: it is read through pieces(), so
     * a draft, a hidden piece, one in the trash or one without a
     * photograph that can be shown is never among them.
     *
     * @return Collection<int, Artwork>
     */
    public function featured(): Collection
    {
        $featured = $this->cards($this->markedFeatured()->inDefaultOrder()->limit(self::FEATURED_LIMIT));

        if ($featured->isNotEmpty()) {
            return $featured;
        }

        return $this->cards($this->pieces()->latest('artworks.published_at')->latest('artworks.id')->limit(self::FEATURED_FALLBACK));
    }

    /**
     * How many public pieces she has marked as featured: more than
     * FEATURED_LIMIT and the home page shows only the first of them, which
     * the studio tells her.
     */
    public function featuredCount(): int
    {
        return $this->markedFeatured()->count();
    }

    /**
     * @return Builder<Artwork>
     */
    private function markedFeatured(): Builder
    {
        return $this->pieces()->where('artworks.is_featured', true);
    }

    /**
     * The pieces the home page's "Turn it over" chooses from (D-297): public
     * pieces whose front and reverse, as she chose them in the studio, are
     * both photographs that can be shown. A side she left out of the piece's
     * photos ("thumbnail only", D-224) cannot be, so its piece is not among
     * them: the same rule as PieceMedia::viewer(), which the page then
     * reads the two photographs through.
     *
     * @return Builder<Artwork>
     */
    public function turnItOverPieces(): Builder
    {
        $side = fn (PhotoFace $face): Closure => fn (Builder $photos) => self::publicPhotos($photos)
            ->where('photographs.face', $face->value)
            ->whereNotExists(fn (QueryBuilder $thumbnails) => $thumbnails->from('artwork_thumbnails')
                ->whereColumn('artwork_thumbnails.photograph_id', 'photographs.id')
                ->where('artwork_thumbnails.hides_source', true));

        return $this->pieces()
            ->whereHas('photographs', $side(PhotoFace::Front))
            ->whereHas('photographs', $side(PhotoFace::Reverse));
    }

    /** How many pieces "Turn it over" chooses from. */
    public function turnItOverCount(): int
    {
        return $this->turnItOverPieces()->count();
    }

    /**
     * The piece for "Turn it over": one of turnItOverPieces(), a different
     * one from one view of the home page to the next (D-297). Null when
     * there is none.
     */
    public function turnItOver(): ?Artwork
    {
        $piece = $this->withCardData($this->turnItOverPieces())->inRandomOrder()->first();

        if ($piece !== null) {
            self::linkPhotosToPieces(new Collection([$piece]));
        }

        return $piece;
    }

    /**
     * The home page's collections, in her order: those she shows there
     * (D-305) that have public pieces, each with how many and its cover.
     *
     * @return list<array{collection: Category, count: int, cover: Artwork|null}>
     */
    public function homeCollections(): array
    {
        $shown = array_values(array_filter(
            $this->collectionCounts(),
            fn (array $entry): bool => $entry['count'] > 0 && $entry['collection']->on_home_page,
        ));
        $covers = $this->covers(array_column($shown, 'collection'));

        return array_map(fn (array $entry): array => [...$entry, 'cover' => $covers[$entry['collection']->id] ?? null], $shown);
    }

    /**
     * The pieces that may be a collection's cover: the public ones in it.
     *
     * @return Builder<Artwork>
     */
    public function coverChoices(Category $collection): Builder
    {
        return $this->pieces()->where('artworks.category_id', $collection->id);
    }

    /**
     * The same, in the gallery's order, with what their small pictures need.
     *
     * @return Collection<int, Artwork>
     */
    public function coverChoicesWithPictures(Category $collection): Collection
    {
        return $this->cards($this->coverChoices($collection)->inDefaultOrder());
    }

    /**
     * The piece that stands for each collection: the one she chose, while
     * it is public and in that collection; otherwise the collection's first
     * public piece, as before there was a choice. A collection with no
     * public piece has none. Her choice is never changed here: a chosen
     * piece that is taken off the site and put back is the cover again.
     *
     * However many collections there are, this is at most two small reads
     * and one read of the pieces found.
     *
     * @param  iterable<Category>  $collections
     * @return array<int, Artwork> Collection id => piece.
     */
    public function covers(iterable $collections): array
    {
        $chosen = [];

        foreach ($collections as $collection) {
            $chosen[$collection->id] = $collection->cover_artwork_id;
        }

        if ($chosen === []) {
            return [];
        }

        /** @var array<int, int> $ids Collection id => piece id. */
        $ids = [];
        $wanted = array_values(array_filter($chosen));

        if ($wanted !== []) {
            foreach ($this->pieces()->whereKey($wanted)->get(['artworks.id', 'artworks.category_id']) as $piece) {
                $in = $piece->category_id;

                if ($in !== null && ($chosen[$in] ?? null) === $piece->id) {
                    $ids[$in] = $piece->id;
                }
            }
        }

        // The first piece of each of the others, all in one read.
        $firsts = null;

        foreach (array_keys(array_diff_key($chosen, $ids)) as $collectionId) {
            $first = $this->pieces()->where('artworks.category_id', $collectionId)->inDefaultOrder()->limit(1)
                ->select(['artworks.id', 'artworks.category_id'])->toBase();
            $firsts = $firsts === null ? $first : $firsts->unionAll($first);
        }

        foreach ($firsts?->get() ?? [] as $row) {
            $ids[(int) $row->category_id] = (int) $row->id;
        }

        $pieces = $ids === [] ? new Collection : $this->cards($this->pieces()->whereKey(array_values($ids)))->keyBy('id');
        $covers = [];

        foreach ($ids as $collectionId => $id) {
            if (($piece = $pieces->get($id)) !== null) {
                $covers[$collectionId] = $piece;
            }
        }

        return $covers;
    }

    /**
     * A published page by its address, or null.
     */
    public function page(string $slug): ?Page
    {
        return Page::query()->published()->where('slug', $slug)->first();
    }

    /**
     * Published pages, the system ones (About, Contact) first.
     *
     * @return Collection<int, Page>
     */
    public function pages(): Collection
    {
        return Page::query()->published()->whereNotNull('slug')->orderByDesc('is_system')->orderBy('id')->get(['id', 'slug', 'title', 'is_system']);
    }

    // Made to order ---------------------------------------------------------

    /**
     * Public made-to-order series: on the site, not in the trash, and with
     * at least one photograph that can be shown, exactly as a piece is
     * public (pieces()). A series on the site without one is treated as
     * not public at all.
     *
     * And none is public while made to order is switched off in Site
     * settings (D-242): this is the one gate, so the list, a series' page,
     * its request form, the menu, the sitemap, "Add to cart", the cart
     * and checkout all follow it, as they follow a series being taken off
     * the site.
     *
     * @return Builder<Series>
     */
    public function seriesQuery(): Builder
    {
        $query = Series::query()
            ->published()
            ->whereHas('photographs', fn (Builder $photos) => self::publicPhotos($photos));

        return app(SiteSettings::class)->madeToOrderEnabled() ? $query : $query->whereRaw('1 = 0');
    }

    /**
     * Whether any series is public (none is while made to order is
     * switched off): the site's navigation offers "Made to order" only
     * then.
     */
    public function hasSeries(): bool
    {
        return $this->seriesQuery()->exists();
    }

    /**
     * Every public series in the studio's order, with what its card needs.
     *
     * @return Collection<int, Series>
     */
    public function seriesList(): Collection
    {
        return self::linkPhotosToSeries($this->withSeriesData($this->seriesQuery())->inListOrder()->get());
    }

    /**
     * One public series by its address, or null for any address that is
     * not a public series.
     */
    public function series(string $slug): ?Series
    {
        return self::linkPhotosToSeries($this->withSeriesData($this->seriesQuery())->where('series.slug', $slug)->get())->first();
    }

    /** One public series by its number: for a cart, which keeps only references. */
    public function seriesById(int $id): ?Series
    {
        return self::linkPhotosToSeries($this->withSeriesData($this->seriesQuery())->whereKey($id)->get())->first();
    }

    /**
     * A series' public photographs in her order, and its styles that are
     * offered, each with the numbers of the photographs that show it, in
     * the style's own order.
     *
     * @param  Builder<Series>  $query
     * @return Builder<Series>
     */
    private function withSeriesData(Builder $query): Builder
    {
        return $query->with([
            'photographs' => function (HasMany $photos): void {
                /** @var HasMany<Photograph, Series> $photos */
                self::publicPhotos($photos->getQuery());
            },
            'styles' => fn (HasMany $styles) => $styles->where('is_active', true),
            'styles.photographs' => fn (BelongsToMany $photos) => $photos->select('photographs.id'),
        ]);
    }

    /**
     * @param  Collection<int, Series>  $series
     * @return Collection<int, Series>
     */
    private static function linkPhotosToSeries(Collection $series): Collection
    {
        foreach ($series as $one) {
            foreach ($one->photographs as $photo) {
                $photo->setRelation('series', $one);
            }
        }

        return $series;
    }

    /**
     * @param  Builder<Artwork>  $query
     * @return Collection<int, Artwork>
     */
    private function cards(Builder $query): Collection
    {
        $pieces = $this->withCardData($query)->get();
        self::linkPhotosToPieces($pieces);

        return $pieces;
    }
}
