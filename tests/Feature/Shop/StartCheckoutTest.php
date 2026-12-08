<?php

namespace Tests\Feature\Shop;

use App\Enums\Availability;
use App\Enums\CheckoutState;
use App\Enums\OrderItemKind;
use App\Enums\OrderOrigin;
use App\Enums\PaymentState;
use App\Enums\ReservationState;
use App\Enums\SalesMethod;
use App\Enums\SettingKey;
use App\Events\Shop\OrderNotCompleted;
use App\Models\Artwork;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Photograph;
use App\Models\Reservation;
use App\Payments\Fake\FakeGateway;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Payments\Fake\ProcessStopped;
use App\Payments\RefusalCode;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\CheckoutSubmission;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\Opening;
use App\Shop\Checkout\StartCheckout;
use App\Shop\Checkout\StartStatus;
use App\Shop\PrintStock;
use App\Shop\ShopAddresses;
use App\Support\SiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * Placing an order and starting its checkout (plan section 5, "Starting"
 * and "When step 3 or 4 fails"; the rows of section 7 about a form sent
 * twice, a gateway that does not answer, an application that stops, and a
 * cart that went stale).
 *
 * Every gateway call these tests cause is refused by the fake gateway if a
 * database transaction of the shop's is open (RunsTheShop::openTheShop()).
 */
class StartCheckoutTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop(shippingCents: 1500);
    }

    public function test_pressing_pay_writes_the_order_holds_what_it_names_and_opens_a_payment_page(): void
    {
        $fox = $this->pieceForSale(12000, ['title' => 'Sleeping fox', 'medium' => 'Acrylic', 'support' => 'Stone', 'dimensions' => '8 x 6 cm']);
        $owl = $this->pieceForSale(30000, ['title' => 'Owl']);
        $size = $this->printOf($owl, 4500, stock: 5, label: 'A4');
        $picture = Photograph::query()->where('artwork_id', $owl->id)->firstOrFail();

        $start = $this->pressPay([LineRequest::original($fox->id, 12000), LineRequest::print($size->id, 2, 4500)], shownShippingCents: 1500);

        $this->assertSame(StartStatus::PayAt, $start->status);
        $order = $start->order?->fresh();
        $this->assertNotNull($order);

        // The order: its own amounts, waiting, with no buyer yet.
        $this->assertSame([OrderOrigin::Cart, PaymentState::Waiting, 21000, 1500, 0, 22500, 'USD'], [
            $order->origin, $order->payment_state, $order->subtotal_cents, $order->shipping_cents, $order->tax_cents, $order->total_cents, $order->currency,
        ]);
        $this->assertNull($order->email);
        $this->assertNull($order->shipping_line1);

        // Its lines: its own copy of every title and price.
        [$original, $print] = $order->items()->get()->all();
        $this->assertSame([OrderItemKind::Original, $fox->id, 'Sleeping fox', 'Original. Acrylic, Stone, 8 x 6 cm', 1, 12000], [
            $original->kind, $original->artwork_id, $original->title, $original->description, $original->quantity, $original->unit_price_cents,
        ]);
        $this->assertSame([OrderItemKind::Print, $owl->id, $size->id, 'Owl', 'Print, A4', 2, 4500], [
            $print->kind, $print->artwork_id, $print->print_option_id, $print->title, $print->description, $print->quantity, $print->unit_price_cents,
        ]);
        // A print names the photograph it reproduces, by row and by the checksum of its source.
        $this->assertSame([$picture->id, $picture->checksum_sha256], [$print->photograph_id, $print->photograph_checksum]);
        $this->assertNull($original->photograph_id);

        // What it holds, until the page's closing time and a margin.
        $holds = $order->reservations()->get();
        $this->assertSame([[$fox->id, null, 1, 'held'], [null, $size->id, 2, 'held']], $holds->map(
            fn (Reservation $hold) => [$hold->artwork_id, $hold->print_option_id, $hold->quantity, $hold->state->value],
        )->all());
        $checkout = $this->checkoutOf($order);
        $this->assertTrue($holds[0]->close_after->equalTo($checkout->closes_at->addMinutes(5)));

        // The original is on hold, in the one place the site reads it; the
        // stock number of the print size is not counted down.
        $this->assertSame(Availability::OnHold, $fox->refresh()->availability);
        $this->assertSame(Availability::Available, $owl->refresh()->availability);
        $this->assertSame(5, $size->refresh()->stock);
        $this->assertSame(2, PrintStock::reserved($size->id));

        // The checkout is open at the fake gateway, for exactly this order.
        $this->assertSame([CheckoutState::Open, 'fake'], [$checkout->state, $checkout->gateway]);
        $this->assertSame($checkout->page_url, $start->payAt);
        $facts = Control::factsOf((string) $checkout->gateway_reference);
        $this->assertSame([$order->number, 21000, 1500, 'USD', false], [
            $facts?->orderReference, $facts?->subtotalCents, $facts?->shippingCents, $facts?->currency, $facts?->paid,
        ]);
        $page = DB::table('fake_gateway_checkouts')->where('reference', $checkout->gateway_reference)->first();
        $this->assertSame($checkout->idempotency_key, $page?->idempotency_key);
        $this->assertSame('US', $page?->allowed_country);
        $this->assertSame(ShopAddresses::order($order), $page?->success_url);
        $this->assertSame('https://shop.example.test/order/'.$order->public_token, $page?->success_url);
        $this->assertSame('https://shop.example.test/cart', $page?->cancel_url);
        $this->assertTrue($checkout->closes_at->equalTo($page?->closes_at));
        $this->assertEqualsWithDelta(35 * 60, now()->diffInSeconds($checkout->closes_at), 2);
    }

    // Section 7: "The checkout form is sent twice" ----------------------------

    public function test_the_checkout_form_sent_twice_finds_the_same_order_with_one_hold_and_one_checkout(): void
    {
        $piece = $this->pieceForSale();
        $key = (string) Str::uuid();

        $first = $this->pressPay([LineRequest::original($piece->id)], $key);
        // The second press, and one in capitals, and one that says something else entirely.
        $second = $this->pressPay([LineRequest::original($piece->id)], $key);
        $third = $this->pressPay([LineRequest::original($this->pieceForSale()->id)], Str::upper($key));

        foreach ([$second, $third] as $again) {
            $this->assertSame(StartStatus::PayAt, $again->status);
            $this->assertSame($first->order?->id, $again->order?->id);
            $this->assertSame($first->payAt, $again->payAt);
        }

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, OrderItem::query()->count());
        $this->assertSame(1, Reservation::query()->count());
        $this->assertSame(1, Checkout::query()->count());
        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count());
    }

    public function test_the_form_sent_again_goes_on_from_wherever_the_order_is(): void
    {
        $key = (string) Str::uuid();
        $piece = $this->pieceForSale();
        $order = $this->pressPay([LineRequest::original($piece->id)], $key)->order;
        $this->assertNotNull($order);
        $again = fn () => $this->pressPay([LineRequest::original($piece->id)], $key);

        // The page's time has come: it is not offered again.
        $this->travel(36)->minutes();
        $this->assertSame(StartStatus::SeeOrder, $again()->status);
        $this->travelBack();

        // Paid: her order's own page.
        $this->deliver(Control::pay($this->referenceOf($order)))->assertOk();
        $paid = $again();
        $this->assertSame([StartStatus::SeeOrder, $order->id, null], [$paid->status, $paid->order?->id, $paid->payAt]);

        // Closed unpaid: a new attempt is a new form.
        $other = $this->pieceForSale();
        $otherKey = (string) Str::uuid();
        $unpaid = $this->pressPay([LineRequest::original($other->id)], $otherKey)->order;
        $this->assertNotNull($unpaid);
        $this->deliver(Control::expire($this->referenceOf($unpaid)))->assertOk();
        $this->assertSame(StartStatus::NotCompleted, $this->pressPay([LineRequest::original($other->id)], $otherKey)->status);
        $this->assertSame(StartStatus::PayAt, $this->pressPay([LineRequest::original($other->id)])->status);
    }

    // Section 7: "A price changes, or a piece leaves the site, while it is in a cart"

    public function test_when_anything_changed_since_the_cart_was_filled_nothing_is_ordered_and_she_is_told_what(): void
    {
        $cheaper = $this->pieceForSale(12000);
        $left = $this->pieceForSale();
        $trashed = $this->pieceForSale();
        $notForSale = $this->pieceForSale();
        $shownOnly = $this->pieceForSale();
        $sold = $this->pieceForSale();
        $withPrints = $this->pieceForSale();
        $dearer = $this->printOf($withPrints, 4500, label: 'A4');
        $withdrawn = $this->printOf($withPrints, 4500, label: 'A3');
        $fine = $this->pieceForSale();

        $cheaper->update(['price_cents' => 9000]);
        $left->unpublish();
        $trashed->delete();
        $notForSale->update(['availability' => Availability::NotForSale]);
        $shownOnly->update(['sales_method' => SalesMethod::DisplayOnly]);
        $sold->update(['availability' => Availability::Sold]);
        $dearer->update(['price_cents' => 5000]);
        $withdrawn->update(['is_active' => false]);
        app(SiteSettings::class)->set(SettingKey::ShippingFlatCents, 2000);

        $start = $this->pressPay([
            LineRequest::original($cheaper->id, 12000),
            LineRequest::original($left->id, 12000),
            LineRequest::original($trashed->id, 12000),
            LineRequest::original($notForSale->id, 12000),
            LineRequest::original($shownOnly->id, 12000),
            LineRequest::original($sold->id, 12000),
            LineRequest::print($dearer->id, 1, 4500),
            LineRequest::print($withdrawn->id, 1, 4500),
            LineRequest::original(987654321, 100),
            LineRequest::print(987654321, 1, 100),
            LineRequest::original($fine->id, 12000),
        ], shownShippingCents: 1500);

        $this->assertSame(StartStatus::Changed, $start->status);
        $this->assertNull($start->order);
        $this->assertSame([
            ['price_changed', 0, 12000, 9000],
            ['unavailable', 1, null, null],
            ['unavailable', 2, null, null],
            ['unavailable', 3, null, null],
            ['unavailable', 4, null, null],
            ['sold', 5, null, null],
            ['price_changed', 6, 4500, 5000],
            ['unavailable', 7, null, null],
            ['unavailable', 8, null, null],
            ['unavailable', 9, null, null],
            ['shipping_changed', null, 1500, 2000],
        ], array_map(fn ($change) => [$change->kind->value, $change->line, $change->wasCents, $change->nowCents], $start->changes));
        $this->assertSame($cheaper->id, $start->changes[0]->toArray()['artwork_id']);
        $this->assertSame($dearer->id, $start->changes[6]->toArray()['print_option_id']);

        // Nothing at all was written, held or asked of the gateway: not
        // even for the one line that was fine.
        foreach (['orders', 'order_items', 'reservations', 'checkouts', 'fake_gateway_checkouts'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame(Availability::Available, $fine->refresh()->availability);

        // Shown the prices as they now are, she can buy.
        $this->assertSame(StartStatus::PayAt, $this->pressPay([LineRequest::original($cheaper->id, 9000)], shownShippingCents: 2000)->status);
    }

    public function test_a_piece_someone_else_holds_or_has_bought_is_refused_and_a_print_only_while_enough_are_left(): void
    {
        $piece = $this->pieceForSale();
        $size = $this->printOf($this->pieceForSale(), stock: 3);
        $first = $this->orderAtThePaymentPage(LineRequest::original($piece->id), LineRequest::print($size->id, 2));

        // Held by the first buyer.
        $second = $this->pressPay([LineRequest::original($piece->id), LineRequest::print($size->id, 2)]);
        $this->assertSame(StartStatus::Changed, $second->status);
        $this->assertSame([['being_bought', null], ['fewer_left', 1]], array_map(fn ($change) => [$change->kind->value, $change->left], $second->changes));
        $this->assertSame(StartStatus::PayAt, $this->pressPay([LineRequest::print($size->id, 1)])->status);
        $this->assertSame([ChangeKind::SoldOut, 0], [($none = $this->pressPay([LineRequest::print($size->id, 1)])->changes[0])->kind, $none->left]);

        // The reservation decides even if the availability said otherwise.
        DB::table('artworks')->where('id', $piece->id)->update(['availability' => 'available']);
        $this->assertSame(ChangeKind::BeingBought, $this->pressPay([LineRequest::original($piece->id)])->changes[0]->kind);

        // Bought.
        $this->deliver(Control::pay($this->referenceOf($first)))->assertOk();
        $this->assertSame(ChangeKind::Sold, $this->pressPay([LineRequest::original($piece->id)])->changes[0]->kind);
        DB::table('artworks')->where('id', $piece->id)->update(['availability' => 'available']);
        $this->assertSame(ChangeKind::Sold, $this->pressPay([LineRequest::original($piece->id)])->changes[0]->kind);

        $this->assertSame(1, Reservation::query()->where('artwork_id', $piece->id)->count());
    }

    public function test_the_databases_own_rule_is_the_last_guard_and_undoes_the_whole_order(): void
    {
        $piece = $this->pieceForSale();
        $theirs = Order::factory()->create();
        $slipped = false;

        // Another buyer's hold appears after the check and before this
        // buyer's own is written: something no code path allows, done here
        // behind the code's back.
        Reservation::creating(function (Reservation $hold) use ($piece, $theirs, &$slipped): void {
            if (! $slipped && $hold->order_id !== $theirs->id) {
                $slipped = true;
                DB::table('reservations')->insert([
                    'order_id' => $theirs->id, 'artwork_id' => $piece->id, 'quantity' => 1, 'state' => 'held',
                    'close_after' => now()->addMinutes(40), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $start = $this->pressPay([LineRequest::original($piece->id)]);

        $this->assertTrue($slipped);
        $this->assertSame(StartStatus::Changed, $start->status);
        $this->assertSame([ChangeKind::BeingBought, 0, $piece->id], [$start->changes[0]->kind, $start->changes[0]->line, $start->changes[0]->artworkId]);
        // Her order, its line and its checkout were undone with the hold
        // that was refused; and so was the hold that slipped in, being part
        // of the same transaction here.
        $this->assertSame([$theirs->id], Order::query()->pluck('id')->all());
        $this->assertSame(0, OrderItem::query()->count());
        $this->assertSame(0, Checkout::query()->count());
        $this->assertSame(0, DB::table('fake_gateway_checkouts')->count());
    }

    // Section 7: "The shop is turned off after checkout has started" ----------

    public function test_the_shop_turned_off_stops_new_orders_and_honours_a_checkout_that_has_started(): void
    {
        $key = (string) Str::uuid();
        $piece = $this->pieceForSale();
        $order = $this->pressPay([LineRequest::original($piece->id)], $key)->order;
        $this->assertNotNull($order);

        app(SiteSettings::class)->set(SettingKey::ShopEnabled, false);

        // Nobody new.
        $new = $this->pressPay([LineRequest::original($this->pieceForSale()->id)]);
        $this->assertSame([StartStatus::Changed, ChangeKind::ShopClosed], [$new->status, $new->changes[0]->kind]);
        $this->assertSame(1, Order::query()->count());

        // The same form again still leads to its payment page, and the
        // payment is taken: the order has its own copy of everything.
        $this->assertSame(StartStatus::PayAt, $this->pressPay([LineRequest::original($piece->id)], $key)->status);
        $this->deliver(Control::pay($this->referenceOf($order)))->assertOk();
        $this->assertSame(PaymentState::Paid, $order->fresh()?->payment_state);
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);
    }

    public function test_a_site_that_cannot_take_payment_orders_nothing(): void
    {
        $piece = $this->pieceForSale();

        config(['shop.gateway' => 'stripe']);
        $this->assertSame(StartStatus::CannotTakePayment, $this->pressPay([LineRequest::original($piece->id)])->status);

        config(['shop.gateway' => 'fake']);
        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->assertSame(StartStatus::CannotTakePayment, $this->pressPay([LineRequest::original($piece->id)])->status);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
    }

    // Section 5, "When step 3 or 4 fails"; section 7 ---------------------------

    public function test_a_gateway_that_refuses_outright_fails_the_checkout_and_gives_up_what_was_held(): void
    {
        Event::fake([OrderNotCompleted::class]);
        $piece = $this->pieceForSale();
        $size = $this->printOf($this->pieceForSale(), stock: 1);
        $key = (string) Str::uuid();
        Control::script('open', Control::REFUSE);

        $start = $this->pressPay([LineRequest::original($piece->id), LineRequest::print($size->id)], $key);

        $this->assertSame(StartStatus::NotCompleted, $start->status);
        $order = $start->order?->fresh();
        $this->assertNotNull($order);
        $checkout = $this->checkoutOf($order);
        $this->assertSame([CheckoutState::Failed, null, RefusalCode::Other], [$checkout->state, $checkout->gateway_reference, $checkout->failure_code]);
        // What the gateway said is in no column of the checkout.
        $this->assertStringNotContainsString('told to refuse', (string) json_encode($checkout->getAttributes()));
        $this->assertSame(PaymentState::NotCompleted, $order->payment_state);
        $this->assertSame(['released', 'released'], $order->reservations()->pluck('state')->map(fn (ReservationState $state) => $state->value)->all());
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->assertSame(0, PrintStock::reserved($size->id));
        $this->assertSame(0, DB::table('fake_gateway_checkouts')->count());
        Event::assertDispatchedTimes(OrderNotCompleted::class, 1);

        // The same form again says the same; a new form can buy.
        $this->assertSame(StartStatus::NotCompleted, $this->pressPay([LineRequest::original($piece->id)], $key)->status);
        $this->assertSame(StartStatus::PayAt, $this->pressPay([LineRequest::original($piece->id), LineRequest::print($size->id)])->status);
    }

    /**
     * Section 7: "The gateway times out or answers ambiguously while a
     * page is being made". Whether or not a page was made, the visitor's
     * retry asks with the same key and there is one page in the end.
     */
    public function test_a_gateway_that_does_not_answer_leaves_the_checkout_starting_and_her_retry_finds_the_one_page(): void
    {
        foreach ([[Control::NO_ANSWER, 0], [Control::UNKNOWN_AFTER_MAKING, 1]] as [$behaviour, $pagesMade]) {
            Control::reset();
            $piece = $this->pieceForSale();
            $key = (string) Str::uuid();
            Control::script('open', $behaviour);

            $start = $this->pressPay([LineRequest::original($piece->id)], $key);

            $this->assertSame(StartStatus::TryAgain, $start->status, $behaviour);
            $order = $start->order;
            $this->assertNotNull($order);
            $checkout = $this->checkoutOf($order);
            $this->assertSame([CheckoutState::Starting, null], [$checkout->state, $checkout->gateway_reference]);
            $this->assertNotNull($checkout->last_checked_at);
            // Kept: a page may exist.
            $this->assertSame(PaymentState::Waiting, $order->fresh()?->payment_state);
            $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());
            $this->assertSame(Availability::OnHold, $piece->refresh()->availability);
            $this->assertSame($pagesMade, DB::table('fake_gateway_checkouts')->count());
            // Nobody else gets the piece meanwhile.
            $this->assertSame(ChangeKind::BeingBought, $this->pressPay([LineRequest::original($piece->id)])->changes[0]->kind);

            $retry = $this->pressPay([LineRequest::original($piece->id)], $key);

            $this->assertSame([StartStatus::PayAt, $order->id], [$retry->status, $retry->order?->id]);
            $this->assertSame(1, DB::table('fake_gateway_checkouts')->count(), 'Never a second page.');
            $page = DB::table('fake_gateway_checkouts')->first();
            $this->assertSame([$checkout->idempotency_key, $page?->reference], [$page?->idempotency_key, $this->referenceOf($order)]);
            $this->assertSame(1, Checkout::query()->where('order_id', $order->id)->count());
        }
    }

    /**
     * Section 7: "The application stops after the page is made and before
     * it is recorded".
     */
    public function test_the_application_stopping_after_the_page_is_made_is_recovered_with_the_key(): void
    {
        $piece = $this->pieceForSale();
        $key = (string) Str::uuid();
        Control::script('open', Control::STOP_AFTER_MAKING);

        try {
            $this->pressPay([LineRequest::original($piece->id)], $key);
            $this->fail('The application was to stop.');
        } catch (ProcessStopped) {
        }

        // A page exists that the site has no reference for; the order, its
        // hold and a "starting" checkout with its key were committed before.
        $order = Order::query()->where('submission_key', $key)->firstOrFail();
        $checkout = $this->checkoutOf($order);
        $page = DB::table('fake_gateway_checkouts')->first();
        $this->assertSame([CheckoutState::Starting, null], [$checkout->state, $checkout->gateway_reference]);
        $this->assertSame($checkout->idempotency_key, $page?->idempotency_key);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());

        // Asked again with the key, by anyone: the same page, now recorded.
        $this->assertSame(Opening::Opened, app(StartCheckout::class)->open($order, $checkout));
        $this->assertSame([CheckoutState::Open, $page?->reference, $page?->url], [
            $checkout->fresh()?->state, $checkout->fresh()?->gateway_reference, $checkout->fresh()?->page_url,
        ]);
        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count());
        $this->assertSame($page?->url, $this->pressPay([LineRequest::original($piece->id)], $key)->payAt);
    }

    public function test_two_requests_for_the_same_starting_checkout_both_ask_the_gateway_and_get_one_page(): void
    {
        Control::script('open', Control::NO_ANSWER);
        $order = $this->pressPay([LineRequest::original($this->pieceForSale()->id)])->order;
        $this->assertNotNull($order);
        // Each request read the checkout while it was still "starting".
        $one = $this->checkoutOf($order);
        $two = $this->checkoutOf($order);
        $start = app(StartCheckout::class);

        $this->assertSame(Opening::Opened, $start->open($order, $one));
        $recorded = $this->referenceOf($order);
        $this->assertSame(Opening::Opened, $start->open($order, $two));

        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count());
        $this->assertSame($recorded, $this->referenceOf($order));
        $this->assertSame(StartStatus::PayAt, $start->advance($order)->status);
    }

    public function test_what_the_gateway_is_asked_is_the_same_every_time_it_is_asked(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id), LineRequest::print($this->printOf($piece)->id, 3));
        $checkout = $this->checkoutOf($order);
        $first = app(StartCheckout::class)->request($order, $checkout);

        // Later, from another process, under another name for the site in
        // the request, after the listing and the shipping rate changed.
        $this->travel(20)->minutes();
        $piece->update(['title' => 'Renamed', 'price_cents' => 1]);
        app(SiteSettings::class)->set(SettingKey::ShippingFlatCents, 9900);
        url()->forceRootUrl('https://someone-elses-name.example');
        $again = app(StartCheckout::class)->request(Order::query()->findOrFail($order->id), Checkout::query()->findOrFail($checkout->id));

        $this->assertSame($first->fingerprint(), $again->fingerprint());
        $this->assertSame([$checkout->idempotency_key, $order->number, 1500], [$again->idempotencyKey, $again->orderReference, $again->shippingCents]);
        $this->assertStringStartsWith('https://shop.example.test/order/', $again->successUrl);
        url()->forceRootUrl(null);
    }

    public function test_the_gateway_is_never_called_with_a_transaction_open(): void
    {
        // The guard is real: the fake gateway refuses a call made one
        // transaction deeper than these tests run at…
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));

        try {
            DB::transaction(fn () => app(StartCheckout::class)->open($order, Checkout::factory()->create(['order_id' => Order::factory()->create()->id])));
            $this->fail('The gateway was called with a transaction open.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('transaction open', $e->getMessage());
        }

        // Remembered too, for callers that swallow the refusal; this one
        // was on purpose, so it is taken off the list every shop test
        // checks at its end (RunsTheShop).
        $this->assertCount(1, FakeGateway::transactionViolations());
        FakeGateway::forgetTransactionViolations();

        // …and with it in force, a whole purchase goes through.
        $this->assertSame(DB::transactionLevel(), config('shop.fake.max_transaction_level'));
        $this->deliver(Control::pay($this->referenceOf($order)))->assertOk();
        $this->assertSame(PaymentState::Paid, $order->fresh()?->payment_state);
    }

    public function test_a_line_made_to_order_keeps_its_terms_and_the_buyers_note_and_holds_nothing(): void
    {
        $start = $this->pressPay([LineRequest::madeToOrder(
            'Painted stone, your pet', 8000, 2,
            description: 'Small, from your photograph',
            options: ['size' => 'Small'],
            customerNote: '<b>Rex</b> has one white ear',
        )]);

        $this->assertSame(StartStatus::PayAt, $start->status);
        $item = $start->order?->items()->firstOrFail();
        $this->assertSame([OrderItemKind::MadeToOrder, 'Painted stone, your pet', 2, 8000, ['size' => 'Small'], '<b>Rex</b> has one white ear'], [
            $item?->kind, $item?->title, $item?->quantity, $item?->unit_price_cents, $item?->options, $item?->customer_note,
        ]);
        $this->assertSame(17500, $start->order?->total_cents);
        $this->assertSame(0, Reservation::query()->count());
    }

    public function test_a_submission_that_is_malformed_is_the_callers_mistake(): void
    {
        $key = (string) Str::uuid();

        foreach ([
            fn () => new CheckoutSubmission('not-a-key', [LineRequest::original(1)]),
            fn () => new CheckoutSubmission($key, []),
            fn () => new CheckoutSubmission($key, array_fill(0, 51, LineRequest::madeToOrder('Stone', 100))),
            fn () => new CheckoutSubmission($key, [LineRequest::original(1), LineRequest::original(1)]),
            fn () => new CheckoutSubmission($key, [LineRequest::print(1), LineRequest::print(1, 2)]),
            fn () => new CheckoutSubmission($key, [LineRequest::original(1)], origin: OrderOrigin::Quote),
            fn () => LineRequest::print(1, 0),
            fn () => LineRequest::print(1, 100),
            fn () => LineRequest::original(1, -1),
            fn () => LineRequest::madeToOrder(' ', 100),
            fn () => LineRequest::madeToOrder('Stone', 0),
        ] as $number => $make) {
            try {
                $make();
                $this->fail("Malformed submission {$number} was accepted.");
            } catch (InvalidArgumentException) {
            }
        }

        // A print of a piece with no photograph on the site reproduces nothing.
        $bare = Artwork::factory()->available()->published()->create();
        $this->assertSame(ChangeKind::Unavailable, $this->pressPay([LineRequest::print($this->printOf($bare)->id)])->changes[0]->kind);
    }
}
