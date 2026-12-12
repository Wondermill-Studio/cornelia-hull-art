<?php

namespace App\Http\Controllers\Shop;

use App\Enums\ActivityAction;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\SendingState;
use App\Http\Controllers\Controller;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shipment;
use App\Shop\Cart\Cart;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\Closing;
use App\Shop\Checkout\Reconcile;
use App\Shop\Checkout\StartCheckout;
use App\Shop\Checkout\StartStatus;
use App\Shop\Money;
use App\Shop\Orders\OrderEmails;
use App\Shop\PolicyPages;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use App\Site\Views\LinkView;
use App\Support\ActivityRecorder;
use App\Support\SiteSettings;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The buyer's own page for her order, at an address that cannot be
 * guessed (plan sections 5 and 11, docs/adding-pages.md). Whoever holds
 * the address is taken to be the buyer: there is no account. So:
 *
 * - a wrong address is the site's plain "not found", the same answer as
 *   for any address that does not exist, and the comparison takes the
 *   same time whatever was sent;
 * - the page is never listed by a search engine (a header and a tag say
 *   so, and it is in no sitemap), never kept by a cache, and its address
 *   is not passed on to another site as the page a link was followed
 *   from, nor remembered by the session as "the page before";
 * - it shows what the buyer herself typed at the payment page: her name
 *   and the address the order is sent to, and the email address her
 *   confirmation goes to. Nothing of the payment, nothing the studio
 *   wrote, nothing of why an order needs attention.
 *
 * The page never decides that an order is paid. "Paid" is only what the
 * shop has recorded from the gateway's word. While that word has not
 * come, the page says payment is being confirmed and asks the shop to
 * check (check(): App\Shop\Checkout\Reconcile::checkNow(), which itself
 * limits how often one order is checked).
 *
 * It works whether the shop is on or off: an order that exists is
 * honoured.
 */
