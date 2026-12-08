<?php

namespace App\Shop\Orders;

use App\Enums\ActivityAction;
use App\Models\Order;
use App\Models\OrderEmail;
use App\Notifications\Shop\TiedToItsRecord;
use App\Security\Allowance;
use App\Security\MailOnlyTo;
use App\Support\ActivityRecorder;
use App\Support\ReadCommittedTransaction;
use App\Support\SiteSettings;
use Illuminate\Notifications\Notification as Email;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * The one way an email about an order goes out (plan section 12).
 *
 * **Once.** Every email follows something that has a number of its own:
 * an announcement (App\Shop\Announcements), a shipment, a cancellation.
 * That is its `marker`, and `order_emails.marker` is unique. The row is
 * written first, in the same transaction that hands the email to the
 * queue, so on the database queue both are stored or neither is; a second
 * asking with the same marker, a moment later or at the same instant from
 * another worker, finds the row and sends nothing. Announcements are
 * delivered at least once; emails therefore once.
 *
 * **To whom.** To the buyer, an email is addressed to the order
 * (Order::routeNotificationForMail()), so what waits in the queue names
 * the order's row and nothing of hers. To the studio, it goes to the
 * site's contact address, as a visitor's message does.
 *
 * **What became of it** is kept with the row and shown in the order's
 * history, never "emailed" when it was not:
 *
 * - `sent`: handed to the mail queue, which tries it for most of a day
 *   (App\Notifications\Shop\KeepsTrying).
 * - `failed`: the queue gave it up after all those tries, or the emails
 *   of an announcement could never be made (couldNotBeSent(),
 *   neverSent()). The history says it could not be sent.
 * - `withheld`: this is a test site that writes only to listed addresses
 *   (App\Security\MailOnlyTo, D-161), and this address is not listed. Asked
 *   beforehand, like every screen that says so (D-180); the email is still
 *   handed over and the mailer is what withholds it.
 * - `held_back`: the day's limit for order emails was reached.
 * - `no_address`: the order has no email address for the buyer, or the
 *   site has no contact address.
 *
 * **The day's limit** (`shop.mail.per_day`) is the orders' own: these
 * emails are neither counted in nor held back by the limit that protects
 * the studio from strangers' messages (D-147). Two kinds are never held
 * back, only counted: the studio is always told of a paid order, and of
 * an order that needs attention because money is involved. When the
 * limit is reached the log says so, and the activity log once a day.
 */
final class OrderEmails
{
    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const WITHHELD = 'withheld';

    public const HELD_BACK = 'held_back';

    public const NO_ADDRESS = 'no_address';

    public const BUYER = 'buyer';

    public const STUDIO = 'studio';

    public const DAY = 86400;

    private const KEY = 'mail:orders';

    public function __construct(
        private readonly SiteSettings $settings,
        private readonly MailOnlyTo $onlyTo,
    ) {}

    public static function perDay(): int
    {
        return max(0, (int) config('shop.mail.per_day', 40));
    }

    /** How many order emails were counted today. */
    public static function countedToday(): int
    {
        return Allowance::count(self::KEY);
    }

    /**
     * An email to the buyer of an order.
     *
     * @param  string  $kind  What the email is: "confirmed", "sent", "refunded", "cancelled".
     * @param  string  $marker  What it follows, with that thing's own number. Unique for ever.
     * @return string|null What became of it; null if this marker was dealt with before.
     */
    public function toBuyer(Order $order, string $kind, string $marker, Email $email): ?string
    {
        return $this->once($order, $kind, self::BUYER, $marker, $email, function () use ($order, $email): string {
            $address = (string) $order->email;

            if (trim($address) === '' || $order->buyer_details_removed_at !== null) {
                return self::NO_ADDRESS;
            }

            if (! $this->allowed(always: false)) {
                return self::HELD_BACK;
            }

            $order->notify($email);

            return $this->onlyTo->allows($address) ? self::SENT : self::WITHHELD;
        });
    }

    /**
     * An email to the studio about an order, at the site's contact address.
     *
     * @param  bool  $always  Never held back by the day's limit, only counted.
     */
    public function toStudio(Order $order, string $kind, string $marker, Email $email, bool $always): ?string
    {
        return $this->once($order, $kind, self::STUDIO, $marker, $email, function () use ($order, $email, $always): string {
            $address = trim((string) $this->settings->contactEmail());

            if ($address === '') {
                Log::warning('The studio could not be emailed about an order: the site has no contact address.', ['order' => $order->number]);

                return self::NO_ADDRESS;
            }

            if (! $this->allowed($always)) {
                return self::HELD_BACK;
            }

            Notification::route('mail', $address)->notify($email);

            return $this->onlyTo->allows($address) ? self::SENT : self::WITHHELD;
        });
    }

    /**
     * @param  callable(): string  $send  Hands the email over, or not, and says which.
     */
    private function once(Order $order, string $kind, string $recipient, string $marker, Email $email, callable $send): ?string
    {
        // So that the email can say in this row what became of it, should
        // the queue give it up.
        if ($email instanceof TiedToItsRecord) {
            $email->follows(TiedToItsRecord::ORDER, $marker);
        }

        // At READ COMMITTED, as App\Shop\Requests\RequestEmails::once()
        // does and for its reason: the day's count is kept in the database
        // too, and at the default level a count committed by another
        // request in between fails this one (1020).
        return ReadCommittedTransaction::run(function () use ($order, $kind, $recipient, $marker, $send): ?string {
            // INSERT IGNORE: whoever comes second waits here for the first
            // to finish, then finds the marker taken.
            $first = OrderEmail::query()->insertOrIgnore([
                'order_id' => $order->id,
                'kind' => $kind,
                'recipient' => $recipient,
                'marker' => $marker,
                'outcome' => self::SENT,
                'created_at' => now(),
            ]) === 1;

            if (! $first) {
                return null;
            }

            $outcome = $send();

            if ($outcome !== self::SENT) {
                OrderEmail::query()->where('marker', $marker)->update(['outcome' => $outcome]);
            }

            return $outcome;
        });
    }

    /**
     * The queue gave an email up: its row says so, if it still says
     * "sent". Called by the email itself (KeepsTrying::failed()).
     */
    public static function couldNotBeSent(string $marker): void
    {
        OrderEmail::query()->where('marker', $marker)->where('outcome', self::SENT)->toBase()->update(['outcome' => self::FAILED]);
    }

    /**
     * An email that could never even be handed to the queue (the
     * listener that makes it failed for good): a row that says so, unless
     * the email has a row already.
     */
    public static function neverSent(Order $order, string $kind, string $recipient, string $marker): void
    {
        OrderEmail::query()->insertOrIgnore([
            'order_id' => $order->id,
            'kind' => $kind,
            'recipient' => $recipient,
            'marker' => $marker,
            'outcome' => self::FAILED,
            'created_at' => now(),
        ]);
    }

    /**
     * Takes one from the day's allowance. False when it is used up and
     * this email may be held back.
     */
    private function allowed(bool $always): bool
    {
        $limit = self::perDay();

        if (Allowance::take(self::KEY, self::DAY) <= $limit || $always) {
            return true;
        }

        Log::warning('An email about an order was not sent: the day\'s limit for order emails has been reached.', ['limit' => $limit]);

        if (Cache::add('mail-held-noted:'.self::KEY, true, max(1, Allowance::secondsLeft(self::KEY)))) {
            ActivityRecorder::record(
                ActivityAction::EmailsHeldBack,
                null,
                sprintf('No more emails to buyers about orders for a day (%d a day). The studio is still told of every paid order', $limit),
                null,
            );
        }

        return false;
    }
}
