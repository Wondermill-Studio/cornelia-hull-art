<?php

namespace App\Shop\Orders;

use App\Enums\AttentionReason;
use App\Enums\PaymentState;
use App\Models\Order;

/**
 * For an order that needs a person: what happened, what the site did by
 * itself, and exactly what to do, in sentences (plan section 11, D-167).
 * One entry for every App\Enums\AttentionReason: the `match` below has no
 * default, and StudioOrdersTest renders each reason's page.
 *
 * The words are for Cornelia. They say "the payment provider" and "the
 * provider's dashboard", never a provider's name for anything; what only
 * the person who looks after the site can put right says so. The steps
 * follow where the order stands now, so that they stay true after the
 * site has moved it on (a mismatched payment that was refunded closes by
 * itself, App\Shop\Checkout\ApplyPayment).
 *
 * How each reason reaches an end:
 *
 * | Reason                         | Where the order stands             | How it ends                                                                 |
 * | ------------------------------ | ---------------------------------- | --------------------------------------------------------------------------- |
 * | Amount, currency, wrong order, | Waiting, its pieces on hold        | No money taken: closes when its payment page runs out. Money taken: she     |
 * | paid but page not finished     |                                    | refunds all of it at the provider; the site sees that and closes the order   |
 * | Page finished, money not taken | Waiting, its pieces on hold        | The money arrives: paid. Otherwise nothing closes it yet (see the report)   |
 * | Paid after closed              | Not completed already              | She refunds at the provider. Nothing on the site to release                  |
 * | Could not be checked           | Waiting, its pieces on hold        | The provider answers: paid or closed. Never offered: "End this order"       |
 * | Withdrawn quote was paid       | Paid                               | She makes and sends it, or refunds it at the provider                       |
 * | Something did not add up       | As it was                          | She compares with the provider and puts right what differs there            |
 * | Message could not be applied   | As it was, perhaps out of date     | "Check this payment again"; otherwise the person who looks after the site   |
 * | Page not known to the provider | Waiting, its pieces on hold        | The person who looks after the site puts the connection right               |
 * | Disputed                       | Paid                               | She answers at the provider; the outcome is noted when settling             |
 * | Refund failed after closing    | Not completed already              | She refunds again at the provider. Nothing on the site to release           |
 *
 * In every case the matter is closed on the site by "Mark as settled",
 * with a note of what was done (Order::resolveAttention()).
 */
final class AttentionGuide
{
    public const DASHBOARD = 'Sign in to the payment provider’s dashboard and find the payment for order :number.';

    public const SETTLE = 'When that is done, mark this as settled below, with a short note of what you did.';

    /** Reasons whose recorded note is written for the person who looks after the site, not for her. */
    private const TECHNICAL_NOTES = [AttentionReason::MessageNotApplied];

    /**
     * @return array{label: string, happened: string, siteDid: string, steps: list<string>, recorded: string|null}|null
     */
    public static function for(Order $order): ?array
    {
        $reason = $order->attention_reason;

        if ($reason === null) {
            return null;
        }

        $guide = self::words($reason, $order);

        return [
            'label' => $reason->label(),
            'happened' => $guide[0],
            'siteDid' => $guide[1],
            'steps' => array_map(fn (string $step): string => str_replace(':number', $order->number, $step), $guide[2]),
            'recorded' => in_array($reason, self::TECHNICAL_NOTES, true) ? null : $order->attention_note,
        ];
    }

    /** Whether what the site wrote down at the time belongs under "details for the person who looks after the site". */
    public static function noteIsTechnical(AttentionReason $reason): bool
    {
        return in_array($reason, self::TECHNICAL_NOTES, true);
    }

