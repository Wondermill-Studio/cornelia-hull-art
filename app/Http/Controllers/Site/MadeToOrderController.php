<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Shop\CartController;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use App\Site\Views\LinkView;
use App\Support\SiteSettings;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Made to order (plan sections 9 and 10; docs/adding-pages.md): the list
 * of the series on the site, and one series' page with its photographs,
 * its styles and, when a piece can be bought directly, its price, the
 * buyer's note and "Add to cart"; when Cornelia agrees each piece first,
 * the way to its request form ("Ask for one").
 *
 * Whether made to order is offered at all is hers to say, in Site settings
 * (D-242). While it is off, both pages are "not found", like Commissions
 * while requests are not taken: no series is public then (PublicCatalog),
 * so the menu, the sitemap and the cart follow without being told.
 *
 * While it is on, the list is always there. With no series on the site it
 * says so, quietly, to someone who arrives by its address (D-234): the
 * menu does not lead there, the sitemap does not list it and the page asks
 * not to be listed. An address that is not a public series (a draft, a
 * hidden one, one in the trash, one without a photograph that can be
 * shown, one that never existed) is not found.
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
    public function index(PublicCatalog $catalog, PublicPresenter $presenter, PublicPage $page, SiteSettings $settings): Response
    {
        if (! $settings->madeToOrderEnabled()) {
            throw new NotFoundHttpException;
        }

        $cards = [];

        foreach ($all = $catalog->seriesList() as $series) {
            if (($card = $presenter->seriesCard($series, photos: true)) !== null) {
                $cards[] = $card->toArray();
            }
        }

        $empty = $cards === [];

        return $page->render(
            'site/made-to-order',
            PublicPage::MADE_TO_ORDER,
            'Pieces Cornelia makes by hand to order, from her own series.',
            [
                'series' => $cards,
                // Where else to go, only while there is nothing to show.
                ...($empty ? ['elsewhere' => array_map(fn (LinkView $link): array => $link->toArray(), $this->elsewhere($catalog, $settings))] : []),
            ],
            // A list with nothing in it is no page to list: without an
            // address of its own it is answered with "noindex" (PublicPage).
            canonical: $empty ? null : route('made-to-order', absolute: false),
            piece: $all->first(),
        );
    }

    /**
     * Where the empty list sends a visitor: the gallery, and the way to
     * ask Cornelia for a piece: Commissions while requests are taken,
     * otherwise the Contact page if it is on the site.
     *
     * @return list<LinkView>
     */
    private function elsewhere(PublicCatalog $catalog, SiteSettings $settings): array
    {
        $ask = match (true) {
            $settings->commissionsEnabled() => new LinkView('Ask for a commission', route('commissions', absolute: false)),
            $catalog->page('contact') !== null => new LinkView('Write to Cornelia', route('contact', absolute: false)),
            default => null,
        };

        return [
            new LinkView('Go to the gallery', route('gallery', absolute: false)),
            ...($ask !== null ? [$ask] : []),
        ];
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
            // For a series Cornelia agrees first: the way to its request
            // form, which exists while the shop is on
            // (SeriesRequestController).
            'requestHref' => PublicPresenter::showsPrices() && ! $series->isOrderedDirectly()
                ? SeriesRequestController::address($slug, $detail->style)
                : null,
            // With the shop off there is nothing to buy or ask for here:
            // the page offers the Contact page instead, as a piece's does.
            'askHref' => ! PublicPresenter::showsPrices() && $catalog->page('contact') !== null ? route('contact', absolute: false) : null,
        ], canonical: PublicPresenter::seriesHref($detail->slug), piece: $series);
    }
}
