<?php

namespace App\Http\Controllers\Studio;

use App\Enums\ActivityAction;
use App\Enums\QuoteState;
use App\Enums\RequestState;
use App\Http\Controllers\Controller;
use App\Models\PieceRequest;
use App\Models\User;
use App\Notifications\Shop\Requests\RequestDeclined;
use App\Shop\Orders\OrderEmails;
use App\Shop\Requests\QuoteDraft;
use App\Shop\Requests\Quotes;
use App\Shop\Requests\RequestEmails;
use App\Shop\Requests\RequestScreen;
use App\Shop\Requests\RequestStatus;
use App\Shop\Requests\RequestText;
use App\Shop\Requests\Sending;
use App\Shop\Requests\Withdrawal;
use App\Shop\ShopAddresses;
use App\Support\ActivityRecorder;
use App\Support\MailNotSent;
use App\Support\ReadCommittedTransaction;
use App\Support\SiteSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Requests in the studio (plan section 11), for owners and
 * administrators only, since a request holds a person's name and email
 * address (D-164): one list for both kinds (a piece from a series, an
 * individual commission) with what waits for her first, and one request
 * with everything that can be done to it.
 *
 * She talks to the requester from her own email ("Reply by email"); the
 * site keeps no conversation, only her private note. What she does here:
 *
 * - **Write a quote** and save it. It stays hers to change until she
 *   presses "Send to the buyer", which writes it once and emails the
 *   invitation to pay (App\Shop\Requests\Quotes::send()). A quote that
 *   was sent is never changed: a different offer is a new quote that
 *   replaces it, after the earlier one is safely over.
 * - **Withdraw** a sent quote (Quotes::withdraw()): closed at the payment
 *   provider first if the buyer has a payment page open.
 * - **Decline**, with an optional short message that is emailed to the
 *   requester; or **close** without a word to them, which can be undone.
 *
 * Nothing here decides anything about money. Every action that changes
 * something is written to the activity log with what kind of request it
 * was and never who asked.
 */
class RequestController extends Controller
{
    public const PER_PAGE = 25;

    public const NOTE_MAX = 5000;

    public const DECLINE_MAX = 1000;

    /** The flash key the request's page shows as the answer to an action. */
    public const ANSWER = 'requestAnswer';

    private const SHOP_OFF = 'The quote is saved but was not sent: the shop is off, so it could not be paid. Turn the shop on in Site settings, then send it.';

    public function index(Request $http): Response
    {
        $show = in_array($http->query('show'), RequestStatus::FILTERS, true) ? (string) $http->query('show') : 'open';
        $query = PieceRequest::query()->with('quotes');
        RequestStatus::only($query, $show);

        if ($show === 'open') {
            // What waits for her first, then the longest-waiting first.
            // Those still going are few: sorted here, by the status only
            // the quotes can tell.
            $all = $query->orderBy('id')->limit(1000)->get()
                ->sortBy(fn (PieceRequest $request): array => [RequestStatus::of($request)->rankInList(), $request->id])->values();
            $page = max(1, (int) $http->query('page', '1'));
            $requests = new LengthAwarePaginator($all->forPage($page, self::PER_PAGE)->values(), $all->count(), self::PER_PAGE, $page, ['path' => $http->url()]);
        } else {
            $requests = $query->orderByDesc('id')->paginate(self::PER_PAGE);
        }

        $requests->withQueryString();

        $open = PieceRequest::query()->with('quotes');
        RequestStatus::only($open, 'open');

        return Inertia::render('studio/requests/index', [
            'requests' => $requests->getCollection()->map(fn (PieceRequest $request): array => RequestScreen::row($request))->values()->all(),
            'paging' => [
                'from' => $requests->firstItem(),
                'to' => $requests->lastItem(),
                'total' => $requests->total(),
                'page' => $requests->currentPage(),
                'lastPage' => $requests->lastPage(),
                'previousUrl' => $requests->previousPageUrl(),
                'nextUrl' => $requests->nextPageUrl(),
            ],
            'show' => $show,
            'toDo' => $open->limit(1000)->get()->filter(fn (PieceRequest $request): bool => RequestStatus::of($request)->needsDoing())->count(),
            // To tell "none yet" from "none like that".
            'hasAny' => PieceRequest::query()->exists(),
        ]);
    }

