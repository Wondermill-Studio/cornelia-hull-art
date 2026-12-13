<?php

namespace App\Shop\Cart;

use App\Enums\Availability;
use App\Enums\OrderItemKind;
use App\Enums\ReservationState;
use App\Models\Artwork;
use App\Models\Order;
use App\Models\PrintOption;
use App\Models\Reservation;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\LineRequest;
use App\Shop\MadeToOrder\CustomerNotes;
use App\Shop\MadeToOrder\SeriesOffer;
use App\Shop\Money;
use App\Shop\PrintStock;
use App\Site\PublicCatalog;
use App\Site\PublicPresenter;
use App\Site\Views\CartLineView;
use App\Site\Views\ImageView;
use App\Support\SiteSettings;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reads a cart again from the database, every time it is shown and when
 * "Check out" is pressed (plan section 4): what each line is now, what it
 * costs now, and whether it can still be ordered. The cart itself holds
 * only references, so a price is never taken from a visitor or from an
 * earlier look.
 *
 * Everything shown of a piece comes through the publication boundary
 * (App\Site\PublicCatalog, PublicPresenter). A line whose piece is no
 * longer on the site keeps its place, says that it cannot be ordered, and
 * shows nothing of the piece, not even its name.
 *
 * What is decided here is for showing. Whether an order can really be
 * written is decided again, under locks, by StartCheckout.
 */
final class CartReader
{
    public function __construct(
        private readonly PublicCatalog $catalog,
        private readonly PublicPresenter $presenter,
        private readonly SiteSettings $settings,
    ) {}

    /**
     * @param  list<CartLine>  $cart
     * @param  Order|null  $own  The order this visitor's "Check out" led to and that still waits for payment: what it holds is hers.
     * @param  bool  $sameAsOrdered  Whether the cart is still what that order was made from.
     */
    public function read(array $cart, ?Order $own = null, bool $sameAsOrdered = false): CartContents
    {
        $pieceIds = [];
        $printIds = [];

        foreach ($cart as $line) {
            if ($line->kind === OrderItemKind::Original) {
                $pieceIds[] = (int) $line->artworkId;
            } elseif ($line->kind === OrderItemKind::Print) {
                $printIds[] = (int) $line->printOptionId;
            }
        }

        /** @var Collection<int, PrintOption> $prints */
        $prints = $printIds === [] ? new Collection : PrintOption::query()->whereKey($printIds)->get()->keyBy('id');
        $pieceIds = array_values(array_unique([...$pieceIds, ...$prints->pluck('artwork_id')->map(intval(...))->all()]));

        /** @var Collection<int, Artwork> $pieces */
        $pieces = $pieceIds === [] ? new Collection : $this->catalog->withCardData($this->catalog->pieces())->whereKey($pieceIds)->get()->keyBy('id');
        PublicCatalog::linkPhotosToPieces($pieces);

        $reserved = PrintStock::reservedFor(array_values($prints->keys()->map(intval(...))->all()));
        $ownPieces = [];
        $ownPrints = [];

        if ($own !== null) {
            foreach (Reservation::query()->where('order_id', $own->id)->where('state', ReservationState::Held)->get() as $hold) {
                if ($hold->artwork_id !== null) {
                    $ownPieces[$hold->artwork_id] = true;
                } elseif ($hold->print_option_id !== null) {
                    $ownPrints[$hold->print_option_id] = ($ownPrints[$hold->print_option_id] ?? 0) + $hold->quantity;
                }
            }
        }

        $views = [];
        $names = [];
        $unit = [];
        $requests = [];
        $subtotal = 0;
        $blocked = false;

        foreach ($cart as $line) {
            $view = match ($line->kind) {
                OrderItemKind::Original => $this->original($line, $pieces->get((int) $line->artworkId), isset($ownPieces[(int) $line->artworkId]), $sameAsOrdered),
                OrderItemKind::Print => $this->print($line, $prints->get((int) $line->printOptionId), $pieces, $reserved, $ownPrints, $sameAsOrdered),
                OrderItemKind::MadeToOrder => $this->madeToOrder($line),
            };

            $views[] = $view['view'];
            $blocked = $blocked || $view['view']->problem !== null;

            if (isset($view['name'])) {
                $names[$line->ref] = $view['name'];
            }

            if (isset($view['cents'])) {
                $unit[$line->ref] = $view['cents'];
                $subtotal += $view['cents'] * $line->quantity;
            }

            if (isset($view['request'])) {
                $requests[$line->ref] = $view['request'];
            }
        }

        return new CartContents($views, $names, $unit, $requests, $subtotal, $this->settings->shippingFlatCents(), $blocked);
    }