    /**
     * @return array{0: string, 1: string, 2: list<string>}
     */
    private static function words(AttentionReason $reason, Order $order): array
    {
        $waiting = $order->payment_state === PaymentState::Waiting;
        $closed = $order->payment_state === PaymentState::NotCompleted;

        return match ($reason) {
            AttentionReason::AmountMismatch => self::mismatch(
                'The payment provider’s record of this order’s payment does not match the order: the amount is different.', $waiting, $closed,
            ),
            AttentionReason::CurrencyMismatch => self::mismatch(
                'The payment provider’s record of this order’s payment does not match the order: it is in a different currency.', $waiting, $closed,
            ),
            AttentionReason::WrongOrder => self::mismatch(
                'The payment provider’s records name this order in a way that does not match what the site has: a payment or a refund seems to belong to a different order. The note below says exactly what.', $waiting, $closed,
            ),
            AttentionReason::PaymentIncomplete => [
                'The payment provider’s record of this order’s payment is not complete: either the buyer finished the payment page and the money has not been taken, or money was taken and the page was never finished. The note below says which.',
                $waiting
                    ? 'The site did not mark the order as paid. What was ordered is still on hold, so nobody else can buy it meanwhile.'
                    : self::movedOn($order),
                $waiting ? [
                    self::DASHBOARD,
                    'If the payment has gone through there, press “Check this payment again” on this page. The order then becomes paid.',
                    'If money was taken and you do not want to keep the order, refund all of it there, then press “Check this payment again”. The site closes the order when the provider confirms that everything was returned.',
                    'If the payment failed there and no money was taken, the site cannot close this order by itself yet. Tell the person who looks after the site; what was ordered stays on hold until then.',
                    self::SETTLE,
                ] : [self::SETTLE_NOW],
            ],
            AttentionReason::PaidAfterClosed => [
                'A payment arrived for this order after the order had been closed.',
                'The site did not mark the order as paid and is not keeping anything for this buyer: what they wanted may have been sold to someone else since.',
                [
                    self::DASHBOARD,
                    'Refund all of it there. This site will not show that refund, because the order was never paid here: the dashboard is where to check that it went through.',
                    'Write to the buyer to say the order did not go through and their money is on its way back. The dashboard shows their email address. If the piece is still for sale they can order it again.',
                    self::SETTLE,
                ],
            ],
            AttentionReason::HeldTooLong => [
                'The site could not reach the payment provider to ask whether this order was paid, for a long time after its payment page should have closed.',
                $waiting
                    ? 'The site is still keeping what was ordered on hold, because the order may have been paid. It keeps asking by itself.'
                    : self::movedOn($order),
                $waiting ? [
                    'Press “Check this payment again” on this page. If the provider answers now, the order becomes paid or closes, and there is nothing more to do.',
                    'If it still cannot be reached, look in the payment provider’s dashboard to see whether order :number was paid.',
                    'If this goes on for more than a day, tell the person who looks after the site: the connection to the payment provider may need putting right.',
                    'If this page offers “End this order”, no payment page was ever shown to the buyer, and you can end the order there.',
                    self::SETTLE,
                ] : [self::SETTLE_NOW],
            ],
            AttentionReason::QuoteWithdrawn => [
                'This order was made from a quote, and the buyer paid it at the moment the quote was being withdrawn or replaced, before the site could close the payment page.',
                'The money was taken, so the site marked the order as paid, on the terms the buyer saw, and the quote shows as paid. Nothing else was changed. (A buyer who finishes paying just after a quote’s date has passed, on a payment page opened before it, is simply a paid order and is not brought here.)',
                [
                    'Decide whether to make and send the piece on the terms the buyer saw, or to refund the buyer.',
                    'To refund: '.lcfirst(self::DASHBOARD).' Refund it there. This page shows the refund once the provider confirms it.',
                    'Write to the buyer to say which it is.',
                    self::SETTLE,
                ],
            ],
            AttentionReason::Other => [
                'Something about this order’s payment did not add up. The note below says what.',
                'The site changed nothing else on the order.',
                [
                    self::DASHBOARD,
                    'Compare what it shows (the payment and any refunds) with this page. If a refund did not go through there, make it again there.',
                    'If you cannot tell what is wrong, tell the person who looks after the site.',
                    self::SETTLE,
                ],
            ],
            AttentionReason::MessageNotApplied => [
                'The payment provider sent the site a message about this order, and the site failed to take it in, several times.',
                'The site keeps trying, less and less often. Until it succeeds, this page may be out of date: for example, paid at the provider and still waiting here.',
                [
                    'Press “Check this payment again” on this page. It asks the provider directly, which usually brings the order up to date.',
                    'Then compare this page with the payment for order :number in the payment provider’s dashboard.',
                    'If they still differ, tell the person who looks after the site. The details at the bottom of this page are for them.',
                    self::SETTLE,
                ],
            ],
            AttentionReason::PageNotFound => [
                'The payment provider says it has no record of this order’s payment page, although the site recorded one.',
                $waiting
                    ? 'The site did not mark the order as paid. What was ordered is still on hold.'
                    : 'The site changed nothing on the order.',
                [
                    'This cannot be put right from the studio. It usually means the site is connected to a different payment account than when the order was placed.',
                    'Tell the person who looks after the site. The details at the bottom of this page are for them.',
                    'When the connection is right again, press “Check this payment again” on this page.',
                    self::SETTLE,
                ],
            ],
            AttentionReason::RefundNotGivenBack => [
                'This order was paid an amount that did not match it, the payment was refunded at the payment provider, and the provider now says that refund did not go through after all.',
                'The site had closed the order when the provider said everything was returned, and what it held can be bought again. That stays as it is. The order was never marked as paid.',
                [
                    self::DASHBOARD,
                    'If it shows that the buyer’s money has not been returned, refund all of it there again.',
                    'Write to the buyer if they are waiting for their money. The dashboard shows their email address. The site does not have it, because the order was never paid here.',
                    self::SETTLE,
                ],
            ],
            AttentionReason::Disputed => [
                'The buyer’s bank disputes this order’s payment, or has already taken the money back.',
                'The site changed nothing on the order: what was sold stays sold.',
                [
                    'Sign in to the payment provider’s dashboard. It shows the dispute for order :number, what the bank asks for and by when.',
                    'Answer it there. Proof that the order was sent, such as a tracking number, helps.',
                    'If the order has not been sent yet, you may want to wait until the dispute is decided.',
                    'The site does not learn how a dispute ends. When it is decided, mark this as settled below, with a note of the outcome.',
                ],
            ],
        };
    }

