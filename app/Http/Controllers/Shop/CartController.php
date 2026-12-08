<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\PrintOption;
use App\Shop\Cart\Cart;
use App\Shop\Cart\CartLine;
use App\Shop\Cart\CartReader;
use App\Shop\Cart\CartWords;
use App\Shop\Money;
use App\Shop\PolicyPages;
use App\Shop\PrintStock;
use App\Site\PublicCatalog;
use App\Site\PublicPage;
use App\Site\PublicPresenter;
use App\Site\Views\CartLineView;
use App\Site\Views\LinkView;
use App\Support\SiteSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The cart (plan section 4, docs/adding-pages.md): its page, and the
 * ordinary form posts that put something in it, change how many, and
 * take something out.
 *
 * With the shop off none of this exists: every address here answers the
 * site's "not found", exactly as it did before there was a shop.
 *
 * A visitor never names a record by its number, and never names a price.
 * She says which piece by its public address and which print by the size
 * written on the piece's page; a line of her cart by the made-up name the
 * cart page gave it. Everything is looked up again through the
 * publication boundary, so nothing can be put in a cart that the site
 * does not offer at that moment.
 */
final class CartController extends Controller
{
    /** Session key: sentences to show once on the cart page. */
    public const NOTICES = 'shop.notices';

    /** Session key: the last press could not open the payment page; the button says "Try again". */
    public const RETRY = 'shop.retry';

    /** Session key: what was just put in the cart, said once on the piece's page. */
    public const ADDED = 'shop.added';

    public const BLOCKED = 'Something in your cart cannot be ordered as it stands. It is marked below.';

    public function __construct(private readonly SiteSettings $settings) {}

    public function show(Request $request, Cart $cart, CartReader $reader, PolicyPages $policies, PublicPage $page): Response
    {
        $this->shopMustBeOn();

        // First, so that a cart whose order was paid is already empty.
        $pending = $cart->pending();
        $contents = $reader->read($cart->lines(), $pending['order'] ?? null, $pending['same'] ?? false);
        $notices = $request->session()->get(self::NOTICES, []);
        $notices = is_array($notices) ? array_values(array_filter($notices, is_string(...))) : [];

        // The order she started paying for closed unpaid while she was
        // away: said once, here, where her things still are.
        if ($cart->lapsed() && ! in_array(CartWords::NOT_COMPLETED, $notices, true)) {
            array_unshift($notices, CartWords::NOT_COMPLETED);
        }

        return $page->render('site/cart', 'Your cart', null, [
            'lines' => array_map(fn (CartLineView $line): array => $line->toArray(), $contents->lines),
            'totals' => $contents->isEmpty() ? null : [
                'subtotal' => Money::cents($contents->subtotalCents)->formatExact(),
                'shipping' => Money::cents($contents->shippingCents)->formatExact(),
                'total' => Money::cents($contents->totalCents())->formatExact(),
            ],
            // What "Check out" posts back, exactly as given: the form's
            // submission name, and what this page showed, which is only
            // ever compared with what is true when the button is pressed.
            'checkout' => $contents->isEmpty() ? null : [
                'href' => route('checkout.start', absolute: false),
                'form' => [
                    'submission' => $cart->submissionKey(),
                    'shown' => ['lines' => (object) $contents->unitCents, 'shipping' => $contents->shippingCents],
                ],
                'blocked' => $contents->blocked,
                'retry' => $request->session()->get(self::RETRY) === true,
            ],
            'notices' => $notices,
            // The order she started paying for and has not paid.
            'waiting' => $pending !== null ? [
                'href' => self::orderHref($pending['order']->public_token),
                'same' => $pending['same'],
                // "Cancel this order", from here.
                'cancelHref' => route('order.cancel', ['token' => $pending['order']->public_token], absolute: false),
            ] : null,
            'policies' => array_map(fn (LinkView $link): array => $link->toArray(), $policies->links()),
            'galleryHref' => route('gallery', absolute: false),
        ]);
    }

    /** Nothing is shown at /checkout: whoever lands there belongs at her cart. */
    public function instead(): RedirectResponse
    {
        $this->shopMustBeOn();

        return self::backToCart();
    }

