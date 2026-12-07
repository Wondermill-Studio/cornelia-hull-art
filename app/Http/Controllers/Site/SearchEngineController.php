<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Site\SearchEngines;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * /robots.txt and /sitemap.xml (App\Site\SearchEngines). Served outside
 * the `web` group (routes/crawlers.php): no session, no cookie, nothing
 * about who is asking. Each is made afresh from the catalog, so a piece
 * taken off the site is gone from the sitemap at once.
 */
final class SearchEngineController extends Controller
{
    public function robots(SearchEngines $searchEngines): Response
    {
        return response($searchEngines->robots(), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function sitemap(SearchEngines $searchEngines): StreamedResponse
    {
        return response()->stream(function () use ($searchEngines): void {
            foreach ($searchEngines->sitemap() as $part) {
                echo $part;
            }
        }, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
