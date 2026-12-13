<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Http\Requests\Site\SendCommissionRequest;
use App\Inquiries\InquiryStamp;
use App\Inquiries\InquiryText;
use App\Shop\Requests\CommissionForm;
use App\Shop\Requests\ReceiveRequest;
use App\Shop\Requests\RequestText;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use App\Support\SiteSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Commissions (plan sections 9 and 10; D-172; docs/adding-pages.md): her
 * words about commissions, then a guided form for asking for an
 * individual piece.
 *
 * The page and its form exist only while "Take commission requests" is on
 * in Site settings; otherwise `/commissions` is "not found" and nothing
 * can be sent, whatever is posted. It does not depend on the shop being
 * on: a request takes no payment, and Cornelia may want to hear about
 * commissions before she sells anything on the site. A quote can be sent
 * and paid only while the shop is on, which the studio tells her.
 *
 * **Her words** are an ordinary studio page found by the fixed key
 * `commissions` (App\Pages\SystemPages): made empty if it never existed,
 * never overwritten. While she has not put it on the site, the page shows
 * the form under the site's own heading and nothing of a draft.
 *
 * The questions are code (App\Shop\Requests\CommissionForm). Reference
 * photographs are not taken here: the form says they go by email once
 * Cornelia has written back (D-164).
 */
final class CommissionController extends Controller
{
    public function show(Request $request, PublicCatalog $catalog, PublicPresenter $presenter, PublicPage $page, SiteSettings $settings): Response|HttpResponse
    {
        if (! $settings->commissionsEnabled()) {
            throw new NotFoundHttpException;
        }

        $sent = SeriesRequestController::sent($request);
        $stored = $catalog->page('commissions');
        $title = $stored !== null && trim($stored->title) !== '' ? $stored->title : PublicPage::COMMISSIONS;

        return SeriesRequestController::notStoredOnceSent($request, $sent, $page->render(
            'site/commissions',
            $title,
            $stored !== null ? ($stored->meta_description ?? $stored->intro ?? $stored->body) : 'Ask Cornelia to make a piece for you: a painted stone, a painted object, a painting or a drawing.',
            [
                'page' => $stored !== null ? $presenter->page($stored)->toArray() : null,
                'title' => $title,
                'form' => [
                    'action' => route('commissions.send', array_filter(['theme' => ContactController::preview($request)]), absolute: false),
                    'started' => InquiryStamp::issue(),
                    'pieces' => CommissionForm::options(CommissionForm::PIECES),
                    'sizes' => CommissionForm::options(CommissionForm::SIZES),
                    'budgets' => CommissionForm::options(CommissionForm::BUDGETS),
                    'today' => now()->toDateString(),
                    'limits' => [
                        'name' => InquiryText::NAME_MAX,
                        'email' => InquiryText::EMAIL_MAX,
                        'message' => RequestText::COMMISSION_MESSAGE_MAX,
                        'short' => RequestText::SHORT_MAX,
                    ],
                    ...$sent,
                ],
            ],
            canonical: route('commissions', absolute: false),
        ));
    }

    public function send(SendCommissionRequest $request, ReceiveRequest $receive): RedirectResponse
    {
        $back = self::address(ContactController::preview($request));

        // Only a program fills in the hidden field. It is told what a
        // person is told, and nothing is kept, counted or sent.
        if (! in_array($request->input(ContactController::TRAP), [null, ''], true)) {
            return redirect($back)->with(SeriesRequestController::SENT, true);
        }

        $who = $request->who();

        try {
            $made = $receive->forCommission($request->answers(), ['name' => $who['name'], 'email' => $who['email'], 'message' => (string) $who['message']], $request->input('started'), $request->ip());
        } catch (ValidationException $refused) {
            throw $refused->redirectTo($back);
        }

        return redirect($back)->with(SeriesRequestController::SENT, SeriesRequestController::pageOf($made));
    }

    public static function address(?string $preview = null): string
    {
        return route('commissions', array_filter(['theme' => $preview]), absolute: false);
    }
}
