<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Site\GalleryFilters;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The gallery: every public piece in the studio's default order, filtered
 * by collection, subject and what can be bought, a page of PublicCatalog::PER_PAGE at a time.
 *
 * `pieces` is a merge prop: the page asks for the next page with a partial
 * reload, and the new pieces are added after those already shown, so going
 * back to the gallery finds everything that was loaded. Without scripts,
 * "More" is an ordinary link to the next page's address.
 */
final class GalleryController extends Controller
{
    public function __invoke(Request $request, PublicCatalog $catalog, PublicPresenter $presenter, PublicPage $page): Response
    {
        $filters = GalleryFilters::fromRequest($request, $catalog);
        $pieces = $catalog->gallery($filters->collection, $filters->subject, $filters->page, $filters->purchase);

        if ($filters->page > 1 && $filters->page > $pieces->lastPage()) {
            throw new NotFoundHttpException;
        }

        $chosen = $filters->chosen();
        $title = $chosen === [] ? 'Gallery' : implode(' · ', $chosen).' · Gallery';
        $total = $pieces->total();

        return $page->render('site/gallery', $title, 'Paintings on stone, painted objects, paintings and drawings by '.PublicPage::siteName().'.', [
            'filters' => fn () => [
                'collection' => $filters->collection?->slug,
                'subject' => $filters->subject?->slug,
                'purchase' => $filters->purchase->query(),
                'collections' => $total === 0 && $chosen === [] ? [] : $filters->collectionOptions($catalog),
                'subjects' => $total === 0 && $chosen === [] ? [] : $filters->subjectOptions($catalog),
                'purchases' => $total === 0 && $chosen === [] ? [] : $filters->purchaseOptions($catalog),
                'chosen' => $chosen,
                // Every filter cleared, when any is chosen.
                'clearHref' => $filters->any() ? GalleryFilters::href(null, null, preview: $filters->preview) : null,
            ],
            'pieces' => Inertia::merge(fn () => array_map(fn ($card) => $card->toArray(), $presenter->cards($pieces->getCollection(), photos: true)))->matchOn('slug'),
            'pagination' => [
                'page' => $pieces->currentPage(),
                'perPage' => $pieces->perPage(),
                'total' => $total,
                'nextHref' => $pieces->hasMorePages() ? $filters->hrefForPage($pieces->currentPage() + 1) : null,
                'previousHref' => $pieces->currentPage() > 1 ? $filters->hrefForPage($pieces->currentPage() - 1) : null,
            ],
        ], canonical: GalleryFilters::href($filters->collection?->slug, $filters->subject?->slug, $filters->page, purchase: $filters->purchase));
    }
}
