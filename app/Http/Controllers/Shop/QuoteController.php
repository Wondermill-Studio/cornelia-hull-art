<?php

namespace App\Http\Controllers\Shop;

use App\Enums\ActivityAction;
use App\Enums\OrderOrigin;
use App\Enums\PaymentState;
use App\Enums\QuoteState;
use App\Enums\RequestKind;
use App\Http\Controllers\Controller;
use App\Models\ActivityLogEntry;
use App\Models\Order;
use App\Models\Quote;
use App\Notifications\Shop\Requests\QuoteInvitation;
use App\Payments\Gateways;
use App\Payments\TaxStrategy;
use App\Security\LinkToken;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\CheckoutStart;
use App\Shop\Checkout\CheckoutSubmission;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\Closing;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\StartCheckout;
use App\Shop\Checkout\StartStatus;
use App\Shop\Money;
use App\Shop\PolicyPages;
use App\Shop\Requests\Quotes;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\Views\LinkView;
use App\Support\ActivityRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * A quote's invitation to pay, at `/quote/{token}` (plan section 9, step
 * 4). The token is the long random secret from the invitation email, kept
 * in the database only as a hash. Whoever holds the address can see the
 * quote and pay it, as the email says; there is no account.
 *
 * **What it shows** is the quote's own copy: the title, what Cornelia
 * will make, the price, the shipping, the total, her notes, the last day
 * to pay. Nothing is read from the series or the request as they are
 * now, so nothing edited later reaches a buyer who was sent this.
 *
 * **What it says when it cannot be paid:**
 *
 * - withdrawn, replaced or being withdrawn: "This quote is no longer
 *   open", and nothing else. Not why, not what it said, and no way to a
 *   newer quote: a newer quote's own email carries its own link;
 * - past its date: that it ran out, and to ask Cornelia for a new one;
 * - paid: the way to the order's page;
 * - a payment started and not finished: the way back to the payment page
 *   and "Cancel this order", as on an order's page (D-186).
 *
 * **"Pay for this"** starts an ordinary checkout for exactly this quote
 * (App\Shop\Checkout\StartCheckout): one line and the shipping, given as
 * the quote has them. The quote's row is locked while the order is
 * written, and the database allows one order per quote that is paid or
 * may still be paid, so a second press, a second tab or a second person
 * with the link is taken to the same order and never to a second one.
 *
 * The page's rules are the order page's (OrderController): "not found"
 * for a wrong address, compared in constant time; never indexed, never
 * cached, its address never passed on or remembered.
 */
final class QuoteController extends Controller
{
    /** Session key: what the page says once, after a press that could not go on. */
    public const NOTICE = 'shop.quote-notice';

    public const TRY_AGAIN = 'The payment page could not be opened just now. Nothing was charged. Please try again in a moment.';

    public const CANNOT_PAY = 'Paying on the website is not possible at the moment. Nothing was charged. Please reply to Cornelia’s email and she will help.';

    public const NOT_COMPLETED = 'That payment was not completed, and nothing was charged. You can start again below.';

    public const CANCELLED = 'You cancelled that payment. Nothing was charged. The quote is still open until its date.';