    public function show(Request $http, PieceRequest $request, Quotes $quotes, SiteSettings $settings): Response
    {
        self::letRunOut($request, $quotes);

        return Inertia::render('studio/requests/show', [
            'request' => RequestScreen::detail($request, self::person($http), $quotes, $settings),
            'limits' => [
                'note' => self::NOTE_MAX,
                'decline' => self::DECLINE_MAX,
                'title' => QuoteDraft::TITLE_MAX,
                'description' => QuoteDraft::DESCRIPTION_MAX,
                'conditions' => QuoteDraft::CONDITIONS_MAX,
                'leadTime' => QuoteDraft::LEAD_TIME_MAX,
            ],
        ]);
    }

    /** "Save the quote": the draft, hers to change. Nothing is sent. */
    public function saveDraft(Request $http, PieceRequest $request): RedirectResponse
    {
        if (! $this->storeDraft($http, $request)) {
            return self::answer($request, 'A quote cannot be written for this request as it stands. Look below to see where it is.', 'warning');
        }

        return self::answer($request, 'The quote is saved. Nothing has been sent to the person who asked yet.');
    }

    /** "Discard this draft". A quote that was sent is not touched. */
    public function discardDraft(Request $http, PieceRequest $request): RedirectResponse
    {
        $discarded = PieceRequest::query()->whereKey($request->id)->whereNotNull('draft')
            ->toBase()->update(['draft' => null, 'updated_at' => now()]) === 1;

        if ($discarded) {
            ActivityRecorder::record(ActivityAction::QuoteDraftSaved, $request, $request->inWords().': the unsent quote was discarded', self::person($http));
        }

        return self::answer($request, $discarded ? 'The unsent quote is discarded. Nothing was sent to the person who asked.' : 'There was no unsent quote to discard.');
    }

    /**
     * "Send to the buyer": saves what the form holds, then writes the
     * quote from it, once, and emails the invitation to pay.
     */
    public function send(Request $http, PieceRequest $request, Quotes $quotes): RedirectResponse
    {
        $by = self::person($http);

        // The form's fields come with the press, so what she sees is
        // what is sent. Without them, the saved draft is sent as it is.
        if ($http->has('title') && ! $this->storeDraft($http, $request)) {
            return self::answer($request, 'A quote cannot be sent for this request as it stands. Look below to see where it is.', 'warning');
        }

        $request = PieceRequest::query()->whereKey($request->id)->firstOrFail();
        $draft = QuoteDraft::of($request);

        if ($draft !== null && ($missing = $draft->missing()) !== []) {
            throw ValidationException::withMessages($missing);
        }

        $sending = $quotes->send($request, $by);
        $email = (string) $request->email;

        return match ($sending->status) {
            Sending::SENT => match ($sending->email) {
                OrderEmails::SENT => self::answer($request, 'The quote has been sent to '.$email.', with its link to pay.'
                    .($sending->replaced ? ' The email says that it replaces the earlier quote, which can no longer be paid.' : '')),
                OrderEmails::WITHHELD => self::answer(
                    $request,
                    'The quote is written and can be paid, but its email was not sent. '.MailNotSent::words($email).' Copy the link below and send it to the person who asked yourself. It is shown only this once.',
                    'warning',
                    ShopAddresses::quote((string) $sending->token),
                ),
                default => self::answer(
                    $request,
                    'The quote is written and can be paid, but nobody was emailed: this request has no email address any more. Copy the link below and send it to the person who asked yourself. It is shown only this once.',
                    'warning',
                    ShopAddresses::quote((string) $sending->token),
                ),
            },
            Sending::ALREADY_SENT => self::answer($request, 'This quote was already sent a moment ago. Nothing was sent a second time.', 'warning'),
            Sending::SHOP_OFF => self::answer($request, self::SHOP_OFF, 'warning'),
            Sending::REQUEST_OVER => self::answer($request, 'The quote was not sent: this request is declined or closed.', 'warning'),
            Sending::EARLIER_IN_THE_WAY => self::answer($request, 'Your new quote is saved but was not sent. '.match ($sending->earlier) {
                Withdrawal::Paid => 'The buyer has paid the earlier quote, so it stands. The order is in Orders.',
                Withdrawal::NeedsAttention => 'The earlier quote’s payment needs your attention first: see its order in Orders.',
                Withdrawal::Busy => 'The shop was busy with the earlier quote at that moment. Please try again.',
                default => 'The person who asked has a payment page open for the earlier quote, and it could not be closed just now, so that quote may still turn out paid. Nothing is wrong: the site keeps trying. Send the new quote again in a few minutes.',
            }, 'warning'),
            default => self::answer($request, 'There is no finished quote to send. Fill in the quote below and try again.', 'warning'),
        };
    }

