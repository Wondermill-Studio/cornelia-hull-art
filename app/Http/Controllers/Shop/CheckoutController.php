<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Security\Allowance;
use App\Shop\Cart\Cart;
use App\Shop\Cart\CartContents;
use App\Shop\Cart\CartReader;
use App\Shop\Cart\CartWords;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\CheckoutStart;
use App\Shop\Checkout\CheckoutSubmission;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\StartCheckout;
use App\Shop\Checkout\StartStatus;
use App\Support\SiteSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Check out" on the cart page (plan section 5, "Starting").
 *
 * The press carries the submission name the cart page was given, and what
 * that page showed: the price of each line and the shipping. Those
 * amounts are never used as prices. They are handed to StartCheckout,
 * which reads everything again under locks and compares, so that a buyer
 * is never charged an amount other than the one she saw: if anything
 * differs she is taken back to her cart and told exactly what.
 *
 * Every answer StartCheckout can give has one outcome here (answer()).
 *
 * How often: a press that would write a new order is counted, by the
 * hour, for the visitor and for her network address
 * (`shop.starts`). A press that only goes back to an order that exists is
 * not counted, so a buyer can always get back to her payment page.
 */
final class CheckoutController extends Controller
{
    public function start(Request $request, Cart $cart, CartReader $reader, StartCheckout $checkout, SiteSettings $settings): Response
    {
        $pending = $cart->pending();

        // With the shop off there is nothing to start. Only an order that
        // already exists is honoured, below.
        if ($pending === null && ! $settings->shopEnabled()) {
            throw new NotFoundHttpException;
        }

        $key = $cart->submissionKey();
        $sent = $request->input('submission');

        // A press from a page that is no longer this cart's form: one
        // left open while the cart changed or its order ended.
        if (! is_string($sent) || ! Str::isUuid($sent) || ! hash_equals($key, Str::lower($sent))) {
            return $this->toCart($settings, [CartWords::CART_CHANGED]);
        }

        // The same cart again, with its order waiting: go on with that
        // order, whatever has changed in the shop since (an order that
        // has started is honoured).
        if ($pending !== null && $pending['same']) {
            return $this->answer($checkout->advance($pending['order']), $cart, null);
        }

        if (! $settings->shopEnabled()) {
            throw new NotFoundHttpException;
        }

        if ($cart->isEmpty()) {
            return CartController::backToCart([CartWords::EMPTY_CART]);
        }

        $contents = $reader->read($cart->lines(), $pending['order'] ?? null, false);

        if ($contents->blocked) {
            return CartController::backToCart([CartController::BLOCKED]);
        }

        $lines = $this->lines($request, $cart, $contents);
        $shipping = self::amount($request->input('shown.shipping'));

        if ($lines === null || $shipping === null) {
            return CartController::backToCart([CartWords::CART_CHANGED]);
        }

        try {
            $submission = new CheckoutSubmission($key, $lines, shownShippingCents: $shipping, source: $cart->visitor(), address: $request->ip());
        } catch (InvalidArgumentException) {
            return CartController::backToCart([CartWords::CART_CHANGED]);
        }

        if (! Order::query()->where('submission_key', $submission->key)->exists() && ! $this->mayStart($request, $cart)) {
            return CartController::backToCart([CartWords::TOO_MANY_TRIES]);
        }

        return $this->answer($checkout->start($submission), $cart, $contents);
    }

