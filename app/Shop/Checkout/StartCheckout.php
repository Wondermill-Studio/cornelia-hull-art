<?php

namespace App\Shop\Checkout;

use App\Enums\Availability;
use App\Enums\CheckoutState;
use App\Enums\OrderItemKind;
use App\Enums\PaymentState;
use App\Enums\ReservationState;
use App\Models\Artwork;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Photograph;
use App\Models\PrintOption;
use App\Models\Reservation;
use App\Payments\CheckoutLine;
use App\Payments\CheckoutRequest;
use App\Payments\Exceptions\CheckoutRefused;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Exceptions\OutcomeUnknown;
use App\Payments\Gateways;
use App\Shop\Money;
use App\Shop\OrderTotals;
use App\Shop\PieceAvailability;
use App\Shop\PrintStock;
use App\Shop\ShopAddresses;
use App\Site\PublicCatalog;
use App\Support\ReadCommittedTransaction;
use App\Support\SiteSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * Places an order and starts its checkout (plan section 5, "Starting").
 * The one way an order is made, whatever asks for it: a cart today, a
 * quote later.
 *
 * 1. **The submission key.** An order with this form's key is the same
 *    order: nothing is written again and the visitor goes on from wherever
 *    it is (advance()).
 * 2. **One short transaction** (write()): the pieces and print sizes are
 *    locked, in the order of their numbers; everything is read again, and
 *    each original must be on the site, for sale at a price, and held by
 *    nobody, each print size on the site, on offer and with enough free.
 *    If anything is not as the visitor was shown, nothing is written and
 *    she is told what changed. Otherwise the order, its lines (its own
 *    copy of every title and price), its holds and a checkout ("starting",
 *    with its idempotency key) are written, and each original becomes On
 *    hold. Committed.
 * 3. **Outside any transaction** (open()): the gateway is asked for a
 *    payment page, with the checkout's key and a request made only from
 *    what was written, so that asking again is asking the same thing.
 * 4. **One conditional UPDATE:** the page's reference and address are
 *    recorded and the checkout is open. The visitor is sent there.
 *
 * When step 3 or 4 fails (plan section 5):
 *
 * - The gateway refuses outright: no page exists. The checkout failed, the
 *   holds are released, the order is not completed
 *   (ApplyPayment::refusedAtGateway()).
 * - No answer, or one that cannot be trusted: a page may exist. Everything
 *   stays as written; the visitor is asked to try again, and her retry
 *   (the same key, so step 1) or the reconciliation run asks the gateway
 *   again with the same idempotency key, which gives the page that was
 *   made, if one was, and never a second.
 * - The application stops after step 3: the same. A checkout that is
 *   "starting", with a key and no reference, is exactly this.
 */