    /**
     * "Send the quote’s email again": for a quote that can be paid and whose
     * invitation never went or could not be sent. A new link is made (the
     * old one reached nobody) and emailed. A quote whose invitation did
     * go is left alone, so the link in the buyer's inbox stays good.
     */
    public function invite(Request $http, PieceRequest $request, Quotes $quotes): RedirectResponse
    {
        self::person($http);
        $request->load('quotes');
        $quote = $request->liveQuote();
        $invited = $quote !== null && $quote->isOpen() && $quotes->canBePaid() ? $quotes->invite($quote) : null;
        $email = (string) $request->email;

        if ($invited === null) {
            return self::answer($request, 'Nothing was sent: there is no open quote here whose email is still to be sent. Look below to see where the request stands.', 'warning');
        }

        return match ($invited['email']) {
            OrderEmails::SENT => self::answer($request, 'The quote’s email has been sent to '.$email.', with a new link to pay.'),
            OrderEmails::WITHHELD => self::answer(
                $request,
                'The quote’s email was not sent. '.MailNotSent::words($email).' Copy the link below and send it to the person who asked yourself. It is shown only this once.',
                'warning',
                ShopAddresses::quote($invited['token']),
            ),
            default => self::answer(
                $request,
                'Nobody was emailed: this request has no email address any more. Copy the link below and send it to the person who asked yourself. It is shown only this once.',
                'warning',
                ShopAddresses::quote($invited['token']),
            ),
        };
    }

    /** "Withdraw this quote", and "Try again" while it is being withdrawn. */
    public function withdraw(Request $http, PieceRequest $request, Quotes $quotes): RedirectResponse
    {
        $request->load('quotes');
        $quote = $request->liveQuote();

        if ($quote === null || $quote->state === QuoteState::Paid) {
            return self::answer($request, 'There was no open quote to withdraw. Look below to see where the request stands.', 'warning');
        }

        return match ($quotes->withdraw($quote, self::person($http))) {
            Withdrawal::Withdrawn => $this->withdrawn($request, $quote->id),
            Withdrawal::BeingWithdrawn => self::answer($request, 'The quote can no longer be opened to pay. But the person who asked has a payment page open for it, and that page could not be closed just now, so it may still turn out paid. Nothing is wrong: the site keeps trying, and you can try again here in a few minutes.', 'warning'),
            Withdrawal::Paid => self::answer($request, 'The quote was not withdrawn: the buyer has paid it. The payment stands on the terms they saw, and the order is in Orders. If they paid at the very moment you withdrew it, the order asks for your attention there.', 'warning'),
            Withdrawal::NeedsAttention => self::answer($request, 'The quote can no longer be opened to pay, but what the payment provider says about a payment already started does not add up. See that order in Orders: it needs your attention.', 'warning'),
            Withdrawal::Busy => self::answer($request, 'The shop was busy with this quote at that moment, so nothing was changed. Please try again.', 'warning'),
            Withdrawal::NotOpen => self::answer($request, 'There was no open quote to withdraw. Look below to see where the request stands.', 'warning'),
        };
    }

    private function withdrawn(PieceRequest $request, int $quoteId): RedirectResponse
    {
        $email = $request->emails()->where('marker', 'withdrawn:'.$quoteId)->value('outcome');
        $done = 'The quote is withdrawn and can no longer be paid.';

        return match ($email) {
            OrderEmails::SENT => self::answer($request, $done.' The person who asked has been emailed a short note saying so.'),
            OrderEmails::WITHHELD => self::answer($request, $done.' '.MailNotSent::words((string) $request->email), 'warning'),
            default => self::answer($request, $done.' Nobody was emailed: the request has no email address for them.'),
        };
    }

