<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Shop\OrderController;
use App\Http\Requests\Site\SendSeriesRequest;
use App\Inquiries\InquiryStamp;
use App\Inquiries\InquiryText;
use App\Models\PieceRequest;
use App\Models\Series;
use App\Shop\Requests\ReceiveRequest;
use App\Shop\Requests\RequestText;
use App\Shop\ShopAddresses;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use App\Site\Views\LinkView;
use App\Support\SiteSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Ask for one": the request form of a made-to-order series that
 * Cornelia agrees before anything is paid (plan section 9, step 1), at
 * `/made-to-order/{address}/request`.
 *
 * It exists only for a public series that is made by request, and only
 * while the shop is on: such a request is the first step of buying, and
 * with the shop off a series is shown without price or button, like
 * everything else (D-189). Anything else is "not found", in the site's
 * own look, the same for a draft, a series bought directly or one that
 * never existed.
 *
 * Nothing is paid, held or priced here. The visitor says which style and
 * how many, adds what Cornelia should know, and gives a name and an email
 * address. The protections are the Contact form's (ContactController,
 * App\Shop\Requests\ReceiveRequest).
 *
 * After sending, the same page says thank you and gives the way to the
 * request's own page. A program that fills in the hidden field is shown
 * the same thanks, without that link: nothing was stored.
 */
final class SeriesRequestController extends Controller
{
    /** Flashed for the page after a request was sent: the way to its own page, or true for none. */
    public const SENT = 'request.sent';

    public function show(Request $request, string $slug, PublicCatalog $catalog, PublicPresenter $presenter, PublicPage $page): Response|HttpResponse
    {
        $series = self::seriesFor($slug, $catalog) ?? throw new NotFoundHttpException;
        $sent = self::sent($request);
        $chosen = $presenter->styleByKey($series, $request->query('style'));
        $detail = $presenter->seriesDetail($series, $chosen);
        $keys = $presenter->styleKeys($series);
        $styles = [];

        foreach ($series->styles as $style) {
            $styles[] = ['value' => $keys[$style->id], 'label' => $style->label];
        }

        return self::notStoredOnceSent($request, $sent, $page->render('site/series-request', 'Ask for a piece from '.$series->title, null, [
            'series' => array_filter([
                'title' => $series->title,
                'href' => PublicPresenter::seriesHref($detail->slug, $detail->style),
                'image' => ($detail->views[0] ?? null)?->decorative()->toArray(),
                'leadTime' => $detail->leadTime,
                'price' => $detail->price,
            ], fn (mixed $value): bool => $value !== null),
            'styles' => $styles,
            'breadcrumbs' => [
                (new LinkView(PublicPage::MADE_TO_ORDER, route('made-to-order', absolute: false)))->toArray(),
                (new LinkView($series->title, PublicPresenter::seriesHref($detail->slug)))->toArray(),
            ],
            'form' => [
                'action' => route('made-to-order.request.send', array_filter(['slug' => $slug, 'theme' => ContactController::preview($request)]), absolute: false),
                'started' => InquiryStamp::issue(),
                'style' => $detail->style,
                'quantityMax' => PieceRequest::MAX_QUANTITY,
                'notePrompt' => PublicPresenter::notePrompt($series),
                'limits' => [
                    'name' => InquiryText::NAME_MAX,
                    'email' => InquiryText::EMAIL_MAX,
                    'message' => RequestText::SERIES_MESSAGE_MAX,
                ],
                ...$sent,
            ],
        ]));
    }

    public function send(SendSeriesRequest $request, ReceiveRequest $receive): RedirectResponse
    {
        $slug = (string) $request->route('slug');
        $back = self::address($slug, is_string($request->input('style')) ? $request->input('style') : null, ContactController::preview($request));

        // Only a program fills in the hidden field. It is told what a
        // person is told, and nothing is kept, counted or sent.
        if (! in_array($request->input(ContactController::TRAP), [null, ''], true)) {
            return redirect($back)->with(self::SENT, true);
        }

        try {
            $made = $receive->forSeries($request->series(), $request->style(), (int) $request->validated('quantity'), $request->who(), $request->input('started'), $request->ip());
        } catch (ValidationException $refused) {
            throw $refused->redirectTo($back);
        }

        return redirect($back)->with(self::SENT, self::pageOf($made));
    }

    /**
     * The series a request can be sent for, by its address: public, made
     * by request, and the shop on. Null for anything else.
     */
    public static function seriesFor(string $slug, PublicCatalog $catalog): ?Series
    {
        if (! app(SiteSettings::class)->shopEnabled() || ContactController::pieceAddress($slug) === null) {
            return null;
        }

        $series = $catalog->series($slug);

        return $series !== null && ! $series->isOrderedDirectly() ? $series : null;
    }

    /** Where the form goes back to, sent or refused: the page it was sent from. */
    public static function address(string $slug, ?string $style = null, ?string $preview = null): string
    {
        $style = ContactController::pieceAddress($style);

        return route('made-to-order.request', array_filter(['slug' => $slug, 'style' => $style, 'theme' => $preview]), absolute: false);
    }

    /** The way to a request's own page, on this site. */
    public static function pageOf(PieceRequest $request): string
    {
        return '/'.ShopAddresses::REQUEST_PATH.'/'.$request->public_token;
    }

    /**
     * The page that says "sent" carries the way to her request's own
     * page: like that page, it is not to be stored by the browser or
     * anything between, and its address is not passed on. Any other view
     * of the form is an ordinary public page.
     *
     * @param  array{sent: bool, requestHref: string|null}  $sent
     */
    public static function notStoredOnceSent(Request $request, array $sent, Response $page): Response|HttpResponse
    {
        if ($sent['requestHref'] === null) {
            return $page;
        }

        $response = $page->toResponse($request);

        foreach (OrderController::HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    /**
     * What the page is told after a request was sent from it.
     *
     * @return array{sent: bool, requestHref: string|null}
     */
    public static function sent(Request $request): array
    {
        // Taken out as it is read: it holds the way to her request's own
        // page, and is said once, whatever kept it in the session.
        $sent = $request->session()->pull(self::SENT);

        return [
            'sent' => $sent === true || is_string($sent),
            'requestHref' => is_string($sent) ? $sent : null,
        ];
    }
}