final class StartCheckout
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly SiteSettings $settings,
        private readonly ApplyPayment $payments,
    ) {}

    public function start(CheckoutSubmission $submission): CheckoutStart
    {
        $order = Order::query()->where('submission_key', $submission->key)->first();

        if ($order === null) {
            if (! $this->settings->shopEnabled()) {
                return new CheckoutStart(StartStatus::Changed, changes: [new LineChange(ChangeKind::ShopClosed)]);
            }

            try {
                $gateway = $this->gateways->current()->name();
            } catch (GatewayNotAvailable) {
                return new CheckoutStart(StartStatus::CannotTakePayment);
            }

            $written = $this->write($submission, $gateway);

            if (! $written instanceof Order) {
                return new CheckoutStart(StartStatus::Changed, changes: $written);
            }

            $order = $written;
        }

        return $this->advance($order);
    }

    /**
     * Go on from wherever an order is: what a second press of the same
     * form does. Whether the shop is still on is not asked: the order has
     * its own copy of everything, and a checkout that has started is
     * honoured.
     */
    public function advance(Order $order): CheckoutStart
    {
        $order = Order::query()->whereKey($order->id)->firstOrFail();
        $checkout = $this->unsettledCheckout($order);

        if ($checkout !== null && $checkout->state === CheckoutState::Starting) {
            if ($this->open($order, $checkout) === Opening::Unknown) {
                return new CheckoutStart(StartStatus::TryAgain, $order);
            }

            $order = Order::query()->whereKey($order->id)->firstOrFail();
            $checkout = $this->unsettledCheckout($order);
        }

        if ($order->payment_state === PaymentState::NotCompleted) {
            return new CheckoutStart(StartStatus::NotCompleted, $order);
        }

        // A page that is still taking payment. One whose time has come is
        // not offered again: her order's page says where it stands.
        if ($checkout !== null && $checkout->state === CheckoutState::Open
            && $checkout->page_url !== null && $checkout->closes_at->isFuture()) {
            return new CheckoutStart(StartStatus::PayAt, $order, payAt: $checkout->page_url);
        }

        return new CheckoutStart(StartStatus::SeeOrder, $order);
    }

    /**
     * Steps 3 and 4: ask the gateway for the payment page of a checkout
     * that is "starting", and record it. Safe to call again, by anyone, at
     * any time: the idempotency key and the request are the same each time.
     *
     * Never called with a transaction open.
     */
    public function open(Order $order, Checkout $checkout): Opening
    {
        try {
            $gateway = $this->gateways->named($checkout->gateway);
            $opened = $gateway->openCheckout($this->request($order, $checkout));
        } catch (CheckoutRefused $refused) {
            $this->payments->refusedAtGateway($checkout, $refused->getMessage());

            return Opening::Refused;
        } catch (OutcomeUnknown|GatewayNotAvailable) {
            $checkout->touchChecked();

            return Opening::Unknown;
        }

        // Conditional: if another request recorded it first, this changes
        // nothing, and the page it recorded is the same page.
        $checkout->markOpen($opened->reference, $opened->url);

        return Opening::Opened;
    }

    /**
     * What the gateway is asked for: made only from the order's own rows
     * and the checkout's, and from configuration, so that it is the same
     * request every time it is made.
     */
    public function request(Order $order, Checkout $checkout): CheckoutRequest
    {
        $lines = [];

        foreach ($order->items()->get() as $item) {
            $lines[] = new CheckoutLine($item->title, $item->unit_price_cents, $item->quantity, $item->description);
        }

        return new CheckoutRequest(
            idempotencyKey: $checkout->idempotency_key,
            orderReference: $order->number,
            lines: $lines,
            shippingCents: $order->shipping_cents,
            currency: $order->currency,
            allowedCountry: (string) config('shop.checkout.country'),
            closesAt: CarbonImmutable::parse($checkout->closes_at),
            successUrl: ShopAddresses::order($order),
            cancelUrl: ShopAddresses::cart(),
            tax: $this->gateways->taxStrategy(),
            customerEmail: $order->email,
        );
    }

    /** The order's checkout that is starting or open, if it has one. */
    private function unsettledCheckout(Order $order): ?Checkout
    {
        return Checkout::query()->where('order_id', $order->id)
            ->whereIn('state', [CheckoutState::Starting, CheckoutState::Open])
            ->orderByDesc('id')->first();
    }

    /**
     * Step 2. The order, or what changed; an order that was there already
     * if the same form arrived twice at the same moment.
     *
     * @return Order|list<LineChange>
     */
    private function write(CheckoutSubmission $submission, string $gateway): Order|array
    {
        try {
            return ReadCommittedTransaction::run(fn (): Order|array => $this->writeUnderLocks($submission, $gateway));
        } catch (HeldBySomeoneElse $held) {
            return [new LineChange(ChangeKind::BeingBought, $held->position, artworkId: $held->artworkId)];
        } catch (UniqueConstraintViolationException $duplicate) {
            // Two of the same form at once, with nothing to lock between
            // them: the submission key's own unique index took one.
            return Order::query()->where('submission_key', $submission->key)->first() ?? throw $duplicate;
        }
    }

    /**
     * @return Order|list<LineChange>
     */
    private function writeUnderLocks(CheckoutSubmission $submission, string $gateway): Order|array
    {
        // The pieces: the originals asked for, and the pieces whose prints
        // are. Locked first and in the order of their numbers, as every
        // save in the studio locks a piece before its print sizes.
        $sizeIds = array_values(array_filter(array_map(fn (LineRequest $line): ?int => $line->printOptionId, $submission->lines)));
        $pieceIds = array_values(array_filter(array_map(fn (LineRequest $line): ?int => $line->artworkId, $submission->lines)));

        if ($sizeIds !== []) {
            $pieceIds = [...$pieceIds, ...PrintOption::query()->whereKey($sizeIds)->pluck('artwork_id')->map(intval(...))->all()];
        }

        /** @var Collection<int, Artwork> $pieces */
        $pieces = $pieceIds === [] ? new Collection : Artwork::withTrashed()
            ->whereKey(array_unique($pieceIds))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        /** @var Collection<int, PrintOption> $sizes */
        $sizes = $sizeIds === [] ? new Collection : PrintOption::query()
            ->whereKey($sizeIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        // The same form, a moment ago, while this one waited for the locks.
        $existing = Order::query()->where('submission_key', $submission->key)->first();

        if ($existing !== null) {
            return $existing;
        }

        $changes = [];
        $terms = [];

        foreach ($submission->lines as $number => $line) {
            $read = match ($line->kind) {
                OrderItemKind::Original => $this->readOriginal($number, $line, $pieces),
                OrderItemKind::Print => $this->readPrint($number, $line, $pieces, $sizes),
                OrderItemKind::MadeToOrder => $this->readMadeToOrder($line),
            };

            if ($read instanceof LineChange) {
                $changes[] = $read;
            } else {
                $terms[] = $read;
            }
        }

        $shipping = $this->settings->shippingFlatCents();

        if ($submission->shownShippingCents !== null && $submission->shownShippingCents !== $shipping) {
            $changes[] = new LineChange(ChangeKind::ShippingChanged, wasCents: $submission->shownShippingCents, nowCents: $shipping);
        }

        if ($changes !== []) {
            return $changes;
        }

        $totals = OrderTotals::of(
            array_map(fn (array $item): array => ['quantity' => $item['quantity'], 'unit_price_cents' => $item['unit_price_cents']], $terms),
            Money::cents($shipping),
        );

        // To the second, as the column keeps it: the request made from it
        // must be the same when it is made again from the stored row.
        $closesAt = now()->startOfSecond()->addMinutes((int) config('shop.checkout.page_minutes'));
        $closeAfter = $closesAt->addMinutes((int) config('shop.checkout.close_margin_minutes'));

        $order = Order::query()->create([
            'submission_key' => $submission->key,
            'origin' => $submission->origin,
            'quote_id' => $submission->quoteId,
            'email' => $submission->customerEmail,
            ...$totals->toColumns(),
        ]);

        foreach ($terms as $position => $item) {
            OrderItem::query()->create(['order_id' => $order->id, 'position' => $position, ...$item]);

            if ($item['kind'] === OrderItemKind::Original) {
                $piece = $pieces->get($item['artwork_id']) ?? throw new LogicException('A piece that was read is gone.');

                try {
                    Reservation::query()->create(['order_id' => $order->id, 'artwork_id' => $piece->id, 'close_after' => $closeAfter]);
                } catch (UniqueConstraintViolationException) {
                    throw new HeldBySomeoneElse($position, $piece->id);
                }

                PieceAvailability::held($piece);
            }

            if ($item['kind'] === OrderItemKind::Print) {
                Reservation::query()->create([
                    'order_id' => $order->id,
                    'print_option_id' => $item['print_option_id'],
                    'quantity' => $item['quantity'],
                    'close_after' => $closeAfter,
                ]);
            }
        }

        Checkout::query()->create(['order_id' => $order->id, 'gateway' => $gateway, 'closes_at' => $closesAt]);

        return $order;
    }

    /**
     * @param  Collection<int, Artwork>  $pieces
     * @return LineChange|array<string, mixed>
     */
    private function readOriginal(int $number, LineRequest $line, Collection $pieces): LineChange|array
    {
        $piece = $pieces->get((int) $line->artworkId);
        $change = fn (ChangeKind $kind, ?int $now = null): LineChange => new LineChange(
            $kind, $number, artworkId: $line->artworkId, wasCents: $now !== null ? $line->shownPriceCents : null, nowCents: $now,
        );

        if ($piece === null || ! $piece->isOnSite()) {
            return $change(ChangeKind::Unavailable);
        }

        // The reservation decides; the availability is what is shown, and
        // is believed too, so that neither alone lets a second buyer in.
        $hold = Reservation::query()->where('artwork_id', $piece->id)->live()->first();

        if ($piece->availability === Availability::Sold || $hold?->state === ReservationState::Taken) {
            return $change(ChangeKind::Sold);
        }

        if ($hold !== null || $piece->availability === Availability::OnHold) {
            return $change(ChangeKind::BeingBought);
        }

        if (! $piece->canBeBought()) {
            return $change(ChangeKind::Unavailable);
        }

        $price = (int) $piece->price_cents;

        if ($line->shownPriceCents !== null && $line->shownPriceCents !== $price) {
            return $change(ChangeKind::PriceChanged, $price);
        }

        return [
            'kind' => OrderItemKind::Original,
            'artwork_id' => $piece->id,
            'title' => $piece->title,
            'description' => self::describe($piece),
            'quantity' => 1,
            'unit_price_cents' => $price,
        ];
    }

    /**
     * @param  Collection<int, Artwork>  $pieces
     * @param  Collection<int, PrintOption>  $sizes
     * @return LineChange|array<string, mixed>
     */
    private function readPrint(int $number, LineRequest $line, Collection $pieces, Collection $sizes): LineChange|array
    {
        $size = $sizes->get((int) $line->printOptionId);
        $piece = $size !== null ? $pieces->get($size->artwork_id) : null;
        $change = fn (ChangeKind $kind, ?int $now = null, ?int $left = null): LineChange => new LineChange(
            $kind, $number, artworkId: $piece?->id, printOptionId: $line->printOptionId,
            wasCents: $now !== null ? $line->shownPriceCents : null, nowCents: $now, left: $left,
        );

        if ($size === null || $piece === null || ! $piece->isOnSite()
            || ! $size->is_active || trim($size->label) === '' || $size->price_cents < 1) {
            return $change(ChangeKind::Unavailable);
        }

        // The picture the print reproduces: the piece's first photograph
        // on the site, named by its row and by the checksum of its
        // preserved source (D-176).
        $photo = PublicCatalog::publicPhotos(Photograph::query()->of($piece))->inOrder()->first();

        if ($photo === null) {
            return $change(ChangeKind::Unavailable);
        }

        // Read under the print size's lock, taken above.
        $left = $size->stock === null ? null : max(0, $size->stock - PrintStock::reserved($size->id));

        if ($left !== null && $left < $line->quantity) {
            return $change($left === 0 ? ChangeKind::SoldOut : ChangeKind::FewerLeft, left: $left);
        }

        if ($line->shownPriceCents !== null && $line->shownPriceCents !== $size->price_cents) {
            return $change(ChangeKind::PriceChanged, $size->price_cents);
        }

        return [
            'kind' => OrderItemKind::Print,
            'artwork_id' => $piece->id,
            'print_option_id' => $size->id,
            'photograph_id' => $photo->id,
            'photograph_checksum' => $photo->checksum_sha256,
            'title' => $piece->title,
            'description' => 'Print, '.trim($size->label),
            'options' => ['print_size' => trim($size->label)],
            'quantity' => $line->quantity,
            'unit_price_cents' => $size->price_cents,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function readMadeToOrder(LineRequest $line): array
    {
        return [
            'kind' => OrderItemKind::MadeToOrder,
            'series_id' => $line->seriesId,
            'series_style_id' => $line->seriesStyleId,
            'title' => (string) $line->title,
            'description' => $line->description,
            'options' => $line->options,
            'quantity' => $line->quantity,
            'unit_price_cents' => (int) $line->unitPriceCents,
            'customer_note' => $line->customerNote,
        ];
    }

    /** A line about the original for the order to keep: what it is made of and its size. */
    private static function describe(Artwork $piece): ?string
    {
        $parts = array_filter(array_map(
            fn (?string $part): string => trim((string) $part),
            [$piece->medium, $piece->support, $piece->dimensions],
        ), fn (string $part): bool => $part !== '');

        return $parts === [] ? null : 'Original. '.implode(', ', $parts);
    }
}