    /**
     * "Add to cart" on a piece's page: the original, or one of its print
     * sizes with how many.
     */
    public function add(Request $request, Cart $cart, PublicCatalog $catalog): RedirectResponse
    {
        $this->shopMustBeOn();

        $slug = $request->input('piece');
        $piece = is_string($slug) && strlen($slug) <= 255 && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1 ? $catalog->piece($slug) : null;

        if ($piece === null) {
            throw new NotFoundHttpException;
        }

        $back = self::whereSheWas($request, PublicPresenter::pieceHref((string) $piece->slug));
        $refuse = fn (string $why): ValidationException => ValidationException::withMessages(['cart' => $why])->redirectTo($back);
        $label = $request->input('print');

        if ($label === null) {
            if (! $piece->canBeBought()) {
                throw $refuse('This piece cannot be added to a cart at the moment.');
            }

            if (! $cart->hasOriginal($piece->id) && ! $cart->add(CartLine::original($piece->id))) {
                throw $refuse(CartWords::CART_FULL);
            }

            return redirect($back)->with(self::ADDED, '“'.$piece->title.'” is in your cart.');
        }

        /** @var PrintOption|null $size */
        $size = is_string($label) ? $piece->printOptions->first(fn (PrintOption $print): bool => trim($print->label) !== '' && trim($print->label) === trim($label)) : null;

        if ($size === null || ! $size->is_active || $size->price_cents < 1) {
            throw $refuse('That print cannot be added to a cart at the moment.');
        }

        $quantity = $request->input('quantity', 1);
        $most = Cart::maxQuantity();

        if (filter_var($quantity, FILTER_VALIDATE_INT) === false || (int) $quantity < 1 || (int) $quantity > $most) {
            throw ValidationException::withMessages(['quantity' => 'Choose how many, from 1 to '.$most.'.'])->redirectTo($back);
        }

        $quantity = (int) $quantity;
        $wanted = $cart->quantityOfPrint($size->id) + $quantity;

        if ($wanted > $most) {
            throw ValidationException::withMessages(['quantity' => 'A cart can hold up to '.$most.' of one print. Yours has '.$cart->quantityOfPrint($size->id).' of this one already.'])->redirectTo($back);
        }

        if ($size->stock !== null) {
            $left = max(0, $size->stock - PrintStock::reserved($size->id));

            if ($left === 0) {
                throw $refuse('That print has sold out.');
            }

            if ($wanted > $left) {
                throw ValidationException::withMessages(['quantity' => 'Only '.$left.' of that print '.($left === 1 ? 'is' : 'are').' left'.($wanted > $quantity ? ', counting what is in your cart already.' : '.')])->redirectTo($back);
            }
        }

        if (! $cart->add(CartLine::print($size->id, $quantity))) {
            throw $refuse(CartWords::CART_FULL);
        }

        return redirect($back)->with(self::ADDED, ($quantity === 1 ? 'The '.trim($size->label).' print' : $quantity.' of the '.trim($size->label).' print').' of “'.$piece->title.'” '.($quantity === 1 ? 'is' : 'are').' in your cart.');
    }

    /** How many of a line, from the cart page. */
    public function update(Request $request, string $line, Cart $cart): RedirectResponse
    {
        $this->shopMustBeOn();

        $most = Cart::maxQuantity();
        $quantity = $request->input('quantity');

        if ($cart->line($line) === null) {
            return self::backToCart([CartWords::CART_CHANGED]);
        }

        if (filter_var($quantity, FILTER_VALIDATE_INT) === false || (int) $quantity < 1 || (int) $quantity > $most) {
            throw ValidationException::withMessages(['quantity.'.$line => 'Choose how many, from 1 to '.$most.'.'])->redirectTo(self::whereSheWas($request, route('cart', absolute: false)));
        }

        $cart->setQuantity($line, (int) $quantity);

        return self::backToCart();
    }

    public function remove(string $line, Cart $cart): RedirectResponse
    {
        $this->shopMustBeOn();

        $cart->remove($line);

        return self::backToCart();
    }

    /**
     * @param  list<string>  $notices
     */
    public static function backToCart(array $notices = [], bool $retry = false): RedirectResponse
    {
        $redirect = redirect(self::whereSheWas(request(), route('cart', absolute: false)));

        if ($notices !== []) {
            $redirect->with(self::NOTICES, array_values(array_unique($notices)));
        }

        return $retry ? $redirect->with(self::RETRY, true) : $redirect;
    }

    /**
     * The page at `$path`, exactly as she had it open: with the query of
     * the address she came from when that address is this very page on
     * this site (a theme being previewed, say). Only ever `$path`, so
     * nothing she sends can lead anywhere else.
     */
    public static function whereSheWas(Request $request, string $path): string
    {
        $from = parse_url((string) $request->headers->get('referer'));

        if (! is_array($from) || ($from['host'] ?? null) !== $request->getHost() || ($from['path'] ?? null) !== $path) {
            return $path;
        }

        $query = (string) ($from['query'] ?? '');

        return $query !== '' && strlen($query) <= 200 && preg_match('/\A[A-Za-z0-9_.~=&%-]+\z/', $query) === 1 ? $path.'?'.$query : $path;
    }

    /** The buyer's page of an order, as an address on this site. */
    public static function orderHref(string $token): string
    {
        return route('order.show', ['token' => $token], absolute: false);
    }

    private function shopMustBeOn(): void
    {
        if (! $this->settings->shopEnabled()) {
            throw new NotFoundHttpException;
        }
    }
}
