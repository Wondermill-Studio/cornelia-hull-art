<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use App\Support\ReservedPaths;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Her published pages at their own addresses (/about, /{slug}). Contact has
 * a route and a controller of its own, for its form (ContactController).
 *
 * This is the application's fallback route: it is reached only by a GET
 * that no other route answers, so it can never stand in front of the
 * studio, signing in, the styleguide, uploads or stored files. A page is
 * found only by a one-part address that is not reserved
 * (App\Support\ReservedPaths); everything else that reaches it is not found,
 * on the themed not-found page.
 */
final class PageController extends Controller
{
    public function __invoke(Request $request, PublicCatalog $catalog, PublicPresenter $presenter, PublicPage $page): Response
    {
        $slug = trim($request->path(), '/');

        if (! ReservedPaths::couldBePage($slug)) {
            throw new NotFoundHttpException;
        }

        $stored = $catalog->page($slug) ?? throw new NotFoundHttpException;
        $view = $presenter->page($stored);

        return $page->render('site/page', $stored->title, $stored->meta_description ?? $stored->intro ?? $stored->body, [
            'page' => $view->toArray(),
        ], canonical: PublicPresenter::pageHref($slug));
    }
}
