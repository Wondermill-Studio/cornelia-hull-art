<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Http\Requests\Site\SendInquiryRequest;
use App\Inquiries\InquiryStamp;
use App\Inquiries\InquiryText;
use App\Inquiries\ReceiveInquiry;
use App\Models\Page;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use App\Support\Themes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The Contact page: her stored page's words, then a form for a message
 * (D-146). Both exist only while the Contact page is on the site; until
 * she publishes it, /contact is "not found" like any other page that is
 * not there, and nothing can be sent.
 *
 * `?piece={address}` (from "Ask about this piece" on a piece's page) names
 * the piece the message is about. Only a public piece is shown or
 * attached; any other address answers exactly as /contact does without
 * one.
 *
 * `?series={address}` (from a made-to-order series' page) starts the
 * message with a sentence naming that series, which the visitor may
 * change; nothing else is attached. Only a public series is named.
 */
final class ContactController extends Controller
{
    /**
     * The hidden field no person sees or fills in. Not named like anything
     * a browser fills in by itself (an address, a web site, a phone).
     */
    public const TRAP = 'topic';

    /** Flashed for the page after a message was sent. */
    public const SENT = 'inquiry.sent';

    public function show(Request $request, PublicCatalog $catalog, PublicPresenter $presenter, PublicPage $page): Response
    {
        $stored = self::page($catalog);
        $piece = self::pieceAddress($request->query('piece'));
        $asked = $piece !== null ? $catalog->piece($piece) : null;
        $card = $asked !== null ? $presenter->card($asked) : null;
        // From a made-to-order series' page: the series is named in the
        // message she starts with, which she may change. Only a public
        // series is ever named.
        $series = $card === null && ($address = self::pieceAddress($request->query('series'))) !== null ? $catalog->series($address) : null;

        return $page->render('site/contact', $stored->title, $stored->meta_description ?? $stored->intro ?? $stored->body, [
            'page' => $presenter->page($stored)->toArray(),
            'form' => [
                // With the theme being previewed, if any, so the answer
                // comes back to the same page in the same theme.
                'action' => route('contact.send', array_filter(['theme' => self::preview($request)]), absolute: false),
                'started' => InquiryStamp::issue(),
                'sent' => $request->session()->get(self::SENT) === true,
                'limits' => [
                    'name' => InquiryText::NAME_MAX,
                    'email' => InquiryText::EMAIL_MAX,
                    'message' => InquiryText::MESSAGE_MAX,
                ],
            ],
            'asking' => $card !== null ? [
                'slug' => $card->slug,
                'title' => $card->title,
                'href' => $card->href,
                'image' => $card->image->decorative()->toArray(),
            ] : null,
            'about' => $series !== null ? [
                'title' => $series->title,
                'href' => PublicPresenter::seriesHref((string) $series->slug),
                'message' => 'I would like to ask about a made-to-order piece from “'.$series->title.'”.'."\n\n",
            ] : null,
        ], canonical: route('contact', absolute: false));
    }

    public function send(SendInquiryRequest $request, ReceiveInquiry $receive): RedirectResponse
    {
        // That the Contact page is on the site was settled before the form
        // was looked at (SendInquiryRequest::authorize).

        // Only a program fills in the hidden field. It is told what a
        // person is told, and nothing is kept, counted or sent.
        $piece = self::pieceAddress($request->input('piece'));
        $back = self::address($piece, self::preview($request));
        // Made only once the message is taken: with() writes to the session at once.
        $thanks = fn (): RedirectResponse => redirect($back)->with(self::SENT, true);

        if (! in_array($request->input(self::TRAP), [null, ''], true)) {
            return $thanks();
        }

        try {
            $receive($request->fields(), $request->input('started'), $piece, $request->ip());
        } catch (ValidationException $refused) {
            throw $refused->redirectTo($back);
        }

        return $thanks();
    }

    /**
     * Where a form goes back to, sent or refused: the Contact page it was
     * sent from (with the piece's address as it was given, whether or not
     * it names a piece), never "the previous page", which another tab may
     * have changed. It is the same page, so what was typed stays and no
     * page transition plays.
     */
    public static function address(?string $piece, ?string $preview = null): string
    {
        return route('contact', array_filter(['piece' => $piece, 'theme' => $preview]), absolute: false);
    }

    /**
     * The theme being previewed by `?theme=`, when Themes honours it here
     * (never in production), as GalleryFilters keeps it in its links.
     */
    public static function preview(Request $request): ?string
    {
        $preview = $request->query('theme');

        return is_string($preview) && app(Themes::class)->forRequest($request)->slug === $preview ? $preview : null;
    }

    private static function page(PublicCatalog $catalog): Page
    {
        return $catalog->page('contact') ?? throw new NotFoundHttpException;
    }

    /**
     * A piece's address in the form such an address takes, or null.
     */
    public static function pieceAddress(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 255 && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) === 1 ? $value : null;
    }
}
