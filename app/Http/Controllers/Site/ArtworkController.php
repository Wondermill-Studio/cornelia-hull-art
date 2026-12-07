<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Site\GalleryFilters;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use App\Site\Views\LinkView;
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
    public function __invoke(string $slug, PublicCatalog $catalog, PublicPresenter $presenter, PublicPage $page): Response
    {
        $piece = $catalog->piece($slug) ?? throw new NotFoundHttpException;
        $detail = $presenter->detail($piece);
        $collection = $piece->category;

        return $page->render('site/artwork', $piece->title, $piece->summary ?? $piece->description, [
            'piece' => $detail->toArray(),
            'breadcrumbs' => array_map(fn (LinkView $link) => $link->toArray(), [
                new LinkView('Gallery', GalleryFilters::href(null, null)),
                ...($collection !== null ? [new LinkView($collection->name, GalleryFilters::href($collection->slug, null))] : []),
            ]),
            'related' => fn () => [
                'title' => $collection !== null ? 'More from '.$collection->name : 'More pieces',
                'href' => $collection !== null ? GalleryFilters::href($collection->slug, null) : GalleryFilters::href(null, null),
                'pieces' => array_map(fn ($card) => $card->toArray(), $presenter->cards($catalog->related($piece))),
            ],
            // "Ask about this piece" leads to the Contact form, when there is one.
            'askHref' => $catalog->page('contact') !== null ? route('contact', ['piece' => $detail->slug], absolute: false) : null,
        ], canonical: PublicPresenter::pieceHref($detail->slug), piece: $piece);
    }
}