    public function show(Request $request, string $token, PublicPage $page, PublicCatalog $catalog, PolicyPages $policies, Quotes $quotes, Gateways $gateways): Response
    {
        $quote = self::find($token);
        $quote->noteOpened();

        $order = self::liveOrder($quote);
        $state = self::state($quote, $order);
        $shown = in_array($state, ['open', 'paying', 'paid'], true);
        $href = fn (string $name): string => route($name, ['token' => $token], absolute: false);

        try {
            $taxAtPayment = $gateways->taxStrategy() === TaxStrategy::Gateway;
        } catch (Throwable) {
            $taxAtPayment = false;
        }

        $response = $page->render('site/quote', 'Your quote', null, [
            'state' => $state,
            // Only while it can be paid, is being paid or was paid.
            'quote' => $shown ? array_filter([
                'title' => $quote->title,
                'kind' => QuoteInvitation::kind($quote),
                'description' => $quote->description,
                'leadTime' => $quote->lead_time,
                'conditions' => $quote->conditions,
                'price' => Money::cents($quote->price_cents)->formatExact(),
                'shipping' => Money::cents($quote->shipping_cents)->formatExact(),
                // Tax: what the order was charged once it is paid; before
                // that, only that the payment page will show it, when the
                // payment provider works it out.
                'tax' => $state === 'paid' && $order !== null && $order->tax_cents > 0 ? Money::cents($order->tax_cents)->formatExact() : null,
                'taxAtPayment' => $state !== 'paid' && $taxAtPayment ? true : null,
                'total' => Money::cents($state === 'paid' && $order !== null ? $order->total_cents : $quote->totalCents())->formatExact(),
                'payUntil' => $quote->lastDay()->format('F j, Y'),
            ], fn (mixed $value): bool => $value !== null) : null,
            'ranOutOn' => $state === 'ran-out' ? $quote->lastDay()->format('F j, Y') : null,
            'payHref' => in_array($state, ['open', 'paying'], true) ? $href('quote.pay') : null,
            'cancelHref' => $state === 'paying' ? $href('quote.cancel') : null,
            // With the shop off, or no way to take payment: shown, not payable.
            'canPay' => $state === 'paying' || ($state === 'open' && $quotes->canBePaid()),
            'orderHref' => $state === 'paid' && $order !== null ? route('order.show', ['token' => $order->public_token], absolute: false) : null,
            'notice' => is_string($notice = $request->session()->get(self::NOTICE)) ? $notice : null,
            'contactHref' => $catalog->page('contact') !== null ? route('contact', absolute: false) : null,
            'galleryHref' => route('gallery', absolute: false),
            'policies' => $shown ? array_map(fn (LinkView $link): array => $link->toArray(), $policies->links()) : [],
        ])->toResponse($request);

        return self::guarded($response);
    }

