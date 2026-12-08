<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Shop\CartController;
use App\Models\Series;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use App\Site\Views\LinkView;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Made to order (plan sections 9 and 10; docs/adding-pages.md): the list
 * of the series on the site, and one series' page with its photographs,
 * its styles and, when a piece can be bought directly, its price, the
 * buyer's note and "Add to cart".
 *
 * Both exist only while there is something to show. With no series on the
 * site the list is "not found", like Contact before she publishes it; an
 * address that is not a public series (a draft, a hidden one, one in the
 * trash, one without a photograph that can be shown, one that never
 * existed) is not found, the same way.
 *
 * With the shop off the pages are still there, as a "shown only" piece
 * is: photographs, styles and words, and neither price nor button
 * (PublicPresenter decides; D-184).
 *
 * `?style=` names a style of the series as its page wrote it. The server
 * puts that style's photographs first and its first as the main one, so
 * a chosen style can be linked to and is the same with or without
 * scripts. An unknown name is the page with no style chosen. The page's
 * one true address has no style.
 */
final class MadeToOrderController extends Controller
{
    public function index(PublicCatalog $catalog, PublicPresenter $presenter, PublicPage $page): Response
    {
        $all = $catalog->seriesList();

        if ($all->isEmpty()) {
            throw new NotFoundHttpException;
        }

        $cards = [];

        foreach ($all as $series) {
            if (($card = $presenter->seriesCard($series)) !== null) {
                $cards[] = $card->toArray();
            }
        }

        return $page->render(
            'site/made-to-order',
            PublicPage::MADE_TO_ORDER,
            'Pieces Cornelia makes by hand to order, from her own series.',
            ['series' => $cards],
            canonical: route('made-to-order', absolute: false),
            piece: $all->first(),
        );
    }

    public function show(Request $request, string $slug, PublicCatalog $catalog, PublicPresenter $presenter, PublicPage $page): Response
    {
        $series = $catalog->series($slug) ?? throw new NotFoundHttpException;
        $detail = $presenter->seriesDetail($series, $presenter->styleByKey($series, $request->query('style')));

        return $page->render('site/series', $series->title, $series->summary ?? $series->description, [
            'series' => $detail->toArray(),
            'breadcrumbs' => [(new LinkView(PublicPage::MADE_TO_ORDER, route('made-to-order', absolute: false)))->toArray()],
            // Said once, after "Add to cart"; only while the shop is on.
            ...(PublicPresenter::showsPrices() ? [
                'added' => is_string($added = $request->session()->get(CartController::ADDED))
                    ? ['message' => $added, 'href' => route('cart', absolute: false)]
                    : null,
            ] : []),
            // For a series made by request, and for questions: the
            // Contact form with the series named, when Contact is on
            // the site. (Work package 7 puts the request form here.)
            'askHref' => self::askHref($catalog, $series),
        ], canonical: PublicPresenter::seriesHref($detail->slug), piece: $series);
    }

    private static function askHref(PublicCatalog $catalog, Series $series): ?string
    {
        return $catalog->page('contact') !== null ? route('contact', ['series' => $series->slug], absolute: false) : null;
    }
}