    private const SETTLE_NOW = 'Nothing more is needed on the site. Mark this as settled below, with a short note of what you did.';

    /**
     * A payment that does not match the order: the same steps whichever
     * way it does not match.
     *
     * @return array{0: string, 1: string, 2: list<string>}
     */
    private static function mismatch(string $happened, bool $waiting, bool $closed): array
    {
        if ($waiting) {
            return [
                $happened,
                'The site did not mark the order as paid, and sent the buyer no email. What was ordered is still on hold, so nobody else can buy it meanwhile.',
                [
                    self::DASHBOARD,
                    'If money was taken, refund all of it there. The site cannot accept a payment that does not match the order.',
                    'Then press “Check this payment again” on this page. When the provider confirms that everything was returned, the site closes the order by itself and what was on hold can be bought again.',
                    'If no money was taken, there is nothing to refund: the order closes by itself when its payment page runs out.',
                    'If you want to explain to the buyer, the dashboard shows their email address. The site does not have it, because the order was never paid here.',
                    self::SETTLE,
                ],
            ];
        }

        if ($closed) {
            return [
                $happened,
                'The site did not mark the order as paid. Since then the order has been closed, and what it held can be bought again.',
                [
                    'If money was taken, check in the payment provider’s dashboard that the refund for order :number went through.',
                    self::SETTLE_NOW,
                ],
            ];
        }

        return [
            $happened,
            'The site changed nothing on the order.',
            [
                self::DASHBOARD,
                'Compare what it shows (the payment and any refunds) with this page, and put right there whatever belongs to a different order.',
                'If you cannot tell what is wrong, tell the person who looks after the site.',
                self::SETTLE,
            ],
        ];
    }

    /** What the site did, for an order that has moved on since the reason was raised. */
    private static function movedOn(Order $order): string
    {
        return $order->payment_state === PaymentState::NotCompleted
            ? 'Since then the order has been closed without a payment, and what it held can be bought again.'
            : 'Since then the payment came through, and the order is paid.';
    }
}
