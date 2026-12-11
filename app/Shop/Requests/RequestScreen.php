<?php

namespace App\Shop\Requests;

use App\Enums\ActivityAction;
use App\Enums\QuoteState;
use App\Enums\RequestKind;
use App\Enums\RequestState;
use App\Enums\StudioPermission;
use App\Http\Controllers\Shop\RequestPageController;
use App\Models\ActivityLogEntry;
use App\Models\Order;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Models\RequestEmail;
use App\Models\User;
use App\Notifications\Shop\Requests\QuoteInvitation;
use App\Shop\Money;
use App\Shop\Orders\OrderEmails;
use App\Shop\OwedEmails;
use App\Support\SiteSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * A request as the studio's screens show it (plan section 11): one row of
 * the list, and everything on the request's own page. Only for people
 * who may see orders: it carries the requester's name and email address.
 *
 * Everything the requester typed is sent as plain text and shown as text.
 * Nothing here is a provider's word for anything; the history is in
 * sentences, built from what the request, its quotes and its emails
 * record and from what people did in the studio.
 */
final class RequestScreen
{
    /** How much of what was written the list shows. */
    public const EXCERPT = 120;

    private const FROM_THE_LOG = [
        ActivityAction::QuoteSent,
        ActivityAction::QuoteWithdrawn,
        ActivityAction::RequestDeclined,
        ActivityAction::RequestClosed,
        ActivityAction::RequestReopened,
        ActivityAction::RequesterDetailsRemoved,
    ];