    /**
     * @return array{view: CartLineView, name?: string, cents?: int, request?: LineRequest}
     */
    private function original(CartLine $line, ?Artwork $piece, bool $heldByOwnOrder, bool $sameAsOrdered): array
    {
        $request = LineRequest::original((int) $line->artworkId);

        if ($piece === null) {
            return ['view' => $this->view($line, CartWords::NOT_NAMED, problem: CartWords::unavailable(null)), 'request' => $request];
        }

        $name = '“'.$piece->title.'”';
        $problem = match (true) {
            // Held for the order this very cart was made into: nothing is wrong.
            $heldByOwnOrder && $sameAsOrdered => null,
            $heldByOwnOrder => CartWords::inYourUnpaidOrder($name),
            $piece->availability === Availability::Sold => CartWords::sold($name),
            $piece->availability === Availability::OnHold => CartWords::beingBought($name),
            ! $piece->canBeBought() => CartWords::unavailable($name),
            default => null,
        };

        // A price is shown only of a piece that is offered at one.
        $cents = $piece->canBeBought() || ($heldByOwnOrder && $piece->price_cents !== null) ? (int) $piece->price_cents : null;

        return array_filter([
            'view' => $this->view($line, $piece->title, $piece, 'Original', $problem === null || $heldByOwnOrder ? $cents : null, problem: $problem),
            'name' => $name,
            'cents' => $problem === null || $heldByOwnOrder ? $cents : null,
            'request' => $request,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  Collection<int, Artwork>  $pieces
     * @param  array<int, int>  $reserved
     * @param  array<int, int>  $ownPrints
     * @return array{view: CartLineView, name?: string, cents?: int, request?: LineRequest}
     */
    private function print(CartLine $line, ?PrintOption $size, Collection $pieces, array $reserved, array $ownPrints, bool $sameAsOrdered): array
    {
        $request = LineRequest::print((int) $line->printOptionId, $line->quantity);
        $piece = $size !== null ? $pieces->get($size->artwork_id) : null;

        if ($size === null || $piece === null) {
            return ['view' => $this->view($line, CartWords::NOT_NAMED, problem: CartWords::unavailable(null)), 'request' => $request];
        }

        $label = trim($size->label);
        $name = 'The '.$label.' print of “'.$piece->title.'”';

        if (! $size->is_active || $label === '' || $size->price_cents < 1) {
            return [
                'view' => $this->view($line, $piece->title, $piece, 'Print', problem: CartWords::unavailable('The print of “'.$piece->title.'”')),
                'name' => 'The print of “'.$piece->title.'”',
                'request' => $request,
            ];
        }

        // What is left for her: the recorded stock less what is held or
        // taken, not counting what her own unpaid order holds of it.
        $left = $size->stock === null ? null : max(0, $size->stock - ($reserved[$size->id] ?? 0) + ($ownPrints[$size->id] ?? 0));
        $heldForHer = $sameAsOrdered && ($ownPrints[$size->id] ?? 0) >= $line->quantity;
        $problem = match (true) {
            $heldForHer || $left === null || $left >= $line->quantity => null,
            $left === 0 => CartWords::soldOut($name),
            default => CartWords::fewerLeft($name, $left),
        };

        return [
            'view' => $this->view(
                $line, $piece->title, $piece, 'Print, '.$label, $size->price_cents, problem: $problem,
                // The field's real ceiling: what is left for her, when that
                // is fewer than a line may hold. Sold out: nothing to
                // choose, only to remove.
                quantityMax: $left === 0 ? null : min(Cart::maxQuantity(), $left ?? Cart::maxQuantity()),
                problemAtQuantity: $problem !== null && $left !== 0,
            ),
            'name' => $name,
            'cents' => $size->price_cents,
            'request' => $request,
        ];
    }

    /**
     * A piece from a made-to-order series, as the series stands now
     * (App\Shop\MadeToOrder\SeriesOffer, which checkout asks again). A
     * series that is no longer on the site is not named, like a piece.
     *
     * @return array{view: CartLineView, name?: string, cents?: int, request?: LineRequest}
     */
    private function madeToOrder(CartLine $line): array
    {
        $request = LineRequest::fromSeries((int) $line->seriesId, $line->seriesStyleId, min($line->quantity, SeriesOffer::maxQuantity()), customerNote: $line->note);
        $series = $this->catalog->seriesById((int) $line->seriesId);

        if ($series === null) {
            return ['view' => $this->view($line, CartWords::NOT_NAMED, problem: CartWords::unavailable(null), note: $line->note), 'request' => $request];
        }

        $name = '“'.$series->title.'”';
        $offer = SeriesOffer::of($series, $line->seriesStyleId);
        $style = $offer instanceof SeriesOffer ? $offer->style : null;
        $picture = $this->presenter->seriesImages($series, $style)[0] ?? null;
        $href = PublicPresenter::seriesHref((string) $series->slug, $style !== null ? $this->presenter->styleKey($series, $style) : null);

        if ($offer instanceof ChangeKind) {
            $problem = match ($offer) {
                ChangeKind::NeedsApproval => CartWords::needsApproval($name),
                ChangeKind::StyleUnavailable => CartWords::styleUnavailable($name),
                default => CartWords::unavailable($name),
            };

            return [
                'view' => $this->view($line, $series->title, detail: 'Made to order', problem: $problem, note: $line->note, href: $href, image: $picture),
                'name' => $name,
                'request' => $request,
            ];
        }

        $noteProblem = match ($offer->noteProblem($line->note)) {
            ChangeKind::NoteNotOffered => CartWords::noteNotOffered($name),
            ChangeKind::NoteRefused => CartWords::noteRefused($name),
            default => null,
        };
        $tooMany = $noteProblem === null && $line->quantity > SeriesOffer::maxQuantity();
        $problem = $tooMany ? CartWords::tooMany($name, SeriesOffer::maxQuantity()) : $noteProblem;

        return [
            'view' => $this->view(
                $line, $series->title, detail: $offer->description(), cents: $offer->unitCents, problem: $problem,
                quantityMax: SeriesOffer::maxQuantity(), problemAtQuantity: $tooMany, note: $line->note, href: $href, image: $picture,
                // The note can always be taken out; it can be written or
                // changed only while the series takes one.
                noteForm: $series->accepts_notes || $line->note !== null ? [
                    'href' => route('cart.note', ['line' => $line->ref], absolute: false),
                    'prompt' => PublicPresenter::notePrompt($series),
                    'max' => CustomerNotes::MAX,
                ] : null,
            ),
            'name' => $name,
            'cents' => $offer->unitCents,
            'request' => $request,
        ];
    }

    /**
     * @param  array{href: string, prompt: string, max: int}|null  $noteForm
     */
    private function view(CartLine $line, string $title, ?Artwork $piece = null, ?string $detail = null, ?int $cents = null, ?string $problem = null, ?int $quantityMax = null, ?string $note = null, ?string $href = null, ?ImageView $image = null, ?array $noteForm = null, bool $problemAtQuantity = false): CartLineView
    {
        return new CartLineView(
            line: $line->ref,
            kind: $line->kind->value,
            title: $title,
            quantity: $line->quantity,
            href: $piece?->slug !== null ? PublicPresenter::pieceHref($piece->slug) : $href,
            // Shown small beside the words that name it, so the words need not be said twice.
            image: ($piece !== null ? $this->presenter->cover($piece) : $image)?->decorative(),
            detail: $detail,
            unitPrice: $cents !== null ? Money::cents($cents)->formatExact() : null,
            total: $cents !== null ? Money::cents($cents)->times($line->quantity)->formatExact() : null,
            quantityMax: $quantityMax,
            problem: $problem,
            problemAtQuantity: $problemAtQuantity && $problem !== null && $quantityMax !== null ? true : null,
            note: $note,
            noteForm: $noteForm,
            updateHref: $quantityMax !== null ? route('cart.update', ['line' => $line->ref], absolute: false) : null,
            removeHref: route('cart.remove', ['line' => $line->ref], absolute: false),
        );
    }
}
