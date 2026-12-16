<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Shop\CartController;
use App\Site\GalleryFilters;
use App\Site\PhotoLink;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use App\Site\Views\LinkView;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One piece's page, as last published. Any address that is not a public
 * piece (a draft, a hidden piece, one in the trash, one without a
 * photograph that can be shown, an address that never existed) is not
 * found, the same way.
 */
final class ArtworkController extends Controller
{
    public function __invoke(Request $request, string $slug, PublicCatalog $catalog, PublicPresenter $presenter, PublicPage $page): Response
    {
        $piece = $catalog->piece($slug) ?? throw new NotFoundHttpException;
        $detail = $presenter->detail($piece);
        $collection = $piece->category;

        return $page->render('site/artwork', $piece->title, $piece->summaryForItsPage() ?? $piece->description, [
            'piece' => $detail->toArray(),
            // The view a link to one photograph asked for, by its place
            // (PhotoLink); null for the first, as every other link opens it.
            'openAt' => $presenter->viewNamed($piece, $request->query(PhotoLink::PARAMETER)),
            'breadcrumbs' => array_map(fn (LinkView $link) => $link->toArray(), [
                new LinkView('Gallery', GalleryFilters::href(null, null)),
                ...($collection !== null ? [new LinkView($collection->name, GalleryFilters::href($collection->slug, null))] : []),
            ]),
            'related' => fn () => [
                'title' => $collection !== null ? 'More from '.$collection->name : 'More pieces',
                'href' => $collection !== null ? GalleryFilters::href($collection->slug, null) : GalleryFilters::href(null, null),
                'pieces' => array_map(fn ($card) => $card->toArray(), $presenter->cards($catalog->related($piece))),
            ],
            // Only while the shop is on (with it off this page is given
            // exactly what it was before there was a shop). Said once,
            // after "Add to cart": what is now in the cart, and the way to it.
            ...(PublicPresenter::showsPrices() ? [
                'added' => is_string($added = $request->session()->get(CartController::ADDED))
                    ? ['message' => $added, 'href' => route('cart', absolute: false)]
                    : null,
            ] : []),
            // "Ask about this piece" leads to the Contact form, when there is one.
            'askHref' => $catalog->page('contact') !== null ? route('contact', ['piece' => $detail->slug], absolute: false) : null,
        ], canonical: PublicPresenter::pieceHref($detail->slug), piece: $piece);
    }
}
