<?php

namespace App\Http\Controllers\Shop;

use App\Enums\OrderItemKind;
use App\Http\Controllers\Controller;
use App\Models\PrintOption;
use App\Payments\Gateways;
use App\Payments\TaxStrategy;
use App\Shop\Cart\Cart;
use App\Shop\Cart\CartLine;
use App\Shop\Cart\CartReader;
use App\Shop\Cart\CartWords;
use App\Shop\Checkout\StartCheckout;
use App\Shop\MadeToOrder\CustomerNotes;
use App\Shop\MadeToOrder\SeriesOffer;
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
use Throwable;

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
 * written on the piece's page; a made-to-order series by its public
 * address and a style by the name its page's address gives it; a line of her cart by the made-up name the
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

    public function show(Request $request, Cart $cart, CartReader $reader, PolicyPages $policies, PublicPage $page, StartCheckout $checkout, Gateways $gateways): Response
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

        // If "Check out" would now ask her to wait for an original that
        // was let go, the notice says so, not "check out again".
        if (in_array(CartWords::NOT_COMPLETED, $notices, true)) {
            $waits = [];

            foreach ($cart->lines() as $line) {
                if ($line->kind === OrderItemKind::Original && $line->artworkId !== null
                    && $checkout->wouldAskToWait($cart->visitor(), $request->ip(), (int) $line->artworkId)) {
                    $waits[] = $contents->names[$line->ref] ?? null;
                }
            }

            if ($waits !== []) {
                $notices[(int) array_search(CartWords::NOT_COMPLETED, $notices, true)] = CartWords::notCompletedAndWait(array_values(array_filter($waits)));
            }
        }

        // The order she paid for needs a person to look at it: said once.
        if ($cart->lookedInto()) {
            array_unshift($notices, CartWords::BEING_LOOKED_INTO);
        }

        // Only when the payment provider works the tax out (not the
        // default): the total here is then before tax, and says so, as
        // a quote's page does.
        try {
            $taxAtPayment = $gateways->taxStrategy() === TaxStrategy::Gateway;
        } catch (Throwable) {
            $taxAtPayment = false;
        }

        return $page->render('site/cart', 'Your cart', null, [
            'lines' => array_map(fn (CartLineView $line): array => $line->toArray(), $contents->lines),
            'totals' => $contents->isEmpty() ? null : [
                'subtotal' => Money::cents($contents->subtotalCents)->formatExact(),
                'shipping' => Money::cents($contents->shippingCents)->formatExact(),
                'total' => Money::cents($contents->totalCents())->formatExact(),
                ...($taxAtPayment ? ['taxAtPayment' => true] : []),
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

    /** Session key: the last presses of "Add to cart" that were taken, by the name each press gave itself. */
    private const PRESSES = 'shop.presses';

    /**
     * "Add to cart", once for each press. The page gives every press a
     * name of its own (`press`); one that arrives a second time (the
     * button pressed twice in a moment, a request sent again) is answered
     * as the first was and adds nothing. A press that was refused is not
     * remembered: it added nothing, and is simply judged again. A request
     * with no such name is taken as it comes.
     */
    public function add(Request $request, Cart $cart, PublicCatalog $catalog, PublicPresenter $presenter): RedirectResponse
    {
        $press = $request->input('press');
        $press = is_string($press) && preg_match('/\A[A-Za-z0-9-]{8,64}\z/', $press) === 1 ? $press : null;
        $taken = (array) $request->session()->get(self::PRESSES, []);
        $before = $press !== null && is_array($taken[$press] ?? null) ? $taken[$press] : null;

        if ($before !== null && is_string($before['to'] ?? null)) {
            $this->shopMustBeOn();

            return redirect($before['to'])->with(self::ADDED, $before['said'] ?? null);
        }

        $answer = $this->addForOnePress($request, $cart, $catalog, $presenter);

        if ($press !== null) {
            $taken[$press] = ['to' => $answer->getTargetUrl(), 'said' => $request->session()->get(self::ADDED)];
            // The last few are enough: a repeat follows its press at once.
            $request->session()->put(self::PRESSES, array_slice($taken, -8, null, true));
        }

        return $answer;
    }

    /**
     * "Add to cart" on a piece's page: the original, or one of its print
     * sizes with how many.
     */
    private function addForOnePress(Request $request, Cart $cart, PublicCatalog $catalog, PublicPresenter $presenter): RedirectResponse
    {
        $this->shopMustBeOn();

        if ($request->has('series')) {
            return $this->addFromSeries($request, $cart, $catalog, $presenter);
        }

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

    /**
     * "Add to cart" on a made-to-order series' page: one or more of a
     * piece in a style, with the buyer's note if she wrote one. The
     * series is named by its public address and the style by the name
     * the page's address gives it; the price is never sent.
     *
     * The note passes the same check here, when it is changed in the
     * cart, and when checkout starts (App\Shop\MadeToOrder\CustomerNotes).
     * A refused note is answered with what she typed still in its box
     * (the page keeps it) and nothing is added.
     */
    private function addFromSeries(Request $request, Cart $cart, PublicCatalog $catalog, PublicPresenter $presenter): RedirectResponse
    {
        $slug = $request->input('series');
        $series = is_string($slug) && strlen($slug) <= 255 && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1 ? $catalog->series($slug) : null;

        if ($series === null) {
            throw new NotFoundHttpException;
        }

        $key = $request->input('style');
        $style = $presenter->styleByKey($series, $key);
        $back = self::whereSheWas($request, PublicPresenter::seriesHref((string) $series->slug));
        $refuse = fn (string $field, string $why): ValidationException => ValidationException::withMessages([$field => $why])->redirectTo($back);

        if ($series->styles->isNotEmpty() && $style === null) {
            throw $refuse('style', CartWords::CHOOSE_A_STYLE);
        }

        $offer = SeriesOffer::of($series, $style?->id);

        if (! $offer instanceof SeriesOffer) {
            throw $refuse('cart', 'This cannot be added to a cart at the moment.');
        }

        $quantity = $request->input('quantity', 1);
        $most = SeriesOffer::maxQuantity();

        if (filter_var($quantity, FILTER_VALIDATE_INT) === false || (int) $quantity < 1 || (int) $quantity > $most) {
            throw $refuse('quantity', 'Choose how many, from 1 to '.$most.'.');
        }

        $note = self::noteFrom($request, 'note', $back);

        if ($note !== null && ! $series->accepts_notes) {
            throw $refuse('note', CustomerNotes::NOT_OFFERED);
        }

        if (! $cart->add(CartLine::madeToOrder($series->id, $style?->id, note: $note, quantity: (int) $quantity))) {
            throw $refuse('cart', CartWords::CART_FULL);
        }

        $what = '“'.$series->title.'”'.($style !== null ? ' ('.trim($style->label).')' : '');

        return redirect($back)->with(self::ADDED, ((int) $quantity === 1 ? $what.' is' : $quantity.' of '.$what.' are').' in your cart.');
    }

    /**
     * The note of a made-to-order line, changed or taken out on the cart
     * page. The same check as when it was first written; a refused note
     * leaves the line as it was.
     */
    public function note(Request $request, string $line, Cart $cart, PublicCatalog $catalog): RedirectResponse
    {
        $this->shopMustBeOn();

        $stored = $cart->line($line);

        if ($stored === null || $stored->kind !== OrderItemKind::MadeToOrder) {
            return self::backToCart([CartWords::CART_CHANGED]);
        }

        $back = self::whereSheWas($request, route('cart', absolute: false));
        $note = self::noteFrom($request, 'note.'.$line, $back);

        // Writing a note needs a series that takes one; taking it out never does.
        if ($note !== null && $catalog->seriesById((int) $stored->seriesId)?->accepts_notes !== true) {
            throw ValidationException::withMessages(['note.'.$line => CustomerNotes::NOT_OFFERED])->redirectTo($back);
        }

        $cart->setNote($line, $note);

        return self::backToCart();
    }

    /**
     * The note a visitor sent, tidied, once it has passed its check
     * (length, and the refused patterns). Refused with a sentence that
     * never says which word, and nothing of it is logged.
     *
     * @param  string  $field  The name the refusal is filed under for the page.
     */
    private static function noteFrom(Request $request, string $field, string $back): ?string
    {
        $sent = $request->input('note');

        if ($sent !== null && ! is_string($sent)) {
            throw ValidationException::withMessages([$field => CustomerNotes::REFUSED])->redirectTo($back);
        }

        // Far beyond the limit is not read at all.
        $tooLongToRead = $sent !== null && strlen($sent) > 8 * CustomerNotes::MAX;
        $note = $tooLongToRead ? null : CustomerNotes::tidy($sent);
        $problem = $tooLongToRead ? CustomerNotes::tooLong() : CustomerNotes::problem($note);

        if ($problem !== null) {
            throw ValidationException::withMessages([$field => $problem])->redirectTo($back);
        }

        return $note;
    }

    /**
     * How many of a line, from the cart page. The most is what the page
     * itself gave the field, read again now (CartReader): the limit for
     * one line, or what is left of a print when that is fewer. So a
     * number the shop could not send never gets into the cart, and the
     * refusal says which of the two it was.
     */
    public function update(Request $request, string $line, Cart $cart, CartReader $reader): RedirectResponse
    {
        $this->shopMustBeOn();

        $quantity = $request->input('quantity');
        // First, as on the page: a cart whose order was paid is already empty.
        $pending = $cart->pending();
        $stored = $cart->line($line);

        if ($stored === null) {
            return self::backToCart([CartWords::CART_CHANGED]);
        }

        // Each made-to-order piece is made by hand: fewer on a line.
        $limit = $stored->kind === OrderItemKind::MadeToOrder ? SeriesOffer::maxQuantity() : Cart::maxQuantity();
        $refuse = fn (string $why): ValidationException => ValidationException::withMessages(['quantity.'.$line => $why])
            ->redirectTo(self::whereSheWas($request, route('cart', absolute: false)));

        if (filter_var($quantity, FILTER_VALIDATE_INT) === false || (int) $quantity < 1) {
            throw $refuse('Choose how many, from 1 to '.$limit.'.');
        }

        $contents = $reader->read($cart->lines(), $pending['order'] ?? null, $pending['same'] ?? false);
        $shown = array_values(array_filter($contents->lines, fn (CartLineView $view): bool => hash_equals($view->line, $line)))[0] ?? null;
        $most = min($limit, $shown->quantityMax ?? $limit);

        if ((int) $quantity > $most) {
            throw $refuse($most < $limit
                ? CartWords::fewerLeft($contents->names[$line] ?? null, $most)
                : 'Choose how many, from 1 to '.$limit.'.');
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