    /** "Decline this request", with an optional short message that is emailed to the requester. */
    public function decline(Request $http, PieceRequest $request, RequestEmails $emails, Quotes $quotes): RedirectResponse
    {
        self::letRunOut($request, $quotes);

        $data = $http->validate([
            'message' => ['nullable', 'string', 'max:'.self::DECLINE_MAX],
        ], [
            'message.max' => 'That is too long. Use at most '.self::DECLINE_MAX.' characters.',
        ]);

        $note = RequestText::tidy($data['message'] ?? null);

        // Under the request's lock, which sending a quote takes too
        // (underLock()): only a request that is still open and has no
        // quote that can be paid, is being withdrawn or was paid.
        $declined = self::underLock($request, fn (): bool => self::stillOpen($request)->toBase()->update([
            'state' => RequestState::Declined->value,
            'declined_at' => now(),
            'decline_note' => $note,
            'draft' => null,
            'updated_at' => now(),
        ]) === 1);

        if (! $declined) {
            return self::answer($request, 'The request was not declined. Withdraw its quote first if one is open; look below to see where it stands.', 'warning');
        }

        $by = self::person($http);
        $request = PieceRequest::query()->whereKey($request->id)->firstOrFail();
        ActivityRecorder::record(ActivityAction::RequestDeclined, $request, $request->inWords(), $by);

        return match ($emails->fromStudio($request, 'declined', 'declined:'.$request->id, new RequestDeclined($request))) {
            OrderEmails::SENT => self::answer($request, 'The request is declined, and the person who asked has been emailed'.($note !== null ? ' with your message.' : '.')),
            OrderEmails::WITHHELD => self::answer($request, 'The request is declined. '.MailNotSent::words((string) $request->email), 'warning'),
            default => self::answer($request, 'The request is declined. Nobody was emailed: the request has no email address for them.'),
        };
    }

    /** "Close this request": put away without a quote and without a word to the requester. */
    public function close(Request $http, PieceRequest $request, Quotes $quotes): RedirectResponse
    {
        self::letRunOut($request, $quotes);

        $by = self::person($http);
        $closed = self::underLock($request, fn (): bool => self::stillOpen($request)->toBase()->update([
            'state' => RequestState::Closed->value,
            'closed_at' => now(),
            'closed_by' => $by->id,
            'updated_at' => now(),
        ]) === 1);

        if (! $closed) {
            return self::answer($request, 'The request was not closed. Withdraw its quote first if one is open; look below to see where it stands.', 'warning');
        }

        ActivityRecorder::record(ActivityAction::RequestClosed, $request, $request->inWords(), $by);

        return self::answer($request, 'The request is closed. The person who asked has not been told anything. You can open it again.');
    }

    public function reopen(Request $http, PieceRequest $request): RedirectResponse
    {
        $reopened = self::underLock($request, fn (): bool => PieceRequest::query()->whereKey($request->id)->where('state', RequestState::Closed)->toBase()->update([
            'state' => $request->quotes()->exists() ? RequestState::Quoted->value : RequestState::Waiting->value,
            'closed_at' => null,
            'closed_by' => null,
            'updated_at' => now(),
        ]) === 1);

        if ($reopened) {
            ActivityRecorder::record(ActivityAction::RequestReopened, $request, $request->inWords(), self::person($http));
        }

        return self::answer($request, $reopened ? 'The request is open again.' : 'The request was not closed, so there was nothing to open again.', $reopened ? 'success' : 'warning');
    }

    /**
     * Her private note, saved when she presses Save, and only if the
     * stored note is still what her page showed (as on an order).
     */
    public function note(Request $http, PieceRequest $request): RedirectResponse
    {
        $data = $http->validate([
            'note' => ['nullable', 'string', 'max:'.self::NOTE_MAX],
            'was' => ['nullable', 'string', 'max:'.self::NOTE_MAX],
        ], [
            'note.max' => 'The note is too long. Use at most '.self::NOTE_MAX.' characters.',
        ]);

        $note = self::noteText($data['note'] ?? null);
        $was = self::noteText($data['was'] ?? null);

        if ($note === $was) {
            return self::answer($request, 'The note is as it was: nothing to save.');
        }

        $saved = PieceRequest::query()->whereKey($request->id)
            ->where(fn (Builder $same) => $was === null ? $same->whereNull('private_notes') : $same->where('private_notes', $was))
            ->toBase()->update(['private_notes' => $note, 'updated_at' => now()]) === 1;

        if (! $saved) {
            throw ValidationException::withMessages([
                'note' => 'Someone else changed this note while you were writing, so yours was not saved. Copy what you wrote, reload the page to see theirs, and add yours again.',
            ]);
        }

        ActivityRecorder::record(ActivityAction::RequestNoteSaved, $request, $request->inWords(), self::person($http));

        return self::answer($request, 'The note is saved.');
    }