    /**
     * "Pay for this", and "Go to the payment page" for a payment already
     * started. How often is the route's to limit.
     */
    public function pay(string $token, StartCheckout $checkout, Quotes $quotes): Response
    {
        $quote = self::find($token);
        $back = fn (?string $notice = null): Response => self::guarded(
            redirect(route('quote.show', ['token' => $token], absolute: false), 303)->with(self::NOTICE, $notice)
        );

        // An order that is paid or may still be paid: go on from wherever
        // it is. But once the quote is no longer "sent" (it is being
        // withdrawn or replaced), the payment provider is not asked for a
        // new payment page on its account: a page that is already open is
        // still hers to finish (the provider is being asked to close it,
        // and if she pays first the payment stands, D-197); a checkout
        // that never got a page gets none now.
        if (($order = self::liveOrder($quote)) !== null) {
            if ($quote->state === QuoteState::Sent || $order->payment_state->wasPaid()) {
                return $this->answer($checkout->advance($order), $back);
            }

            $start = $checkout->advance($order, mayOpen: false);

            return $start->status === StartStatus::PayAt ? $this->answer($start, $back) : $back();
        }

        // Not open: the page says which way. No order is written for a
        // quote that is over, whoever asks.
        if (! $quote->isOpen()) {
            return $back();
        }

        if (! $quotes->canBePaid()) {
            return $back(self::CANNOT_PAY);
        }

        $request = $quote->request;
        $commission = $request->kind === RequestKind::Commission;

        // Everything from the quote's own copy. The request only says
        // which series the line belongs to, for the studio to find its
        // way back, and where the confirmation goes.
        $line = LineRequest::madeToOrder(
            title: $quote->title,
            unitPriceCents: $quote->price_cents,
            description: QuoteInvitation::kind($quote),
            options: array_filter([
                'kind' => $commission ? 'commission' : 'series',
                'style' => is_string($quote->options['style'] ?? null) ? $quote->options['style'] : null,
                'lead_time' => $quote->lead_time,
                'agreed' => $quote->description,
                'conditions' => $quote->conditions,
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
            seriesId: $commission ? null : $request->series_id,
            seriesStyleId: $commission ? null : $request->series_style_id,
        );

        $email = $request->routeNotificationForMail() !== null ? $request->email : null;

        return $this->answer($checkout->start(new CheckoutSubmission(
            (string) Str::uuid(),
            [$line],
            origin: OrderOrigin::Quote,
            quoteId: $quote->id,
            customerEmail: $email,
            shippingCents: $quote->shipping_cents,
        )), $back);
    }

    /**
     * "Cancel this payment": the buyer gives up the order she started
     * from this quote and has not paid. Closed at the payment provider
     * first, as everywhere (App\Shop\Checkout\CloseCheckout::cancel());
     * the quote stays open until its date, and can be paid again.
     */
    public function cancel(string $token, CloseCheckout $close): Response
    {
        $quote = self::find($token);
        $order = self::liveOrder($quote);
        $back = fn (?string $notice = null): Response => self::guarded(
            redirect(route('quote.show', ['token' => $token], absolute: false), 303)->with(self::NOTICE, $notice)
        );

        if ($order === null || $order->payment_state !== PaymentState::Waiting || $order->needsAttention()) {
            return $back();
        }

        $closing = $close->cancel($order, null);

        if ($closing === Closing::Closed) {
            ActivityLogEntry::query()->create([
                'user_id' => null,
                'action' => ActivityAction::OrderCancelled,
                'subject_type' => class_basename($order),
                'subject_id' => $order->id,
                'summary' => ActivityRecorder::tidy('Order '.$order->number.': cancelled by its buyer before it was paid'),
            ]);

            return $back(self::CANCELLED);
        }

        return $back(match ($closing) {
            Closing::Kept => OrderController::KEPT,
            Closing::Paid => OrderController::PAID_MEANWHILE,
            default => null,
        });
    }

    /**
     * Which of the page's states the quote is in.
     */
    public static function state(Quote $quote, ?Order $order): string
    {
        return match (true) {
            $quote->state === QuoteState::Paid || ($order !== null && $order->payment_state->wasPaid()) => 'paid',
            // Withdrawn, replaced, or being withdrawn: no more is said.
            in_array($quote->state, [QuoteState::Withdrawn, QuoteState::Replaced, QuoteState::BeingWithdrawn], true) => 'closed',
            // A payment she started, also one started just before the date passed.
            $order !== null && $order->payment_state === PaymentState::Waiting && ! $order->needsAttention() => 'paying',
            $quote->isOpen() => 'open',
            default => 'ran-out',
        };
    }

    /**
     * @param  callable(?string): Response  $back
     */
    private function answer(CheckoutStart $start, callable $back): Response
    {
        return match ($start->status) {
            // To the payment page, on another site: a whole new page load.
            StartStatus::PayAt => Inertia::location((string) $start->payAt),
            StartStatus::SeeOrder => $start->order !== null
                ? self::guarded(redirect(route('order.show', ['token' => $start->order->public_token], absolute: false), 303))
                : $back(self::TRY_AGAIN),
            StartStatus::TryAgain => $back(self::TRY_AGAIN),
            StartStatus::NotCompleted => $back(self::NOT_COMPLETED),
            StartStatus::CannotTakePayment, StartStatus::TooManyUnpaid => $back(self::CANNOT_PAY),
            // The quote stopped being open, or the shop was turned off,
            // at this moment: the page says which.
            StartStatus::Changed => $back(collect($start->changes)->contains(fn ($change): bool => $change->kind === ChangeKind::ShopClosed) ? self::CANNOT_PAY : null),
        };
    }

    /** The order made from the quote that is paid or may still be paid: at most one. */
    private static function liveOrder(Quote $quote): ?Order
    {
        return Order::query()->where('quote_id', $quote->id)
            ->where('payment_state', '!=', PaymentState::NotCompleted)->first();
    }

    private static function find(string $token): Quote
    {
        $quote = Quote::findByToken($token);

        // Found by the hash's index; the hashes compared again in constant time.
        if ($quote === null || ! hash_equals($quote->token_hash, LinkToken::hash($token))) {
            throw new NotFoundHttpException;
        }

        return $quote;
    }

    private static function guarded(Response $response): Response
    {
        foreach (OrderController::HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