final class OrderController extends Controller
{
    public const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
    ];

    /** Session key: what the page says once, after "Cancel this order". */
    public const NOTICE = 'shop.order-notice';

    public const KEPT = 'The payment page could not be closed just now, so your order is not cancelled and what you chose is still being kept for you. Please try again in a moment.';

    public const PAID_MEANWHILE = 'This order had already been paid, so it was not cancelled.';

    public const CANCELLED_IN_CART = 'You cancelled that order. Nothing was charged, and your cart is as you left it.';

    public function show(Request $request, string $token, Cart $cart, PublicPage $page, PublicCatalog $catalog, PublicPresenter $presenter, PolicyPages $policies, SiteSettings $settings): Response
    {
        $order = self::find($token);
        $order->load(['items', 'shipments']);

        // Her cart, if this order came from it, is emptied once it is paid.
        $cart->settle();

        $state = self::state($order);
        $paid = $order->payment_state->wasPaid();
        $pieces = $this->piecesOnSite($order, $catalog);
        $quote = $order->quote_id !== null ? $order->quote : null;

        $response = $page->render('site/order', 'Your order', null, [
            'order' => array_filter([
                'number' => $order->number,
                'state' => $state,
                'placed' => $order->created_at?->format('F j, Y'),
                'lines' => array_values($order->items->map(function (OrderItem $item) use ($pieces, $presenter): array {
                    $piece = $item->artwork_id !== null ? ($pieces[$item->artwork_id] ?? null) : null;

                    return array_filter([
                        'title' => $item->title,
                        'detail' => self::detail($item),
                        'quantity' => $item->quantity,
                        'unitPrice' => Money::cents($item->unit_price_cents)->formatExact(),
                        'total' => Money::cents($item->unit_price_cents)->times($item->quantity)->formatExact(),
                        'note' => $item->customer_note,
                        // Made to order: made for her first, then sent.
                        'toMake' => $item->isMadeToOrder() ? true : null,
                        'leadTime' => $item->leadTime(),
                        // Paid from a quote: what Cornelia agreed to make.
                        'agreed' => $item->agreed(),
                        'declined' => $item->declined_at !== null ? true : null,
                        // Only of a piece that is on the site today.
                        'href' => $piece?->slug !== null ? PublicPresenter::pieceHref($piece->slug) : null,
                        'image' => $piece !== null ? $presenter->cover($piece)?->decorative()->toArray() : null,
                    ], fn (mixed $value): bool => $value !== null);
                })->all()),
                'totals' => array_filter([
                    'subtotal' => Money::cents($order->subtotal_cents)->formatExact(),
                    'shipping' => Money::cents($order->shipping_cents)->formatExact(),
                    'tax' => $order->tax_cents > 0 ? Money::cents($order->tax_cents)->formatExact() : null,
                    'total' => Money::cents($order->total_cents)->formatExact(),
                    'refunded' => $paid && ($refunded = $order->refundedCents()) > 0 ? Money::cents($refunded)->formatExact() : null,
                ], fn (mixed $value): bool => $value !== null),
                // What she typed at the payment page, as she typed it.
                'sendTo' => $paid ? self::sendTo($order) : null,
                'email' => $paid ? $order->email : null,
                // Said only when the site recorded handing the buyer's
                // confirmation to the mail queue (App\Shop\Orders\OrderEmails):
                // not while it waits, and not when it was held back,
                // withheld on a test site, given up, or had no address.
                'confirmationSent' => $paid && $order->email !== null && $order->emails()
                    ->where('kind', 'confirmed')->where('recipient', OrderEmails::BUYER)->where('outcome', OrderEmails::SENT)->exists() ? true : null,
                'shipments' => $paid ? array_values($order->shipments
                    ->filter(fn (Shipment $shipment): bool => $shipment->sent_at !== null)
                    ->map(fn (Shipment $shipment): array => array_filter([
                        'carrier' => $shipment->carrier,
                        'tracking' => $shipment->tracking_number,
                        'sent' => $shipment->sent_at?->format('F j, Y'),
                    ], fn (mixed $value): bool => $value !== null && $value !== ''))
                    ->all()) : null,
            ], fn (mixed $value): bool => $value !== null),
            // While payment is being confirmed: where the page asks the
            // shop to look again, and, while the payment page is still
            // open, the way back to it.
            'checkHref' => $state === 'confirming' ? route('order.check', ['token' => $order->public_token], absolute: false) : null,
            'payHref' => $state === 'confirming' && self::hasOpenPage($order) ? route('order.pay', ['token' => $order->public_token], absolute: false) : null,
            // While it waits unpaid, she may give it up herself.
            'cancelHref' => $state === 'confirming' ? route('order.cancel', ['token' => $order->public_token], absolute: false) : null,
            // Said once, after "Cancel this order" could not do it.
            'notice' => is_string($notice = $request->session()->get(self::NOTICE)) ? $notice : null,
            // An order begun from a quote never had a cart: its page says
            // where the quote stands instead. The quote's own address is
            // not kept anywhere (Quote), so it cannot be given here.
            'cartHref' => $order->quote_id === null && $settings->shopEnabled() ? route('cart', absolute: false) : null,
            'quote' => $order->quote_id !== null ? [
                // While it can still be paid: its last day.
                'openUntil' => $quote !== null && $quote->isOpen() ? $quote->lastDay()->format('F j, Y') : null,
            ] : null,
            'galleryHref' => route('gallery', absolute: false),
            'contactHref' => $catalog->page('contact') !== null ? route('contact', absolute: false) : null,
            'policies' => array_map(fn (LinkView $link): array => $link->toArray(), $policies->links()),
        ])->toResponse($request);

        return self::guarded($response);
    }

    /**
     * The page asks the shop to check the order with the gateway, then
     * shows the order again. How often is Reconcile::checkNow()'s to
     * limit; beyond that it answers with the order as the site has it.
     */
    public function check(string $token, Reconcile $reconcile): Response
    {
        $order = self::find($token);
        $reconcile->checkNow($order);

        return self::guarded(redirect(route('order.show', ['token' => $order->public_token], absolute: false), 303));
    }

    /** Back to the payment page of an order that still waits and whose page is open. */
    public function pay(string $token, StartCheckout $checkout): Response
    {
        $order = self::find($token);
        $start = $order->payment_state === PaymentState::Waiting ? $checkout->advance($order) : null;

        if ($start !== null && $start->status === StartStatus::PayAt && $start->payAt !== null) {
            return Inertia::location($start->payAt);
        }

        return self::guarded(redirect(route('order.show', ['token' => $order->public_token], absolute: false), 303));
    }

    /**
     * "Cancel this order": the buyer gives up an order she has not paid
     * for, from her order's page or from her cart. The payment page is
     * closed at the provider first; only when the provider confirms it is
     * the order cancelled and what it held let go
     * (App\Shop\Checkout\CloseCheckout::cancel()). If the page cannot be
     * closed just now, everything is kept and she is told so. If it turns
     * out to be paid, the payment stands and her page shows it.
     *
     * Whoever holds the page's address is taken to be the buyer, as
     * everywhere on this page. The route limits how often it can be
     * pressed.
     */
    public function cancel(Request $request, string $token, CloseCheckout $close, Cart $cart): Response
    {
        $order = self::find($token);
        $fromCart = $request->input('from') === 'cart';
        $back = fn (?string $notice): Response => $fromCart
            ? self::guarded(CartController::backToCart($notice !== null ? [$notice] : []))
            : self::guarded(redirect(route('order.show', ['token' => $order->public_token], absolute: false), 303)->with(self::NOTICE, $notice));

        // Only an order that still waits can be cancelled; anything else
        // is shown as it stands.
        if ($order->payment_state !== PaymentState::Waiting || $order->needsAttention()) {
            return $back(null);
        }

        $closing = $close->cancel($order, null);

        if ($closing === Closing::Closed) {
            // Not by anyone in the studio, whoever happens to be signed in
            // on this browser.
            ActivityLogEntry::query()->create([
                'user_id' => null,
                'action' => ActivityAction::OrderCancelled,
                'subject_type' => class_basename($order),
                'subject_id' => $order->id,
                'summary' => ActivityRecorder::tidy('Order '.$order->number.': cancelled by its buyer before it was paid'),
            ]);

            // Her cart stays as it is; its next "Check out" is a new order.
            // And she is not told a second time, in the cart's own words,
            // that the payment was not completed.
            $cart->settle();
            $cart->lapsed();

            return $back($fromCart ? self::CANCELLED_IN_CART : null);
        }

        return $back(match ($closing) {
            Closing::Kept => self::KEPT,
            Closing::Paid => self::PAID_MEANWHILE,
            default => null,
        });
    }

    /**
     * Which of the page's states the order is in. Trouble first: an order
     * the studio has to look at says only that; then what ended it; then
     * how far it has come.
     */
    public static function state(Order $order): string
    {
        return match (true) {
            $order->needsAttention() => 'attention',
            $order->isCancelled() => 'cancelled',
            $order->payment_state === PaymentState::Refunded => 'refunded',
            $order->payment_state === PaymentState::NotCompleted => 'not-completed',
            $order->payment_state === PaymentState::Waiting => 'confirming',
            $order->sendingState() === SendingState::Sent => 'sent',
            default => 'paid',
        };
    }

    private static function find(string $token): Order
    {
        $order = Order::findByToken($token);

        // Found by the database's index; compared again in constant time.
        if ($order === null || ! hash_equals($order->public_token, $token)) {
            throw new NotFoundHttpException;
        }

        return $order;
    }

    private static function guarded(Response $response): Response
    {
        foreach (self::HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    private static function hasOpenPage(Order $order): bool
    {
        return Checkout::query()->where('order_id', $order->id)
            ->where('state', CheckoutState::Open)->whereNotNull('page_url')
            ->where('closes_at', '>', now())->exists();
    }

    private static function detail(OrderItem $item): string
    {
        return $item->kindInWords();
    }

    /**
     * @return array{name: string|null, lines: list<string>}|null
     */
    private static function sendTo(Order $order): ?array
    {
        $place = trim(implode(' ', array_filter([
            trim(implode(', ', array_filter([$order->shipping_city, $order->shipping_state]))),
            $order->shipping_postal_code,
        ])));
        // The country by its name, as the order's emails have it.
        $country = $order->shipping_country === 'US' ? 'United States' : $order->shipping_country;
        $lines = array_values(array_filter([$order->shipping_line1, $order->shipping_line2, $place !== '' ? $place : null, $country]));

        return $lines === [] && $order->shipping_name === null ? null : ['name' => $order->shipping_name ?? $order->name, 'lines' => $lines];
    }

    /**
     * The pieces of the order's lines that are on the site today, by
     * their numbers: only those are linked and pictured.
     *
     * @return array<int, Artwork>
     */
    private function piecesOnSite(Order $order, PublicCatalog $catalog): array
    {
        $ids = array_values(array_unique(array_filter($order->items->pluck('artwork_id')->all())));

        if ($ids === []) {
            return [];
        }

        $pieces = $catalog->withCardData($catalog->pieces())->whereKey($ids)->get();
        PublicCatalog::linkPhotosToPieces($pieces);

        return $pieces->keyBy('id')->all();
    }
}
