<?php

namespace App\Shop\Requests;

use App\Models\PieceRequest;
use App\Models\RequestEmail;
use App\Notifications\Shop\TiedToItsRecord;
use App\Security\MailAllowance;
use App\Security\MailOnlyTo;
use App\Shop\Orders\OrderEmails;
use App\Support\ReadCommittedTransaction;
use App\Support\SiteSettings;
use Illuminate\Notifications\Notification as Email;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * The one way an email about a request or its quote goes out (plan
 * section 12), built like the orders' (App\Shop\Orders\OrderEmails) and
 * answering in the same words (OrderEmails::SENT and the rest).
 *
 * **Once.** Every email has a `marker` naming what it follows (the
 * request's arrival, a quote's sending, a quote's withdrawal), and
 * `request_emails.marker` is unique. The row is written first, in the same
 * transaction that hands the email to the queue; a second asking with the
 * same marker finds the row and sends nothing.
 *
 * **To whom.** To the requester, an email is addressed to the request
 * (PieceRequest::routeNotificationForMail()), so what waits in the queue
 * names the request's row and nothing of hers. To the studio, it goes to
 * the site's contact address.
 *
 * **Whose allowance.** Request emails count as messages from strangers do
 * (plan section 12, D-147), not as order emails:
 *
 * - what a stranger causes by sending the form (the acknowledgement to
 *   the address she typed; the notice to the studio) is held back when
 *   the day's allowance for it, or the site's for emails caused by
 *   outsiders, is used up. The request is stored and listed either way;
 * - what Cornelia sends by pressing a button (the invitation to pay, a
 *   refusal, a withdrawal) is never held back, and is counted in the
 *   site's total as every email the studio sends is.
 *
 * **What became of it** is kept with the row and shown in the request's
 * history, never "emailed" when it was not (D-167, D-180). An email the
 * queue gives up after a day of tries becomes "failed" there
 * (couldNotBeSent()).
 */
final class RequestEmails
{
    public const REQUESTER = 'requester';

    public const STUDIO = 'studio';

    public function __construct(
        private readonly SiteSettings $settings,
        private readonly MailOnlyTo $onlyTo,
    ) {}

    /**
     * "Your request has arrived", to the address the visitor typed.
     *
     * @return string|null What became of it; null if it was dealt with before.
     */
    public function acknowledge(PieceRequest $request, Email $email): ?string
    {
        return $this->once($request, 'received', self::REQUESTER, 'received:'.$request->id, $email, function () use ($request, $email): string {
            if ($request->routeNotificationForMail() === null) {
                return OrderEmails::NO_ADDRESS;
            }

            if (! MailAllowance::forRequestAcknowledgement()) {
                return OrderEmails::HELD_BACK;
            }

            $request->notify($email);

            return $this->onlyTo->allows($request->email) ? OrderEmails::SENT : OrderEmails::WITHHELD;
        });
    }

    /** The studio is told of a new request, as it is of a new message. */
    public function tellTheStudio(PieceRequest $request, Email $email): ?string
    {
        return $this->once($request, 'new_request', self::STUDIO, 'new-request:'.$request->id, $email, function () use ($email): string {
            $address = trim((string) $this->settings->contactEmail());

            if ($address === '') {
                return OrderEmails::NO_ADDRESS;
            }

            if (! MailAllowance::forInquiryNotice()) {
                return OrderEmails::HELD_BACK;
            }

            Notification::route('mail', $address)->notify($email);

            return $this->onlyTo->allows($address) ? OrderEmails::SENT : OrderEmails::WITHHELD;
        });
    }

    /**
     * An email Cornelia sends to the requester by something she does in
     * the studio: the invitation to pay, a refusal, a withdrawal.
     *
     * @param  string  $kind  "invitation", "declined", "withdrawn".
     * @param  string  $marker  What it follows, with that thing's own number. Unique for ever.
     */
    public function fromStudio(PieceRequest $request, string $kind, string $marker, Email $email): ?string
    {
        return $this->once($request, $kind, self::REQUESTER, $marker, $email, function () use ($request, $email): string {
            if ($request->routeNotificationForMail() === null) {
                return OrderEmails::NO_ADDRESS;
            }

            MailAllowance::sentByStudio();
            $request->notify($email);

            return $this->onlyTo->allows($request->email) ? OrderEmails::SENT : OrderEmails::WITHHELD;
        });
    }

    /**
     * The queue gave an email up: its row says so, if it still says
     * "sent". Called by the email itself (KeepsTrying::failed()).
     */
    public static function couldNotBeSent(string $marker): void
    {
        RequestEmail::query()->where('marker', $marker)->where('outcome', OrderEmails::SENT)->toBase()->update(['outcome' => OrderEmails::FAILED]);
    }

    /**
     * @param  callable(): string  $send  Hands the email over, or not, and says which.
     */
    private function once(PieceRequest $request, string $kind, string $recipient, string $marker, Email $email, callable $send): ?string
    {
        // So that the email can say in this row what became of it, should
        // the queue give it up (App\Notifications\Shop\KeepsTrying).
        if ($email instanceof TiedToItsRecord) {
            $email->follows(TiedToItsRecord::REQUEST, $marker);
        }

        // At READ COMMITTED: the count of the site's emails is kept in the
        // database too (the cache), and counting reads it plainly and then
        // locks it. At the default level a count that another request
        // committed in between makes that lock fail ("record has changed
        // since last read", 1020), and the whole action with it.
        return ReadCommittedTransaction::run(function () use ($request, $kind, $recipient, $marker, $send): ?string {
            // INSERT IGNORE: whoever comes second waits here for the first
            // to finish, then finds the marker taken.
            $first = RequestEmail::query()->insertOrIgnore([
                'request_id' => $request->id,
                'kind' => $kind,
                'recipient' => $recipient,
                'marker' => $marker,
                'outcome' => OrderEmails::SENT,
                'created_at' => now(),
            ]) === 1;

            if (! $first) {
                return null;
            }

            $outcome = $send();

            if ($outcome !== OrderEmails::SENT) {
                RequestEmail::query()->where('marker', $marker)->update(['outcome' => $outcome]);

                if ($outcome === OrderEmails::NO_ADDRESS && $recipient === self::STUDIO) {
                    Log::warning('The studio could not be emailed about a request: the site has no contact address.', ['request' => $request->id]);
                }
            }

            return $outcome;
        });
    }
}
