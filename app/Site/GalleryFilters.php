<?php

namespace App\Site;

use App\Catalog\PurchaseFilter;
use App\Models\Category;
use App\Models\Subject;
use App\Site\Views\FilterOption;
use App\Support\Themes;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The gallery's filters as real addresses:
 * `/gallery?collection={slug}&subject={slug}&purchase={for-sale|prints}&page={n}`.
 * Each choice is a link, so a filtered gallery can be shared, bookmarked
 * and gone back to, and works as a plain link.
 *
 * The purchasing filter (App\Catalog\PurchaseFilter) is offered only while
 * the shop is on; with the shop off an address that names one is not
 * found, like the cart's.
 *
 * An address naming a collection or subject that no public piece is in
 * (one that does not exist, a subject in the trash, or one used only by
 * drafts, hidden or trashed pieces: PublicCatalog::collection() and
 * subject()), or a page that is not a whole number from 1, is not found,
 * like any other unknown address: what is not on the site cannot be
 * confirmed by guessing its address.
 *
 * Once chosen, a collection or subject stays shown (with 0) when nothing
 * matches the other filter as well: it has public pieces, so that it exists
 * is already public (it is listed under "All").
 *
 * Outside production a `?theme=` preview (Themes::forRequest) is kept in
 * the gallery's own links, so following a filter or loading more pieces
 * stays in the theme being looked at (the asset version names the theme;
 * without it the next request would load the whole page again).
 */
final readonly class GalleryFilters
{
    private function __construct(
        public ?Category $collection,
        public ?Subject $subject,
        public int $page,
        public ?string $preview = null,
        public PurchaseFilter $purchase = PurchaseFilter::All,
    ) {}

    public static function fromRequest(Request $request, PublicCatalog $catalog): self
    {
        $collection = self::slug($request->query('collection'));
        $subject = self::slug($request->query('subject'));
        $page = $request->query('page', '1');
        $purchase = PurchaseFilter::fromQuery($request->query('purchase'));

        if ($purchase === null || ($purchase !== PurchaseFilter::All && ! PublicPresenter::showsPrices())) {
            throw new NotFoundHttpException;
        }

        if (! is_string($page) || preg_match('/^[1-9][0-9]{0,5}$/', $page) !== 1) {
            throw new NotFoundHttpException;
        }

        return new self(
            $collection === null ? null : ($catalog->collection($collection) ?? throw new NotFoundHttpException),
            $subject === null ? null : ($catalog->subject($subject) ?? throw new NotFoundHttpException),
            (int) $page,
            self::preview($request),
            $purchase,
        );
    }

    /**
     * The gallery's address for a choice of filters, filters in a fixed
     * order and none when left out.
     */
    public static function href(?string $collection, ?string $subject, int $page = 1, ?string $preview = null, PurchaseFilter $purchase = PurchaseFilter::All): string
    {
        $query = array_filter([
            'collection' => $collection,
            'subject' => $subject,
            'purchase' => $purchase->query(),
            'page' => $page > 1 ? $page : null,
            'theme' => $preview,
        ], fn ($value) => $value !== null);

        return route('gallery', $query, absolute: false);
    }

    public function hrefForPage(int $page): string
    {
        return self::href($this->collection?->slug, $this->subject?->slug, $page, $this->preview, $this->purchase);
    }

    /** The gallery's address with these filters, one of them changed. */
    private function with(?Category $collection, ?Subject $subject, PurchaseFilter $purchase): string
    {
        return self::href($collection?->slug, $subject?->slug, preview: $this->preview, purchase: $purchase);
    }

    /** Whether any filter is chosen. */
    public function any(): bool
    {
        return $this->collection !== null || $this->subject !== null || $this->purchase !== PurchaseFilter::All;
    }

    /**
     * The words for what is chosen, in the order the filters are offered.
     *
     * @return list<string>
     */
    public function chosen(): array
    {
        return array_values(array_filter([
            $this->collection?->name,
            $this->subject?->name,
            $this->purchase === PurchaseFilter::All ? null : $this->purchase->label(),
        ]));
    }

    /**
     * "All" and each collection, with counts within the other filters. A
     * collection with nothing in it is left out unless it is the one chosen.
     *
     * @return list<FilterOption>
     */
    public function collectionOptions(PublicCatalog $catalog): array
    {
        $counts = $catalog->collectionCounts($this->subject, $this->purchase);
        $options = [new FilterOption('all', 'All', array_sum(array_column($counts, 'count')), $this->with(null, $this->subject, $this->purchase))];

        foreach ($counts as ['collection' => $collection, 'count' => $count]) {
            if ($count > 0 || $collection->is($this->collection)) {
                $options[] = new FilterOption($collection->slug, $collection->name, $count, $this->with($collection, $this->subject, $this->purchase));
            }
        }

        return $options;
    }

    /**
     * "All" and each subject, with counts within the other filters; left
     * out entirely when no public piece has a subject.
     *
     * @return list<FilterOption>
     */
    public function subjectOptions(PublicCatalog $catalog): array
    {
        $options = [];

        foreach ($catalog->subjectCounts($this->collection, $this->purchase) as ['subject' => $subject, 'count' => $count]) {
            if ($count > 0 || $subject->is($this->subject)) {
                $options[] = new FilterOption($subject->slug, $subject->name, $count, $this->with($this->collection, $subject, $this->purchase));
            }
        }

        if ($options === []) {
            return [];
        }

        $total = $catalog->count($this->collection, null, $this->purchase);

        return [new FilterOption('all', 'All', $total, $this->with($this->collection, null, $this->purchase)), ...$options];
    }

    /**
     * "All", "For sale" and "Has prints", with counts within the chosen
     * collection and subject. Offered only while the shop is on, and only
     * when something on the site can be bought (or a choice is made); a
     * choice nothing matches is left out unless it is the one chosen.
     *
     * @return list<FilterOption>
     */
    public function purchaseOptions(PublicCatalog $catalog): array
    {
        if (! PublicPresenter::showsPrices()) {
            return [];
        }

        $options = [];

        foreach (PurchaseFilter::cases() as $purchase) {
            if ($purchase === PurchaseFilter::All) {
                continue;
            }

            $count = $catalog->count($this->collection, $this->subject, $purchase);

            if ($count > 0 || $purchase === $this->purchase) {
                $options[] = new FilterOption($purchase->value, $purchase->label(), $count, $this->with($this->collection, $this->subject, $purchase));
            }
        }

        if ($options === [] && $catalog->count(null, null, PurchaseFilter::ForSale) + $catalog->count(null, null, PurchaseFilter::HasPrints) === 0) {
            return [];
        }

        $total = $catalog->count($this->collection, $this->subject);

        return [new FilterOption(PurchaseFilter::All->value, PurchaseFilter::All->label(), $total, $this->with($this->collection, $this->subject, PurchaseFilter::All)), ...$options];
    }

    /**
     * The theme being previewed by `?theme=`, when Themes honours it here.
     */
    private static function preview(Request $request): ?string
    {
        $preview = $request->query('theme');

        return is_string($preview) && app(Themes::class)->forRequest($request)->slug === $preview ? $preview : null;
    }

    private static function slug(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) !== 1) {
            throw new NotFoundHttpException;
        }

        return $value;
    }
}