    /**
     * Keeps what the quote's form sent as the request's draft. False when
     * the request cannot have a quote written for it any more.
     *
     * @throws ValidationException
     */
    private function storeDraft(Request $http, PieceRequest $request): bool
    {
        $draft = QuoteDraft::fromInput($http->only(['title', 'description', 'price', 'shipping', 'lead_time', 'conditions', 'valid_until']));

        $saved = PieceRequest::query()->whereKey($request->id)
            ->whereIn('state', [RequestState::Waiting, RequestState::Quoted])
            ->whereDoesntHave('quotes', fn (Builder $quotes) => $quotes->whereIn('state', [QuoteState::Paid, QuoteState::BeingWithdrawn]))
            ->update(['draft' => json_encode($draft->toStoredArray(), JSON_THROW_ON_ERROR), 'updated_at' => now()]) === 1;

        if ($saved && $request->draft != $draft->toStoredArray()) {
            ActivityRecorder::record(ActivityAction::QuoteDraftSaved, $request, $request->inWords(), self::person($http));
        }

        return $saved;
    }

    /**
     * A quote past its date is marked as run out by the scheduled run
     * within a minute. So that she never waits for that, it is also done
     * when she looks at the request or acts on it (Quotes::runOut(), which
     * leaves a quote with a payment page still open as it is).
     */
    private static function letRunOut(PieceRequest $request, Quotes $quotes): void
    {
        $last = $request->quotes()->reorder()->orderByDesc('id')->first();

        if ($last !== null && $last->state === QuoteState::Sent && $last->hasRunOut()) {
            $quotes->runOut($last);
        }
    }

    /**
     * The request, if it is still open and nothing stands in the way of
     * declining or closing it: no quote that can be paid, is being
     * withdrawn or was paid.
     *
     * @return Builder<PieceRequest>
     */
    private static function stillOpen(PieceRequest $request): Builder
    {
        return PieceRequest::query()->whereKey($request->id)
            ->whereIn('state', [RequestState::Waiting, RequestState::Quoted])
            ->whereDoesntHave('quotes', fn (Builder $quotes) => $quotes->whereIn('state', [QuoteState::Sent, QuoteState::BeingWithdrawn, QuoteState::Paid]));
    }

    /**
     * A change to whether the request is open, made holding the request's
     * row lock: the lock Quotes::send() and Quotes::invite() hold while
     * they write a quote or its invitation. So a decline and a "Send to
     * the buyer" pressed at the same instant go one after the other, and
     * whichever is second sees what the first did: a declined request
     * gets no quote, and a request with a quote is not declined. Without
     * the lock the UPDATE's own check for a live quote could be made
     * against a moment before the other's commit.
     *
     * At READ COMMITTED, so the check made after the lock is given reads
     * what is committed then, not a snapshot from before the wait.
     *
     * @param  callable(): bool  $change
     */
    private static function underLock(PieceRequest $request, callable $change): bool
    {
        return ReadCommittedTransaction::run(function () use ($request, $change): bool {
            PieceRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            return $change();
        });
    }

    private static function person(Request $http): User
    {
        $user = $http->user();

        if (! $user instanceof User) {
            throw new NotFoundHttpException;
        }

        return $user;
    }

    /** Line endings made one kind; an empty note is no note. */
    private static function noteText(?string $text): ?string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $text));

        return $text === '' ? null : $text;
    }

    /**
     * Back to the request, with what came of the action in a sentence.
     *
     * @param  'success'|'warning'  $type
     * @param  string|null  $copy  A link for her to copy, shown this once: a quote's invitation whose email was not sent.
     */
    private static function answer(PieceRequest $request, string $message, string $type = 'success', ?string $copy = null): RedirectResponse
    {
        Inertia::flash(self::ANSWER, array_filter(['type' => $type, 'message' => $message, 'copy' => $copy]));

        return to_route('studio.requests.show', $request->id);
    }
}