    private const EMAILS = [
        'received' => 'that the request arrived',
        'new_request' => 'the news of the new request',
        'invitation' => 'the quote, with its link to pay',
        'withdrawn' => 'that the quote was withdrawn',
        'declined' => 'that the request was declined',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function row(PieceRequest $request): array
    {
        $status = RequestStatus::of($request);

        return [
            'id' => $request->id,
            'kind' => $request->kind->value,
            'kindLabel' => $request->kind === RequestKind::Commission ? 'Commission' : 'Made to order',
            'at' => $request->created_at?->toIso8601String(),
            'name' => self::name($request),
            'what' => self::what($request),
            'excerpt' => Str::limit((string) preg_replace('/\s+/u', ' ', (string) $request->message), self::EXCERPT, '…'),
            'status' => ['key' => $status->value, 'label' => $status->label(), 'next' => $status->next(), 'toDo' => $status->needsDoing()],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(PieceRequest $request, User $viewer, Quotes $quotes, SiteSettings $settings): array
    {
        $request->load(['quotes', 'series']);
        $status = RequestStatus::of($request);
        $last = $request->lastQuote();
        $live = $request->liveQuote();
        $commission = $request->kind === RequestKind::Commission;
        $over = in_array($status, [RequestStatus::Paid, RequestStatus::Declined, RequestStatus::Closed], true);
        $draft = QuoteDraft::of($request);
        $series = $request->series;

        return [
            'id' => $request->id,
            'kind' => $request->kind->value,
            'title' => $request->inWords(),
            'at' => $request->created_at?->toIso8601String(),
            'status' => ['key' => $status->value, 'label' => $status->label(), 'next' => $status->next(), 'toDo' => $status->needsDoing()],
            'name' => self::name($request),
            'email' => filled($request->email) ? $request->email : null,
            'detailsRemoved' => $request->requester_details_removed_at !== null,
            'mailSubject' => $commission ? 'Your commission request' : 'Your request for '.self::what($request),
            // What she asked for, as it was when she asked.
            'asked' => $commission ? self::answers($request) : self::chosen($request),
            'series' => ! $commission && $series !== null ? [
                'title' => trim($series->title) !== '' ? $series->title : 'Untitled series',
                'url' => ! $series->trashed() && $viewer->holds(StudioPermission::ManageArtwork) ? route('studio.series.edit', $series->id) : null,
                'trashed' => $series->trashed(),
            ] : null,
            'message' => $request->message,
            'note' => $request->private_notes,
            'declineNote' => $request->decline_note,
            // The quote she is writing, or what its form would start with.
            'draft' => $draft?->toForm(),
            'suggested' => ($last !== null ? self::fromQuote($last) : QuoteDraft::suggestedFor($request, $settings))->toForm(),
            'quote' => $last !== null ? self::quote($last) : null,
            'earlier' => array_values($request->quotes->slice(0, -1)->reverse()->map(fn (Quote $quote): array => [
                'sent' => $quote->created_at?->toIso8601String(),
                'total' => Money::cents($quote->totalCents())->formatExact(),
                'state' => self::quoteState($quote),
            ])->all()),
            'can' => [
                // A quote can be written while nothing is paid and the request is open.
                'writeQuote' => ! $over && $status !== RequestStatus::BeingWithdrawn,
                // A sent quote that is still in the way of a new one.
                'replaces' => $live !== null && $live->state === QuoteState::Sent,
                'withdraw' => $live !== null && in_array($live->state, [QuoteState::Sent, QuoteState::BeingWithdrawn], true),
                'decline' => ! $over && $live === null,
                'close' => ! $over && $live === null,
                'reopen' => $request->state === RequestState::Closed && $status === RequestStatus::Closed,
            ],
            // A quote cannot be sent, or paid, while the shop is off.
            'canBePaid' => $quotes->canBePaid(),
            'history' => self::history($request),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function quote(Quote $quote): array
    {
        $order = Order::query()->where('quote_id', $quote->id)->orderByDesc('id')->first();
        $paidOrder = $quote->state === QuoteState::Paid && $order !== null && $order->payment_state->wasPaid() ? $order : null;

        return [
            'state' => $quote->hasRunOut() ? QuoteState::Expired->value : $quote->state->value,
            'stateLabel' => self::quoteState($quote),
            'title' => $quote->title,
            'kind' => QuoteInvitation::kind($quote),
            'description' => $quote->description,
            'leadTime' => $quote->lead_time,
            'conditions' => $quote->conditions,
            'price' => Money::cents($quote->price_cents)->formatExact(),
            'shipping' => Money::cents($quote->shipping_cents)->formatExact(),
            'total' => Money::cents($quote->totalCents())->formatExact(),
            'payUntil' => RequestPageController::date($quote->lastDay()->toDateString()),
            'sent' => $quote->created_at?->toIso8601String(),
            'opened' => $quote->first_opened_at?->toIso8601String(),
            // Whether its invitation is still to be sent: "owed" (no row
            // says it was ever handed over; the minute's run sends it, or
            // she does) or "failed" (it could not be sent). Null: it went,
            // or the quote is over.
            'invitation' => $quote->isOpen() ? self::invitation($quote) : null,
            // The buyer started paying and has not finished.
            'paying' => $order !== null && $order->payment_state->value === 'waiting',
            'order' => $paidOrder !== null ? ['number' => $paidOrder->number, 'url' => route('studio.orders.show', $paidOrder->id)] : null,
        ];
    }

    /** @return 'owed'|'failed'|null */
    private static function invitation(Quote $quote): ?string
    {
        $state = Quotes::invitationState($quote);

        // In its first moments it is simply being sent.
        return $state === Quotes::INVITATION_OWED && $quote->created_at?->gt(now()->subSeconds(OwedEmails::GRACE_SECONDS)) ? null : $state;
    }

    private static function quoteState(Quote $quote): string
    {
        return $quote->hasRunOut() ? QuoteState::Expired->label() : $quote->state->label();
    }

    /** A new draft that starts from a quote already sent: for replacing it. */
    private static function fromQuote(Quote $quote): QuoteDraft
    {
        return new QuoteDraft(
            $quote->title,
            $quote->description,
            $quote->price_cents,
            $quote->shipping_cents,
            $quote->lead_time,
            $quote->conditions,
            QuoteDraft::defaultValidUntil()->toDateString(),
        );
    }

    /** Who asked, or a few words once her details were removed. */
    private static function name(PieceRequest $request): string
    {
        return filled($request->name) ? $request->name : 'Details removed';
    }

    /** "Farmyard Animals, Sheep × 2", or the kind of piece of a commission. */
    private static function what(PieceRequest $request): string
    {
        if ($request->kind === RequestKind::Commission) {
            $piece = $request->answers['piece'] ?? null;

            return is_string($piece) && trim($piece) !== '' ? $piece : 'A commission';
        }

        $series = is_string($request->chosen['series'] ?? null) ? trim($request->chosen['series']) : '';
        $style = is_string($request->chosen['style'] ?? null) ? trim($request->chosen['style']) : '';

        return ($series !== '' ? $series : 'A made-to-order piece').($style !== '' ? ', '.$style : '').($request->quantity > 1 ? ' × '.$request->quantity : '');
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private static function answers(PieceRequest $request): array
    {
        $rows = [];

        foreach (CommissionForm::ANSWERS as $key => $label) {
            $answer = $request->answers[$key] ?? null;

            if (is_string($answer) && trim($answer) !== '') {
                $rows[] = ['label' => $label, 'value' => $key === 'needed_by' ? RequestPageController::date($answer) : $answer];
            }
        }

        return $rows;
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private static function chosen(PieceRequest $request): array
    {
        $text = fn (string $key): ?string => is_string($request->chosen[$key] ?? null) && trim($request->chosen[$key]) !== '' ? trim($request->chosen[$key]) : null;
        $each = is_int($request->chosen['price_cents'] ?? null) ? $request->chosen['price_cents'] : null;

        return array_values(array_filter([
            ['label' => 'Series', 'value' => $text('series') ?? 'A made-to-order piece'],
            $text('style') !== null ? ['label' => 'Style', 'value' => (string) $text('style')] : null,
            ['label' => 'How many', 'value' => (string) $request->quantity],
            $each !== null ? ['label' => 'The series’ price for one, when they asked', 'value' => Money::cents($each)->formatExact()] : null,
            $text('lead_time') !== null ? ['label' => 'How long it takes, when they asked', 'value' => (string) $text('lead_time')] : null,
        ]));
    }

    /**
     * What happened to the request, oldest first, in sentences.
     *
     * @return list<array{at: string, text: string}>
     */
    public static function history(PieceRequest $request): array
    {
        /** @var list<array{0: CarbonInterface, 1: int, 2: string}> $lines */
        $lines = [];
        $add = function (?CarbonInterface $at, string $text) use (&$lines): void {
            if ($at !== null) {
                $lines[] = [$at, count($lines), $text];
            }
        };

        $add($request->created_at, 'The request arrived through the website.');

        foreach ($request->quotes as $quote) {
            $add($quote->first_opened_at, 'The quote’s page was opened for the first time.');
            // Every withdrawal passes through "being withdrawn"; the line
            // is true only of one that is still there.
            if ($quote->state === QuoteState::BeingWithdrawn) {
                $add($quote->being_withdrawn_at, 'The quote was closed to new payments. A payment page open for it could not be closed at once.');
            }
            $add($quote->expired_at, 'The quote ran out without being paid.');

            if ($quote->paid_at !== null) {
                $number = Order::query()->where('quote_id', $quote->id)->whereNotNull('paid_at')->value('number');
                $add($quote->paid_at, 'The quote was paid'.(is_string($number) ? ': order '.$number.'.' : '.'));
            }
        }

        foreach ($request->emails()->get() as $email) {
            $add($email->created_at, self::email($email));
        }

        $log = ActivityLogEntry::query()->with('user')
            ->where('subject_type', class_basename($request))->where('subject_id', $request->id)
            ->whereIn('action', self::FROM_THE_LOG)->orderBy('id')->get();

        foreach ($log as $entry) {
            $name = $entry->user_id === null ? 'The site' : ($entry->user->name ?? 'Someone who is no longer here');

            $add($entry->created_at, match ($entry->action) {
                ActivityAction::QuoteSent => $name.' sent a quote to the person who asked'.(str_contains($entry->summary, 'replacing') ? ', replacing the earlier one.' : '.'),
                ActivityAction::QuoteWithdrawn => $name.(str_contains($entry->summary, 'to be replaced') ? ' withdrew the earlier quote, to replace it.' : ' withdrew the quote. It can no longer be paid.'),
                ActivityAction::RequestDeclined => $name.' declined the request.',
                ActivityAction::RequestClosed => $name.' closed the request without a quote.',
                ActivityAction::RequestReopened => $name.' opened the request again.',
                default => $name.' removed the name and email address of the person who asked from the request.',
            });
        }

        usort($lines, fn (array $a, array $b): int => [$a[0]->getTimestamp(), $a[1]] <=> [$b[0]->getTimestamp(), $b[1]]);

        return array_map(fn (array $line): array => ['at' => $line[0]->toIso8601String(), 'text' => $line[2]], $lines);
    }

    /** What became of one email, in a sentence. */
    public static function email(RequestEmail $email): string
    {
        $what = self::EMAILS[$email->kind] ?? 'an email about the request';
        $to = $email->recipient === RequestEmails::STUDIO ? 'studio' : 'person who asked';

        return match ($email->outcome) {
            OrderEmails::SENT => 'The '.$to.' was emailed '.$what.'.',
            OrderEmails::WITHHELD => 'An email to the '.$to.' was withheld: this test site only writes to listed addresses. It was '.$what.'.',
            OrderEmails::HELD_BACK => 'The '.$to.' was not emailed '.$what.': the day’s limit for emails caused by visitors had been reached.',
            OrderEmails::FAILED => $to === 'studio'
                ? 'The site tried to email the studio '.$what.', but the email could not be sent.'
                : 'An email to the person who asked could not be sent. It was '.$what.'. You can write to them yourself.',
            default => $to === 'studio'
                ? 'The studio was not emailed '.$what.': the site has no contact email address. You can set one in Site settings.'
                : 'The person who asked was not emailed '.$what.': the request has no email address for them.',
        };
    }
}
