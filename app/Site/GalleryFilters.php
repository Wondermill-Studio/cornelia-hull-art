<?php

namespace App\Site;

use App\Models\Category;
use App\Models\Subject;
use App\Site\Views\FilterOption;
use App\Support\Themes;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The gallery's filters as real addresses: `/gallery?collection={slug}&subject={slug}&page={n}`.
 * Each pill is a link, so a filtered gallery can be shared, bookmarked and
 * gone back to, and works as a plain link.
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
    ) {}

    public static function fromRequest(Request $request, PublicCatalog $catalog): self
    {
        $collection = self::slug($request->query('collection'));
        $subject = self::slug($request->query('subject'));
        $page = $request->query('page', '1');

        if (! is_string($page) || preg_match('/^[1-9][0-9]{0,5}$/', $page) !== 1) {
            throw new NotFoundHttpException;
        }

        return new self(
            $collection === null ? null : ($catalog->collection($collection) ?? throw new NotFoundHttpException),
            $subject === null ? null : ($catalog->subject($subject) ?? throw new NotFoundHttpException),
            (int) $page,
            self::preview($request),
        );
    }

    /**
     * The gallery's address for a choice of filters, filters in a fixed
     * order and none when left out.
     */
    public static function href(?string $collection, ?string $subject, int $page = 1, ?string $preview = null): string
    {
        $query = array_filter([
            'collection' => $collection,
            'subject' => $subject,
            'page' => $page > 1 ? $page : null,
            'theme' => $preview,
        ], fn ($value) => $value !== null);

        return route('gallery', $query, absolute: false);
    }

    public function hrefForPage(int $page): string
    {
        return self::href($this->collection?->slug, $this->subject?->slug, $page, $this->preview);
    }

    /**
     * "All" and each collection, with counts within the chosen subject. A
     * collection with nothing in it is left out unless it is the one chosen.
     *
     * @return list<FilterOption>
     */
    public function collectionOptions(PublicCatalog $catalog): array
    {
        $counts = $catalog->collectionCounts($this->subject);
        $options = [new FilterOption('all', 'All', array_sum(array_column($counts, 'count')), self::href(null, $this->subject?->slug, preview: $this->preview))];

        foreach ($counts as ['collection' => $collection, 'count' => $count]) {
            if ($count > 0 || $collection->is($this->collection)) {
                $options[] = new FilterOption($collection->slug, $collection->name, $count, self::href($collection->slug, $this->subject?->slug, preview: $this->preview));
            }
        }

        return $options;
    }

    /**
     * "All subjects" and each subject, with counts within the chosen
     * collection; left out entirely when no public piece has a subject.
     *
     * @return list<FilterOption>
     */
    public function subjectOptions(PublicCatalog $catalog, int $total): array
    {
        $options = [];

        foreach ($catalog->subjectCounts($this->collection) as ['subject' => $subject, 'count' => $count]) {
            if ($count > 0 || $subject->is($this->subject)) {
                $options[] = new FilterOption($subject->slug, $subject->name, $count, self::href($this->collection?->slug, $subject->slug, preview: $this->preview));
            }
        }

        if ($options === []) {
            return [];
        }

        return [new FilterOption('all', 'All subjects', $total, self::href($this->collection?->slug, null, preview: $this->preview)), ...$options];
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
