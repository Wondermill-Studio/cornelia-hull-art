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
use App\Models\Quote;
use App\Models\Reservation;
use App\Payments\CheckoutLine;
use App\Payments\CheckoutRequest;
use App\Payments\Exceptions\CheckoutRefused;
use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Exceptions\OutcomeUnknown;
use App\Payments\Gateways;
use App\Shop\MadeToOrder\CustomerNotes;
use App\Shop\MadeToOrder\SeriesOffer;
use App\Shop\Money;
use App\Shop\OrderTotals;
use App\Shop\PieceAvailability;
use App\Shop\PrintStock;
use App\Shop\ShopAddresses;
use App\Shop\ShopBusy;
use App\Shop\ShopTransaction;
use App\Site\PublicCatalog;
use App\Support\SiteSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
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
 *    nobody, each print size on the site, on offer and with enough free,
 *    each piece from a made-to-order series still bought directly in that
 *    style at that price, with a note that passes its check (it is made
 *    to order: nothing is held for it).
 *    If anything is not as the visitor was shown, nothing is written and
 *    she is told what changed. Otherwise the order, its lines (its own
 *    copy of every title and price), its holds and a checkout ("starting",
 *    with its idempotency key) are written, and each original becomes On
 *    hold. Committed.
 * 3. **Outside any transaction** (open()): the gateway is asked for a
 *    payment page, with the checkout's key and the request that was
 *    written with the checkout in step 2, so that asking again is asking
 *    exactly the same thing, whatever has changed in the site's settings
 *    in between.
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
 *
 * **Locks and reads** (App\Shop\ShopTransaction). Step 2 locks pieces,
 * then print sizes, and reads what decides only after: each piece and
 * each print size from its locked row, and what is reserved of a print
 * size with a locking read under the size's lock
 * (PrintStock::reservedUnderLock()). An original is decided by its locked
 * row's availability, which every hold changes under that same lock, with
 * the database's own rule (one live hold per original) behind it. None of
 * that depends on the isolation level. If the transaction has to give way
 * to another it is run again; if that does not help the visitor is asked
 * to try again, and nothing was written.
 *
 * **From a quote** (plan section 9). The submission names its quote, and
 * the line and the shipping are the quote's own copy, given as they are
 * (App\Http\Controllers\Shop\QuoteController). Step 2 locks the quote's
 * row and makes an order only while the quote is open; a quote has one
 * order that is paid or may still be paid, by the database's own rule
 * (`orders.live_quote_id`), and a second press finds that order.
 *
 * **One visitor cannot hold the shop** (`shop.holds`). A submission may
 * say which visitor it comes from (CheckoutSubmission::$source: a random
 * name kept in her session) and from which network address
 * (CheckoutSubmission::$address). Only a keyed HMAC of each is stored.
 * Then:
 *
 * - no more than `max_unpaid` unpaid orders waiting at once for one
 *   visitor, and no more than `max_unpaid_per_address` from one address
 *   (higher: an address can be a household, an office or a proxy). An
 *   order that waits for the studio (it needs attention) is not counted:
 *   it is not hers to settle, and she cannot make such orders cheaply
 *   (unpaidFrom());
 * - an original that was held and let go unpaid, by this visitor or from
 *   this address, cannot be held from either again for `cooldown_minutes`
 *   (heldAndLetGoBy(), which also says when one order she cancelled
 *   herself does not count).
 *
 * The visitor's name alone would not bind: it lives in a cookie, and a
 * visitor who throws the cookie away is a new visitor. The address is
 * what she cannot change so cheaply. Without a source and an address, as
 * for a quote, nothing applies. All of it is counted with plain reads, so
 * two forms sent at the same instant can pass a limit by one: they limit
 * a nuisance, they guard nothing that must be exact.
 */
final class StartCheckout
{
    public function __construct(
        private readonly Gateways $gateways,
        private readonly SiteSettings $settings,
        private readonly ApplyPayment $payments,
        private readonly PublicCatalog $catalog,
    ) {}