    /**
     * The one outcome of each answer.
     */
    private function answer(CheckoutStart $start, Cart $cart, ?CartContents $contents): Response
    {
        if ($start->order !== null && $start->status !== StartStatus::NotCompleted) {
            $cart->startedCheckout($start->order);
        }

        return match ($start->status) {
            // To the payment page, which is on another site: a whole
            // new page load, not a visit inside this one.
            StartStatus::PayAt => Inertia::location((string) $start->payAt),
            StartStatus::Changed => CartController::backToCart($this->explain($start, $cart, $contents)),
            // The same submission name stays, so the next press finds
            // the same order and asks for the same payment page.
            StartStatus::TryAgain => CartController::backToCart([CartWords::TRY_AGAIN], retry: true),
            StartStatus::NotCompleted => $this->notCompleted($cart),
            StartStatus::SeeOrder => $start->order !== null
                ? redirect(CartController::orderHref($start->order->public_token))
                : CartController::backToCart([CartWords::TRY_AGAIN], retry: true),
            StartStatus::TooManyUnpaid => CartController::backToCart([CartWords::TOO_MANY_UNPAID]),
            StartStatus::CannotTakePayment => CartController::backToCart([CartWords::CANNOT_TAKE_PAYMENT]),
        };
    }

    /** That order will not be paid: the cart stays, and its next press is a new form. */
    private function notCompleted(Cart $cart): RedirectResponse
    {
        $cart->newSubmission();

        return CartController::backToCart([CartWords::NOT_COMPLETED]);
    }

    /**
     * Each change, as a sentence that names the line when its name may be said.
     *
     * @return list<string>
     */
    private function explain(CheckoutStart $start, Cart $cart, ?CartContents $contents): array
    {
        $refs = array_map(fn ($line): string => $line->ref, $cart->lines());
        $sentences = [];

        foreach ($start->changes as $change) {
            $ref = $change->line !== null ? ($refs[$change->line] ?? null) : null;
            $sentences[] = CartWords::explain($change, $ref !== null ? ($contents?->names[$ref] ?? null) : null);

            if ($change->kind === ChangeKind::ShopClosed) {
                break;
            }
        }

        return $sentences === [] ? [CartWords::CART_CHANGED] : $sentences;
    }

    /**
     * What to ask for, in the cart's order, each with the price this
     * page showed for it. Null when the page did not show every line: it
     * was not this cart's page.
     *
     * @return list<LineRequest>|null
     */
    private function lines(Request $request, Cart $cart, CartContents $contents): ?array
    {
        $shown = $request->input('shown.lines');
        $lines = [];

        foreach ($cart->lines() as $line) {
            $ask = $contents->requests[$line->ref] ?? null;
            $cents = self::amount(is_array($shown) ? ($shown[$line->ref] ?? null) : null);

            if ($ask === null || $cents === null) {
                return null;
            }

            $lines[] = match (true) {
                $ask->artworkId !== null => LineRequest::original($ask->artworkId, $cents),
                $ask->fromSeries => LineRequest::fromSeries((int) $ask->seriesId, $ask->seriesStyleId, $ask->quantity, $cents, $ask->customerNote),
                default => LineRequest::print((int) $ask->printOptionId, $ask->quantity, $cents),
            };
        }

        return $lines;
    }

    /** A whole number of cents as the page sent it back, or null. */
    private static function amount(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/\A\d{1,9}\z/', $value) === 1) {
            return (int) $value;
        }

        return is_int($value) && $value >= 0 && $value <= 999_999_999 ? $value : null;
    }

    /** Counts this press against the hour's allowances; false when one is used up. */
    private function mayStart(Request $request, Cart $cart): bool
    {
        // The visitor's first: a press her own allowance refuses is not
        // counted against everyone else at her address.
        if (Allowance::take('shop-starts:visitor:'.hash_hmac('sha256', $cart->visitor(), (string) config('app.key')), 3600) > (int) config('shop.starts.per_visitor_per_hour')) {
            return false;
        }

        return Allowance::take('shop-starts:address:'.hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')), 3600) <= (int) config('shop.starts.per_address_per_hour');
    }

    /**
     * @param  list<string>  $notices
     */
    private function toCart(SiteSettings $settings, array $notices): RedirectResponse
    {
        if (! $settings->shopEnabled()) {
            throw new NotFoundHttpException;
        }

        return CartController::backToCart($notices);
    }
}