    public function start(CheckoutSubmission $submission): CheckoutStart
    {
        // The same form again; or another form for a quote that already
        // has an order being paid or paid (plan section 9): the same order.
        $order = Order::query()->where('submission_key', $submission->key)->first() ?? $this->orderOfQuote($submission);

        if ($order === null) {
            if (! $this->settings->shopEnabled()) {
                return new CheckoutStart(StartStatus::Changed, changes: [new LineChange(ChangeKind::ShopClosed)]);
            }

            try {
                $gateway = $this->gateways->current()->name();
            } catch (GatewayNotAvailable) {
                return new CheckoutStart(StartStatus::CannotTakePayment);
            }

            $source = self::sourceHash($submission->source);
            $address = config('shop.holds.by_address') ? self::addressHash($submission->address) : null;

            if ($this->unpaidFrom('source_hash', $source) >= self::limit('shop.holds.max_unpaid')
                || $this->unpaidFrom('address_hash', $address) >= self::limit('shop.holds.max_unpaid_per_address')) {
                return new CheckoutStart(StartStatus::TooManyUnpaid);
            }

            try {
                $written = $this->write($submission, $gateway, $source, $address);
            } catch (ShopBusy) {
                return new CheckoutStart(StartStatus::TryAgain);
            }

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
     *
     * @param  bool  $mayOpen  False: the gateway is not asked for a payment page; one that is already open is still given.
     */
    public function advance(Order $order, bool $mayOpen = true): CheckoutStart
    {
        $order = Order::query()->whereKey($order->id)->firstOrFail();
        $checkout = $this->unsettledCheckout($order);

        if ($checkout !== null && $checkout->state === CheckoutState::Starting) {
            // Whoever may not have a new page opened (a quote that is no
            // longer open, QuoteController::pay()) is shown where the
            // order stands; settling the checkout is the run's.
            if (! $mayOpen) {
                return new CheckoutStart(StartStatus::SeeOrder, $order);
            }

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
        // Only a checkout that is "starting" is ever asked for. One that
        // was ended, failed or closed is never opened again, whoever asks.
        $checkout = Checkout::query()->whereKey($checkout->id)->firstOrFail();

        if ($checkout->state !== CheckoutState::Starting) {
            return $checkout->state === CheckoutState::Open ? Opening::Opened : Opening::Refused;
        }

        // Noted before asking, so that one that cannot be asked about
        // still takes its turn behind the others in the reconciliation run.
        $checkout->touchChecked();

        try {
            $gateway = $this->gateways->named($checkout->gateway);
            $opened = $gateway->openCheckout($this->request($order, $checkout));
        } catch (CheckoutRefused $refused) {
            // The gateway's own words go to the log, never into the order.
            Log::warning('The payment gateway refused to make a payment page.', [
                'order' => $order->number, 'code' => $refused->why->value, 'said' => $refused->getMessage(),
            ]);

            try {
                $this->payments->refusedAtGateway($checkout, $refused->why);
            } catch (ShopBusy) {
                return Opening::Unknown;
            }

            return Opening::Refused;
        } catch (OutcomeUnknown|GatewayNotAvailable) {
            return Opening::Unknown;
        }

        // Conditional, from "starting" only: if another request recorded
        // it first, this changes nothing, and the page it recorded is the
        // same page; if the checkout was ended meanwhile, it stays ended
        // and the page is never offered.
        try {
            $checkout->markOpen($opened->reference, $opened->url);
        } catch (QueryException $error) {
            if (! ShopTransaction::gaveWay($error)) {
                throw $error;
            }

            return Opening::Unknown;
        }

        return Checkout::query()->whereKey($checkout->id)->value('state') === CheckoutState::Open ? Opening::Opened : Opening::Refused;
    }

    /**
     * For a checkout the studio ended: ask once more, with its key,
     * whether a page exists after all, and if one does keep its reference
     * with the checkout, which stays ended. Its time has passed, so the
     * gateway makes no page now: it either gives the one made then, or
     * refuses, or does not say.
     *
     * @return bool Whether a page was found.
     */
    public function lookForPageOfEnded(Order $order, Checkout $checkout): bool
    {
        if ($checkout->state !== CheckoutState::Ended || $checkout->gateway_reference !== null) {
            return false;
        }

        try {
            $opened = $this->gateways->named($checkout->gateway)->openCheckout($this->request($order, $checkout));
        } catch (CheckoutRefused|OutcomeUnknown|GatewayNotAvailable) {
            return false;
        }

        return $checkout->notePageOfEnded($opened->reference);
    }

    /**
     * What the gateway is asked for: the request that was written with
     * the checkout, so that it is the same request every time it is made,
     * whatever the site's address, country or tax setting have become
     * since, and whatever the gateway's own settings or the order's
     * email have become.
     */
    public function request(Order $order, Checkout $checkout): CheckoutRequest
    {
        $stored = is_array($checkout->request) ? CheckoutRequest::fromStoredArray($checkout->request, $order->email) : null;

        return $stored ?? $this->newRequest($order, $checkout);
    }

    /**
     * The request as it is first made, from the order's own rows, the
     * checkout's and the settings of this moment.
     */
    private function newRequest(Order $order, Checkout $checkout): CheckoutRequest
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
            // An order made from a quote has no cart to go back to: its
            // own page says where it stands and offers the way back to
            // paying. (The quote's address is not kept anywhere.)
            cancelUrl: $order->quote_id !== null ? ShopAddresses::order($order) : ShopAddresses::cart(),
            tax: $this->gateways->taxStrategy(),
            customerEmail: $order->email,
            options: $this->gateways->named($checkout->gateway)->requestOptions(),
            madeAt: CarbonImmutable::parse($checkout->created_at ?? now()),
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
    private function write(CheckoutSubmission $submission, string $gateway, ?string $source, ?string $address): Order|array
    {
        // Which pieces the print sizes belong to never changes. Learnt
        // before the transaction, so that inside it nothing is read
        // before the locks are held.
        $sizeIds = array_values(array_unique(array_filter(array_map(fn (LineRequest $line): ?int => $line->printOptionId, $submission->lines))));
        $pieceIds = array_values(array_filter(array_map(fn (LineRequest $line): ?int => $line->artworkId, $submission->lines)));

        if ($sizeIds !== []) {
            $pieceIds = [...$pieceIds, ...PrintOption::query()->whereKey($sizeIds)->pluck('artwork_id')->map(intval(...))->all()];
        }

        $pieceIds = array_values(array_unique($pieceIds));

        try {
            return ShopTransaction::run(fn (): Order|array => $this->writeUnderLocks($submission, $gateway, $source, $address, $pieceIds, $sizeIds));
        } catch (HeldBySomeoneElse $held) {
            return [new LineChange(ChangeKind::BeingBought, $held->position, artworkId: $held->artworkId)];
        } catch (UniqueConstraintViolationException $duplicate) {
            // Two of the same form at once, with nothing to lock between
            // them: the submission key's own unique index took one. Or two
            // forms for one quote: the quote's own unique index did.
            return Order::query()->where('submission_key', $submission->key)->first()
                ?? $this->orderOfQuote($submission)
                ?? throw $duplicate;
        }
    }

    /** The order a quote already has that is paid or may still be paid, if this submission is for a quote. */
    private function orderOfQuote(CheckoutSubmission $submission): ?Order
    {
        return $submission->quoteId === null ? null : Order::query()
            ->where('quote_id', $submission->quoteId)
            ->where('payment_state', '!=', PaymentState::NotCompleted)
            ->first();
    }

    /** Which visitor, without saying who: an HMAC with the application's key. */
    public static function sourceHash(?string $source): ?string
    {
        return $source === null || trim($source) === '' ? null : hash_hmac('sha256', 'shop-visitor|'.$source, (string) config('app.key'));
    }

    /**
     * Which network address, without keeping it: an HMAC with the
     * application's key. Keyed on purpose. There are few enough network
     * addresses that a plain hash of one could be undone by hashing them
     * all; without the key this cannot be. The address itself is never
     * written anywhere by the shop.
     */
    public static function addressHash(?string $address): ?string
    {
        return $address === null || trim($address) === '' ? null : hash_hmac('sha256', 'shop-address|'.trim($address), (string) config('app.key'));
    }

    /**
     * Whether "Check out" would ask this visitor to wait before holding
     * this original again (ChangeKind::HeldRecently). Only looked up, for
     * the cart page to say so beforehand: it decides nothing, and
     * checkout asks again for itself.
     *
     * @param  string|null  $visitor  Cart::visitor()
     * @param  string|null  $networkAddress  The request's address; never kept.
     */
    public function wouldAskToWait(?string $visitor, ?string $networkAddress, int $artworkId): bool
    {
        return $this->heldAndLetGoBy(
            self::sourceHash($visitor),
            config('shop.holds.by_address') ? self::addressHash($networkAddress) : null,
            $artworkId,
        );
    }

    /** A limit from the configuration; zero switches it off. */
    private static function limit(string $key): int
    {
        $most = (int) config($key);

        return $most > 0 ? $most : PHP_INT_MAX;
    }

    /**
     * How many orders from this visitor, or from this address, wait to be
     * paid and are hers to settle.
     *
     * One that needs the studio's attention is left out (D-193: it no
     * longer blocks her next checkout). It still holds its own pieces;
     * what is not counted is only her allowance of further orders. That
     * does not reopen holding for nothing: an order comes to need
     * attention only when money was taken and does not add up, or when
     * the provider could not be asked about it for hours
     * (`shop.checkout.attention_after_minutes`), and a visitor can bring
     * about neither by pressing buttons.
     */
    private function unpaidFrom(string $column, ?string $hash): int
    {
        return $hash === null ? 0 : Order::query()
            ->where($column, $hash)
            ->where('payment_state', PaymentState::Waiting)
            ->where(fn ($hers) => $hers->whereNull('attention_reason')->orWhereNotNull('attention_resolved_at'))
            ->count();
    }

    /**
     * @param  list<int>  $pieceIds
     * @param  list<int>  $sizeIds
     * @return Order|list<LineChange>
     */
    private function writeUnderLocks(CheckoutSubmission $submission, string $gateway, ?string $source, ?string $address, array $pieceIds, array $sizeIds): Order|array
    {
        // The pieces: the originals asked for, and the pieces whose prints
        // are. Locked first and in the order of their numbers, then the
        // print sizes, as every save in the studio locks a piece before
        // its print sizes (App\Shop\ShopTransaction).
        /** @var Collection<int, Artwork> $pieces */
        $pieces = $pieceIds === [] ? new Collection : Artwork::withTrashed()
            ->whereKey($pieceIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        /** @var Collection<int, PrintOption> $sizes */
        $sizes = $sizeIds === [] ? new Collection : PrintOption::query()
            ->whereKey($sizeIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        // The quote, for an order made from one: locked last, as
        // everywhere (App\Shop\ShopTransaction), and read under its lock.
        // Withdrawing, replacing and running out all change it under
        // that lock (App\Shop\Requests\Quotes), so a quote that is not
        // open now makes no order, and one that is open cannot stop
        // being so before this order is committed.
        $quote = $submission->quoteId === null ? null
            : Quote::query()->whereKey($submission->quoteId)->lockForUpdate()->first();

        // The same form, a moment ago, while this one waited for the
        // locks; or another form for the same quote.
        $existing = Order::query()->where('submission_key', $submission->key)->first() ?? $this->orderOfQuote($submission);

        if ($existing !== null) {
            return $existing;
        }

        if ($submission->quoteId !== null && ($quote === null || ! $quote->isOpen())) {
            return [new LineChange(ChangeKind::QuoteClosed)];
        }

        $changes = [];
        $terms = [];

        foreach ($submission->lines as $number => $line) {
            $read = match ($line->kind) {
                OrderItemKind::Original => $this->readOriginal($number, $line, $pieces, $source, $address),
                OrderItemKind::Print => $this->readPrint($number, $line, $pieces, $sizes),
                OrderItemKind::MadeToOrder => $line->fromSeries ? $this->readFromSeries($number, $line) : $this->readMadeToOrder($line),
            };

            if ($read instanceof LineChange) {
                $changes[] = $read;
            } else {
                $terms[] = $read;
            }
        }

        // A quote's shipping was agreed with it; anything else is sent at
        // the site's flat rate as it stands now.
        $shipping = $submission->shippingCents ?? $this->settings->shippingFlatCents();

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
            'source_hash' => $source,
            'address_hash' => $address,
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

        // The request is written with the checkout: every asking, the
        // first and any later one, sends exactly this.
        $checkout = new Checkout(['order_id' => $order->id, 'gateway' => $gateway, 'closes_at' => $closesAt]);
        $checkout->idempotency_key = Checkout::newIdempotencyKey();
        $checkout->request = $this->newRequest($order, $checkout)->toStoredArray();
        $checkout->save();

        return $order;
    }

    /**
     * @param  Collection<int, Artwork>  $pieces
     * @return LineChange|array<string, mixed>
     */
    private function readOriginal(int $number, LineRequest $line, Collection $pieces, ?string $source, ?string $address): LineChange|array
    {
        $piece = $pieces->get((int) $line->artworkId);
        $change = fn (ChangeKind $kind, ?int $now = null): LineChange => new LineChange(
            $kind, $number, artworkId: $line->artworkId, wasCents: $now !== null ? $line->shownPriceCents : null, nowCents: $now,
        );

        if ($piece === null || ! $piece->isOnSite()) {
            return $change(ChangeKind::Unavailable);
        }

        // The piece's row was read under its lock, so its availability is
        // as it is now, and every hold changes it under that same lock
        // (App\Shop\PieceAvailability): that is what decides here at any
        // isolation level. The reservation is looked at as well, with a
        // plain read that may be a moment old; and behind both stands the
        // database's own rule, one live hold per original.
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

        if ($this->heldAndLetGoBy($source, $address, $piece->id)) {
            return $change(ChangeKind::HeldRecently);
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

        // Counted with a locking read under the print size's lock, taken
        // above: as things are now, at any isolation level.
        $left = $size->stock === null ? null : max(0, $size->stock - PrintStock::reservedUnderLock($size->id));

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
     * Whether this original was held a short while ago and let go unpaid,
     * by this visitor or from this network address
     * (`shop.holds.cooldown_minutes`).
     *
     * "Let go" is a page that closed unpaid: left to run out, or
     * cancelled by its buyer or by the studio. Not one the gateway
     * refused to open.
     *
     * **One cancellation of her own does not start the wait** (D-186):
     * she closed the page on purpose, the gateway confirmed it, and she
     * may have her piece again at once (changing her mind about the cart,
     * say). But only when that cancellation is the only letting go of
     * this piece, by her or from her address, in the longer look-back
     * (`shop.holds.exemption_lookback_minutes`). Counted over the wait
     * alone, the exemption renewed itself: cancel, hold again, keep it a
     * little longer than the wait, cancel, and the earlier cancellation
     * was already forgotten, so the piece could be held for ever without
     * one wait. Over the look-back, a second letting go starts the wait
     * like any other, and the exemption returns only after that long
     * with nothing else let go.
     */
    private function heldAndLetGoBy(?string $source, ?string $address, int $artworkId): bool
    {
        $minutes = (int) config('shop.holds.cooldown_minutes');

        if (($source === null && $address === null) || $minutes < 1) {
            return false;
        }

        $lookBack = max($minutes, (int) config('shop.holds.exemption_lookback_minutes'));

        $letGo = Reservation::query()
            ->where('artwork_id', $artworkId)
            ->where('state', ReservationState::Released)
            ->where('released_at', '>', now()->subMinutes($lookBack))
            ->whereHas('order', fn ($order) => $order
                ->where(function ($from) use ($source, $address): void {
                    // Never "where source_hash is null": an order that named nobody is nobody's.
                    $from->whereRaw('1 = 0');

                    if ($source !== null) {
                        $from->orWhere('source_hash', $source);
                    }

                    if ($address !== null) {
                        $from->orWhere('address_hash', $address);
                    }
                })
                // Let go: its page closed unpaid. Not one the gateway refused to open.
                ->whereHas('checkouts', fn ($checkout) => $checkout->where('state', CheckoutState::Closed)))
            ->with('order')
            ->orderByDesc('released_at')
            ->limit(2)
            ->get();

        if ($letGo->isEmpty() || $letGo[0]->released_at === null || $letGo[0]->released_at->lte(now()->subMinutes($minutes))) {
            // Nothing let go inside the wait itself.
            return false;
        }

        // The only letting go in the whole look-back, and she cancelled it
        // herself (not the studio, and not a page left to run out).
        return ! ($letGo->count() === 1 && $letGo[0]->order->cancelled_at !== null && $letGo[0]->order->cancelled_by === null);
    }

    /**
     * A piece from a series that is bought directly. Nothing is held for
     * it: it is made to order, so there is no stock and no single piece to
     * keep for the buyer, and no reservation is written. The series and
     * the style are read again, through the publication boundary, with
     * plain reads (there is nothing to lock: see SeriesOffer), and the
     * note is checked once more before anything is written or held.
     *
     * @return LineChange|array<string, mixed>
     */
    private function readFromSeries(int $number, LineRequest $line): LineChange|array
    {
        $change = fn (ChangeKind $kind, ?int $now = null): LineChange => new LineChange(
            $kind, $number, wasCents: $now !== null ? $line->shownPriceCents : null, nowCents: $now, seriesId: $line->seriesId,
        );

        $offer = SeriesOffer::read($this->catalog, (int) $line->seriesId, $line->seriesStyleId);

        if ($offer instanceof ChangeKind) {
            return $change($offer);
        }

        if ($line->quantity > SeriesOffer::maxQuantity()) {
            return $change(ChangeKind::Unavailable);
        }

        $note = CustomerNotes::tidy($line->customerNote);

        if (($refused = $offer->noteProblem($note)) !== null) {
            return $change($refused);
        }

        if ($line->shownPriceCents !== null && $line->shownPriceCents !== $offer->unitCents) {
            return $change(ChangeKind::PriceChanged, $offer->unitCents);
        }

        return [
            'kind' => OrderItemKind::MadeToOrder,
            'series_id' => $offer->series->id,
            'series_style_id' => $offer->style?->id,
            'title' => $offer->title(),
            'description' => $offer->description(),
            'options' => $offer->options(),
            'quantity' => $line->quantity,
            'unit_price_cents' => $offer->unitCents,
            'customer_note' => $note,
        ];
    }

    /**
     * Something made to order on terms settled beforehand (a quote).
     *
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
