<?php

namespace Tests\Feature\Shop;

use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Enums\OrderItemKind;
use App\Enums\OrderOrigin;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Enums\SalesMethod;
use App\Enums\SendingState;
use App\Enums\SeriesOrderMode;
use App\Models\Artwork;
use App\Models\Checkout;
use App\Models\Exceptions\PermanentDeletionException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentEvent;
use App\Models\Photograph;
use App\Models\PieceRequest;
use App\Models\PrintOption;
use App\Models\Quote;
use App\Models\Refund;
use App\Models\Reservation;
use App\Models\Series;
use App\Models\SeriesOption;
use App\Models\SeriesStyle;
use App\Models\Shipment;
use App\Payments\CheckoutFacts;
use App\Payments\CheckoutStatus;
use App\Payments\CustomerFacts;
use App\Payments\GatewayEvent;
use App\Payments\GatewayEventKind;
use App\Payments\RefusalCode;
use App\Photos\PhotoPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/**
 * The shop's records as rows: what the factories make, what each record
 * refuses, and the rules that are the database's own.
 */
class ShopModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_factory_makes_a_valid_row(): void
    {
        $models = [
            Series::class, SeriesStyle::class, SeriesOption::class, PieceRequest::class, Quote::class,
            Order::class, OrderItem::class, Reservation::class, Checkout::class, Refund::class, Shipment::class,
        ];

        foreach ($models as $model) {
            $this->assertInstanceOf($model, $model::factory()->create()->fresh(), $model);
        }

        $this->assertInstanceOf(OrderItem::class, OrderItem::factory()->ofPrint()->create()->fresh());
        $this->assertInstanceOf(OrderItem::class, OrderItem::factory()->madeToOrder()->create()->fresh());
        $this->assertInstanceOf(Reservation::class, Reservation::factory()->ofPrint()->create()->fresh());
        $this->assertInstanceOf(PieceRequest::class, PieceRequest::factory()->forSeries()->create()->fresh());
        $this->assertInstanceOf(Order::class, Order::factory()->fromQuote()->create()->fresh());
        $this->assertSame(PaymentState::Paid, Order::factory()->paid()->create()->fresh()?->payment_state);
        $this->assertInstanceOf(Photograph::class, Photograph::factory()->forSeries()->create()->fresh());
    }

    public function test_the_tables_of_the_plan_exist(): void
    {
        $tables = [
            'orders', 'order_items', 'reservations', 'checkouts', 'payment_events', 'refunds', 'shipments', 'order_item_shipment',
            'series', 'series_styles', 'series_options', 'photograph_series_style', 'requests', 'quotes',
            'fake_gateway_checkouts', 'fake_gateway_refunds', 'fake_gateway_messages', 'fake_gateway_scripts',
        ];

        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }

        $this->assertTrue(Schema::hasColumn('artworks', 'sales_method'));
        $this->assertTrue(Schema::hasColumn('photographs', 'series_id'));
        // Never "theme" for a made-to-order collection (D-171).
        foreach (['themes', 'commission_themes', 'theme_styles'] as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
    }

    // Sales method -----------------------------------------------------------

    public function test_a_piece_is_at_a_fixed_price_unless_told_otherwise_and_only_then_needs_a_price(): void
    {
        $piece = Artwork::factory()->create()->fresh();
        $this->assertSame(SalesMethod::FixedPrice, $piece->sales_method);
        $this->assertSame('fixed_price', DB::table('artworks')->where('id', $piece->id)->value('sales_method'));
        // A row written without the column, as every row before the shop was.
        $id = DB::table('artworks')->insertGetId(['title' => 'Before the shop', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(SalesMethod::FixedPrice, Artwork::query()->findOrFail($id)->sales_method);

        $this->assertFalse($piece->needsPrice(), 'not for sale: no price needed');
        $this->assertTrue(Artwork::factory()->available()->create()->needsPrice());
        $this->assertTrue(Artwork::factory()->available()->create()->canBeBought());
        $this->assertFalse(Artwork::factory()->sold()->create()->canBeBought());
        $this->assertFalse(Artwork::factory()->onHold()->create()->canBeBought());

        // Shown only: available to see, with no price, and not for the shop.
        $shown = Artwork::factory()->create(['availability' => Availability::Available, 'sales_method' => SalesMethod::DisplayOnly, 'price_cents' => null])->fresh();
        $this->assertSame(SalesMethod::DisplayOnly, $shown->sales_method);
        $this->assertSame(Availability::Available, $shown->availability);
        $this->assertFalse($shown->needsPrice());
        $this->assertFalse($shown->canBeBought());

        // Availability is what it was (D-178).
        $this->assertSame(['not_for_sale', 'available', 'on_hold', 'sold'], array_column(Availability::cases(), 'value'));
    }

    // Orders -----------------------------------------------------------------

    public function test_an_order_gets_a_number_to_say_aloud_and_a_secret_address(): void
    {
        $order = Order::factory()->create();

        $this->assertMatchesRegularExpression('/\A[1-9]\d{3}-\d{4}\z/', $order->number);
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{64}\z/', $order->public_token);
        $this->assertTrue(Str::isUuid($order->submission_key));
        $this->assertSame(OrderOrigin::Cart, $order->origin);
        $this->assertSame(PaymentState::Waiting, $order->payment_state);
        $this->assertSame('USD', $order->currency);
        $this->assertSame(0, $order->fresh()?->tax_cents);

        // Numbers are drawn at random, not counted.
        $numbers = Order::factory()->count(20)->create()->pluck('number');
        $this->assertCount(20, $numbers->unique());
        $this->assertNotSame($numbers->all(), $numbers->sort()->values()->all(), 'twenty numbers in rising order would be a sequence');

        // The token opens the order; anything else opens nothing.
        $this->assertTrue($order->is(Order::findByToken($order->public_token)));
        $this->assertNull(Order::findByToken(strtolower($order->public_token) === $order->public_token ? strtoupper($order->public_token) : strtolower($order->public_token)), 'compared exactly, letter case included');
        $this->assertNull(Order::findByToken($order->number));
        $this->assertNull(Order::findByToken(null));
        $this->assertNull(Order::findByToken(['x']));
        $this->assertNull(Order::findByToken(Str::random(64)));

        // Neither the token nor her private note is ever handed to a page.
        $this->assertArrayNotHasKey('public_token', $order->toArray());
        $this->assertArrayNotHasKey('studio_note', $order->toArray());
    }

    public function test_a_form_sent_twice_cannot_make_two_orders(): void
    {
        $key = (string) Str::uuid();
        Order::factory()->create(['submission_key' => $key]);

        $this->expectException(UniqueConstraintViolationException::class);
        Order::factory()->create(['submission_key' => $key]);
    }

    public function test_an_order_keeps_its_number_address_and_key_and_is_never_deleted(): void
    {
        $order = Order::factory()->create();

        foreach (['number' => '1111-2222', 'public_token' => Str::random(64), 'submission_key' => (string) Str::uuid()] as $column => $value) {
            try {
                $order->fresh()?->forceFill([$column => $value])->save();
                $this->fail("An order's {$column} was changed.");
            } catch (LogicException $e) {
                $this->assertStringContainsString('never change', $e->getMessage());
            }
        }

        try {
            $order->forceFill(['payment_state' => PaymentState::Paid])->save();
            $this->fail('An order was marked paid by a plain save.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('named methods', $e->getMessage());
        }

        try {
            $order->fresh()?->delete();
            $this->fail('An order was deleted.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('never deleted', $e->getMessage());
        }

        $this->assertSame(PaymentState::Waiting, $order->fresh()?->payment_state);
    }

    public function test_a_buyers_details_can_be_removed_without_breaking_the_order(): void
    {
        $order = Order::factory()->paid()->create();
        OrderItem::factory()->for($order)->create();
        Refund::factory()->for($order)->create();
        $this->assertSame('Ada Example', $order->fresh()?->name);

        $order->forceFill([...array_fill_keys(Order::BUYER_DETAILS, null), 'buyer_details_removed_at' => now()])->save();

        $order = Order::query()->with('items', 'refunds')->findOrFail($order->id);
        foreach (Order::BUYER_DETAILS as $column) {
            $this->assertNull($order->getAttribute($column), $column);
        }
        $this->assertNotNull($order->buyer_details_removed_at);
        // Everything else is as it was.
        $this->assertSame(PaymentState::Paid, $order->payment_state);
        $this->assertSame(12900, $order->total_cents);
        $this->assertCount(1, $order->items);
        $this->assertCount(1, $order->refunds);
        $this->assertTrue($order->is(Order::findByToken($order->public_token)));

        // The buyer is in no other table of the shop.
        foreach (['order_items', 'reservations', 'checkouts', 'payment_events', 'refunds', 'shipments'] as $table) {
            $this->assertSame([], array_values(array_intersect(Schema::getColumnListing($table), ['name', 'email', 'address', ...Order::BUYER_DETAILS])), $table);
        }
    }

    public function test_an_orders_refunds_and_sending_are_worked_out_from_their_own_rows(): void
    {
        $order = Order::factory()->paid()->create();
        $first = OrderItem::factory()->for($order)->create(['position' => 0]);
        $second = OrderItem::factory()->for($order)->madeToOrder()->create(['position' => 1]);

        $this->assertSame(SendingState::NotYet, $order->fresh()?->sendingState());

        $first->update(['sending_state' => SendingState::ToSend]);
        $second->update(['sending_state' => SendingState::ToSend]);
        $this->assertSame(SendingState::ToSend, $order->fresh()?->sendingState());

        // One item sent alone, in a parcel of its own (D-175, D-176).
        $parcel = Shipment::factory()->for($order)->create(['tracking_number' => 'TRACK123']);
        $parcel->items()->attach($first->id, ['quantity' => 1]);
        $first->update(['sending_state' => SendingState::Sent, 'sent_at' => now()]);
        $this->assertSame(SendingState::ToSend, $order->fresh()?->sendingState());
        $this->assertSame([$first->id], $parcel->items()->pluck('order_items.id')->all());
        $this->assertSame(1, $first->shipments()->count());

        // The other declined alone: what is left is all sent.
        $second->update(['declined_at' => now()]);
        $this->assertTrue($second->fresh()?->isDeclined());
        $this->assertSame(SendingState::Sent, $order->fresh()?->sendingState());

        // A second parcel for the same order is allowed.
        Shipment::factory()->for($order)->create();
        $this->assertSame(2, $order->shipments()->count());

        // Only refunds that went through count, and one may name an item.
        Refund::factory()->for($order)->create(['amount_cents' => 2500]);
        Refund::factory()->for($order)->create(['amount_cents' => 10000, 'order_item_id' => $second->id]);
        Refund::factory()->for($order)->create(['amount_cents' => 400, 'state' => RefundState::Failed]);
        $this->assertSame(12500, $order->refundedCents());
        $this->assertSame($second->id, $order->refunds()->whereNotNull('order_item_id')->firstOrFail()->item?->id);
    }

    public function test_the_same_refund_reported_twice_is_one_row_and_one_may_wait_for_its_reference(): void
    {
        $order = Order::factory()->paid()->create();
        Refund::factory()->for($order)->create(['gateway_reference' => 're_same']);

        // Room for a refund the studio asks for one day: a key, no reference yet (D-175).
        Refund::factory()->for($order)->create(['gateway_reference' => null, 'idempotency_key' => 'refund_key_1', 'state' => RefundState::Pending]);
        Refund::factory()->for($order)->create(['gateway_reference' => null, 'idempotency_key' => 'refund_key_2', 'state' => RefundState::Pending]);

        try {
            Refund::factory()->for($order)->create(['gateway_reference' => null, 'idempotency_key' => 'refund_key_1']);
            $this->fail('Two refunds share an idempotency key.');
        } catch (UniqueConstraintViolationException) {
        }

        $this->expectException(UniqueConstraintViolationException::class);
        Refund::factory()->for($order)->create(['gateway_reference' => 're_same']);
    }

    // Order items ------------------------------------------------------------

    public function test_an_item_keeps_what_was_bought_whatever_becomes_of_the_listing(): void
    {
        $piece = Artwork::factory()->published()->available(12000)->create(['title' => 'Heron']);
        $size = PrintOption::factory()->for($piece)->create(['label' => 'A4', 'price_cents' => 4500]);
        $photo = Photograph::factory()->for($piece)->create();
        $order = Order::factory()->create();

        $original = OrderItem::factory()->for($order)->create(['artwork_id' => $piece->id, 'title' => 'Heron', 'unit_price_cents' => 12000]);
        $print = OrderItem::factory()->for($order)->ofPrint($size, $photo, quantity: 2)->create();

        $this->assertSame(OrderItemKind::Print, $print->kind);
        $this->assertSame(9000, $print->lineTotalCents());
        $this->assertSame($photo->checksum_sha256, $print->photograph_checksum);

        // The listing changes, is trashed; the print size is removed for
        // good, as the studio's editor does; the photograph is removed.
        $piece->update(['title' => 'Grey heron', 'price_cents' => 99900]);
        $piece->delete();
        $photo->delete();
        PrintOption::query()->whereKey($size->id)->delete();

        $original = $original->fresh();
        $print = $print->fresh();
        $this->assertSame('Heron', $original->title);
        $this->assertSame(12000, $original->unit_price_cents);
        $this->assertTrue($original->artwork?->trashed(), 'still found, in the trash');
        $this->assertSame('A4', $print->description);
        $this->assertSame(4500, $print->unit_price_cents);
        $this->assertNull($print->print_option_id, 'the link is cleared, not a reason to refuse');
        $this->assertNull($print->printOption);
        // The exact reproduction can still be found (D-176).
        $this->assertTrue($print->photograph?->trashed());
        $this->assertSame($photo->checksum_sha256, $print->photograph_checksum);
        $this->assertSame($photo->source_path, Photograph::withTrashed()->where('checksum_sha256', $print->photograph_checksum)->value('source_path'));
    }

    public function test_what_an_item_says_was_bought_is_never_changed_or_deleted(): void
    {
        $item = OrderItem::factory()->madeToOrder()->create();

        foreach (['title' => 'Other', 'unit_price_cents' => 1, 'quantity' => 9, 'options' => ['x' => 'y'], 'description' => 'Other'] as $column => $value) {
            try {
                $item->fresh()?->forceFill([$column => $value])->save();
                $this->fail("An order item's {$column} was changed.");
            } catch (LogicException $e) {
                $this->assertStringContainsString('never changed', $e->getMessage());
            }
        }

        $this->expectException(LogicException::class);
        $item->delete();
    }

    // Reservations (the database's own rules) --------------------------------

    public function test_the_database_allows_one_held_or_taken_reservation_per_original(): void
    {
        $piece = Artwork::factory()->create();
        $held = Reservation::factory()->create(['artwork_id' => $piece->id]);
        $this->assertSame($piece->id, DB::table('reservations')->where('id', $held->id)->value('live_artwork_id'));

        // Not through the model, so nothing but the database can refuse.
        $second = fn () => DB::table('reservations')->insert([
            'order_id' => Order::factory()->create()->id, 'artwork_id' => $piece->id,
            'quantity' => 1, 'state' => 'held', 'close_after' => now()->addHour(),
        ]);

        $this->assertRefusedAsDuplicate($second);

        $this->assertTrue($held->take());
        $this->assertRefusedAsDuplicate($second);

        // Given back by hand, the piece can be held again; the old row stays.
        $this->assertTrue($held->giveBack());
        $this->assertNull(DB::table('reservations')->where('id', $held->id)->value('live_artwork_id'));
        $second();
        $this->assertSame(2, Reservation::query()->where('artwork_id', $piece->id)->count());
        $this->assertSame(1, Reservation::query()->where('artwork_id', $piece->id)->live()->count());

        // Any number of released ones, and of other pieces.
        foreach ([1, 2] as $earlier) {
            DB::table('reservations')->insert([
                'order_id' => $held->order_id, 'artwork_id' => $piece->id,
                'quantity' => 1, 'state' => 'released', 'close_after' => now()->subDay(),
            ]);
        }
        Reservation::factory()->count(2)->create();

        // And a state written behind the model's back is refused just the same.
        $this->assertRefusedAsDuplicate(fn () => DB::table('reservations')->where('artwork_id', $piece->id)->where('state', 'released')->limit(1)->update(['state' => 'taken']));
    }

    public function test_a_reservation_is_of_one_original_or_of_some_prints_never_both_or_neither(): void
    {
        $order = Order::factory()->create();
        $piece = Artwork::factory()->create();
        $size = PrintOption::factory()->create();
        $row = ['order_id' => $order->id, 'state' => 'held', 'close_after' => now()->addHour(), 'quantity' => 1];

        foreach ([
            'neither' => [],
            'both' => ['artwork_id' => $piece->id, 'print_option_id' => $size->id],
            'two of one original' => ['artwork_id' => $piece->id, 'quantity' => 2],
            'no prints at all' => ['print_option_id' => $size->id, 'quantity' => 0],
        ] as $case => $columns) {
            try {
                DB::table('reservations')->insert([...$row, ...$columns]);
                $this->fail("A reservation of {$case} was accepted.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('CONSTRAINT', $e->getMessage(), $case);
            }
        }

        DB::table('reservations')->insert([...$row, 'print_option_id' => $size->id, 'quantity' => 3]);
        // Several buyers may hold prints of one size at once.
        DB::table('reservations')->insert([...$row, 'print_option_id' => $size->id, 'quantity' => 2]);
        $this->assertSame(2, Reservation::query()->where('print_option_id', $size->id)->count());
    }

    public function test_a_reservation_changes_only_through_its_methods_and_is_never_deleted(): void
    {
        $reservation = Reservation::factory()->create();

        try {
            $reservation->forceFill(['state' => 'released'])->save();
            $this->fail('A reservation was released by a plain save.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('take(), release() and giveBack()', $e->getMessage());
        }

        $this->expectException(LogicException::class);
        $reservation->fresh()?->delete();
    }

    public function test_holds_whose_time_has_come_are_found_but_time_alone_releases_nothing(): void
    {
        $due = Reservation::factory()->create(['close_after' => now()->subMinute()]);
        Reservation::factory()->create(['close_after' => now()->addMinutes(10)]);
        Reservation::factory()->taken()->create(['close_after' => now()->subHour()]);
        Reservation::factory()->released()->create(['close_after' => now()->subHour()]);

        $this->assertSame([$due->id], Reservation::query()->dueToClose()->pluck('id')->all());

        $this->travel(2)->days();
        $this->assertSame('held', DB::table('reservations')->where('id', $due->id)->value('state'), 'nothing here acts on time');
    }

    // Checkouts --------------------------------------------------------------

    public function test_a_checkout_has_a_key_of_its_own_before_the_gateway_is_asked(): void
    {
        $checkout = Checkout::factory()->create();

        $this->assertMatchesRegularExpression('/\Aco_[a-z0-9]{40}\z/', $checkout->idempotency_key);
        $this->assertNull($checkout->gateway_reference);
        $this->assertNull($checkout->page_url);
        $this->assertSame([$checkout->id], Checkout::query()->starting()->pluck('id')->all());

        try {
            Checkout::factory()->create(['idempotency_key' => $checkout->idempotency_key]);
            $this->fail('Two checkouts share an idempotency key.');
        } catch (UniqueConstraintViolationException) {
        }

        $this->assertTrue($checkout->markOpen('ref_one', 'https://pay.example/one'));
        $other = Checkout::factory()->create();

        // One reference, one checkout; and a key is never rewritten.
        $this->assertRefusedAsDuplicate(fn () => DB::table('checkouts')->where('id', $other->id)->update(['gateway_reference' => 'ref_one']));

        $this->expectException(LogicException::class);
        $checkout->forceFill(['idempotency_key' => 'co_other'])->save();
    }

    public function test_the_database_allows_an_order_one_checkout_that_may_still_be_paid(): void
    {
        $order = Order::factory()->create();
        $first = Checkout::factory()->for($order)->create();

        $this->assertRefusedAsDuplicate(fn () => Checkout::factory()->for($order)->create());

        // Refused outright by the gateway: another attempt may follow.
        $this->assertTrue($first->markFailed(RefusalCode::Other));
        $second = Checkout::factory()->for($order)->create();
        $this->assertTrue($second->markOpen('ref_second', 'https://pay.example/second'));
        $this->assertRefusedAsDuplicate(fn () => Checkout::factory()->for($order)->create());

        // Paid: no further attempt, ever.
        $this->assertTrue($second->markPaid());
        $this->assertRefusedAsDuplicate(fn () => Checkout::factory()->for($order)->create());

        // Closed unpaid frees the order for another attempt.
        $elsewhere = Checkout::factory()->open()->create();
        $this->assertTrue($elsewhere->markClosed());
        $this->assertInstanceOf(Checkout::class, Checkout::factory()->for($elsewhere->order)->create());
    }

    public function test_open_checkouts_past_their_closing_time_are_found(): void
    {
        $past = Checkout::factory()->open()->create(['closes_at' => now()->subMinutes(10)]);
        Checkout::factory()->open()->create(['closes_at' => now()->addMinutes(20)]);
        Checkout::factory()->create(['closes_at' => now()->subMinutes(10)]);

        $this->assertSame([$past->id], Checkout::query()->openPast(now()->subMinutes(5))->pluck('id')->all());
        $this->assertSame([], Checkout::query()->openPast(now()->subMinutes(15))->pluck('id')->all());

        $past->touchChecked();
        $this->assertNotNull($past->fresh()?->last_checked_at);
    }

    // Messages from the gateway ----------------------------------------------

    public function test_a_message_is_stored_once_and_finished_only_when_applied(): void
    {
        $event = $this->event('evt_1', withBuyer: true);

        $stored = PaymentEvent::keep('fake', $event);
        $again = PaymentEvent::keep('fake', $event);

        $this->assertTrue($stored->is($again));
        $this->assertSame(1, PaymentEvent::query()->count());
        $this->assertFalse($again->isApplied(), 'known, and still to be applied');
        $this->assertSame([$stored->id], PaymentEvent::query()->unapplied()->pluck('id')->all());
        $this->assertSame(GatewayEventKind::CheckoutCompleted, $stored->kind);
        $this->assertSame('ref_1', $stored->reference);

        // The same identifier from another gateway is another message.
        PaymentEvent::keep('stripe', $event);
        $this->assertSame(2, PaymentEvent::query()->count());
        $this->assertRefusedAsDuplicate(fn () => DB::table('payment_events')->insert([
            'gateway' => 'fake', 'event_id' => 'evt_1', 'kind' => 'other', 'payload' => '{}', 'received_at' => now(),
        ]));

        $stored->noteFailure('The order could not be locked.');
        $this->assertSame(1, $stored->attempts);
        $this->assertSame('The order could not be locked.', $stored->last_error);
        $this->assertFalse($stored->isApplied());

        $this->assertTrue($stored->markApplied());
        $this->assertFalse($stored->markApplied(), 'applied once');
        $this->assertFalse($again->markApplied(), 'also from another copy of the row');
        $this->assertNull($stored->fresh()?->last_error);
        $this->assertSame(['stripe'], PaymentEvent::query()->unapplied()->pluck('gateway')->all());
    }

    public function test_a_stored_message_keeps_the_facts_and_nothing_about_the_buyer(): void
    {
        $stored = PaymentEvent::keep('fake', $this->event('evt_2', withBuyer: true));

        $facts = $stored->fresh()?->facts();
        $this->assertInstanceOf(CheckoutFacts::class, $facts);
        $this->assertSame('ref_1', $facts->reference);
        $this->assertSame(CheckoutStatus::Complete, $facts->status);
        $this->assertTrue($facts->paid);
        $this->assertSame([12000, 900, 0, 12900], [$facts->subtotalCents, $facts->shippingCents, $facts->taxCents, $facts->totalCents]);
        $this->assertSame('USD', $facts->currency);
        $this->assertSame('4827-1936', $facts->orderReference);
        $this->assertNull($facts->customer);

        $raw = (string) DB::table('payment_events')->where('id', $stored->id)->value('payload');
        foreach (['Ada', 'example.com', 'Example Street', 'Exampleville', '00000', 'customer', 'email', 'card'] as $private) {
            $this->assertStringNotContainsStringIgnoringCase($private, $raw);
        }

        // A message of a kind that states no facts is stored all the same.
        $other = PaymentEvent::keep('fake', new GatewayEvent('evt_3', GatewayEventKind::Other, null, null, CarbonImmutable::now()));
        $this->assertNull($other->facts());
        $this->assertNull($other->reference);
    }

    // Requests and quotes ----------------------------------------------------

    public function test_a_quote_is_its_own_copy_and_is_never_changed(): void
    {
        $series = Series::factory()->published()->create(['title' => 'Farmyard Animals', 'base_price_cents' => 8500]);
        $style = SeriesStyle::factory()->for($series)->create(['label' => 'Sheep']);
        $request = PieceRequest::factory()->forSeries($series)->create(['series_style_id' => $style->id]);

        $quote = new Quote([
            'request_id' => $request->id, 'title' => 'Farmyard Animals: Sheep', 'description' => 'A sheep on a flat stone.',
            'options' => [['group' => 'Size', 'label' => 'Large']], 'price_cents' => 9500,
            'conditions' => 'Ready in about three weeks.', 'valid_until' => now()->addDays(14),
        ]);
        $token = $quote->withToken();
        $quote->save();

        // The token is stored only as a hash, and finds the quote.
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{64}\z/', $token);
        $this->assertSame(hash('sha256', $token), $quote->token_hash);
        $this->assertStringNotContainsString($token, (string) json_encode(DB::table('quotes')->where('id', $quote->id)->first()));
        $this->assertArrayNotHasKey('token_hash', $quote->toArray());
        $this->assertTrue($quote->is(Quote::findByToken($token)));
        $this->assertNull(Quote::findByToken($quote->token_hash), 'the hash is not the token');
        $this->assertNull(Quote::findByToken('short'));
        $this->assertTrue($quote->isOpen());

        // The series changes and goes; the quote and the request do not.
        $series->update(['title' => 'Barnyard', 'base_price_cents' => 1]);
        $style->update(['label' => 'Ewe']);
        $series->delete();

        $quote = $quote->fresh();
        $this->assertSame(['Farmyard Animals: Sheep', 9500, 'Ready in about three weeks.'], [$quote->title, $quote->price_cents, $quote->conditions]);
        $this->assertSame([['group' => 'Size', 'label' => 'Large']], $quote->options);
        $this->assertSame('Sheep', $request->fresh()?->chosen['style']);
        $this->assertTrue($request->fresh()?->series?->trashed());

        foreach (['price_cents' => 1, 'description' => 'Other', 'conditions' => 'None', 'valid_until' => now()->addYear(), 'options' => null, 'title' => 'Other'] as $column => $value) {
            try {
                $quote->fresh()?->forceFill([$column => $value])->save();
                $this->fail("A quote's {$column} was changed.");
            } catch (LogicException $e) {
                $this->assertStringContainsString('never changed once written', $e->getMessage());
            }
        }

        try {
            $quote->withToken();
            $this->fail('A written quote was given another invitation.');
        } catch (LogicException) {
        }

        $this->assertFalse(Quote::factory()->pastItsDate()->create()->isOpen());
        $this->assertFalse(Quote::factory()->withdrawn()->create()->isOpen());

        $this->expectException(LogicException::class);
        $quote->delete();
    }

    public function test_the_database_allows_a_quote_one_order_that_is_paid_or_may_be(): void
    {
        $quote = Quote::factory()->create();
        $first = Order::factory()->fromQuote($quote)->create();
        $this->assertSame($quote->id, DB::table('orders')->where('id', $first->id)->value('live_quote_id'));

        $this->assertRefusedAsDuplicate(fn () => Order::factory()->fromQuote($quote)->create());

        // Its payment page is known closed unpaid: the invitation may be used again.
        $this->assertTrue($first->markNotCompleted());
        $this->assertNull(DB::table('orders')->where('id', $first->id)->value('live_quote_id'));
        $second = Order::factory()->fromQuote($quote)->create();

        // Paid, and even refunded afterwards, it stays the quote's one order.
        $this->assertTrue($second->markPaid());
        $this->assertRefusedAsDuplicate(fn () => Order::factory()->fromQuote($quote)->create());
        $this->assertTrue($second->markRefunded());
        $this->assertRefusedAsDuplicate(fn () => Order::factory()->fromQuote($quote)->create());

        $this->assertSame(2, $quote->orders()->count());
        $this->assertTrue($quote->is($second->quote));
        // Orders from carts are not held to any of this.
        Order::factory()->count(3)->create();
    }

    public function test_a_request_keeps_her_notes_to_herself_and_is_never_deleted(): void
    {
        $request = PieceRequest::factory()->create(['private_notes' => 'Asked twice before.']);

        $this->assertArrayNotHasKey('private_notes', $request->toArray());
        $this->assertSame([$request->id], PieceRequest::query()->waiting()->pluck('id')->all());
        $this->assertSame('A heron', $request->fresh()?->answers['subject']);
        Quote::factory()->for($request, 'request')->create();
        $this->assertSame(1, $request->quotes()->count());

        $this->expectException(LogicException::class);
        $request->delete();
    }

    // Series -----------------------------------------------------------------

    public function test_a_series_is_a_listing_like_a_piece(): void
    {
        $series = Series::factory()->create(['title' => 'Farmyard Animals']);

        $this->assertSame(ListingStatus::Draft, $series->status);
        $this->assertNull($series->slug);
        $this->assertSame(SeriesOrderMode::ApprovedFirst, $series->fresh()?->order_mode, 'the cautious way unless she says otherwise');
        $this->assertFalse($series->isOrderedDirectly());
        $this->assertTrue(Series::factory()->orderedDirectly()->create()->isOrderedDirectly());
        $this->assertSame(0, Series::query()->published()->count());

        $series->publish();
        $this->assertSame('farmyard-animals', $series->slug);
        $this->assertTrue($series->isOnSite());
        $this->assertSame([$series->id], Series::query()->published()->pluck('id')->all());
        $this->assertSame('farmyard-animals-2', Series::factory()->published()->create(['title' => 'Farmyard animals'])->slug);

        // The address and first-published time never change.
        $firstPublished = $series->published_at;
        $series->unpublish();
        $series->update(['title' => 'Barnyard']);
        $series->publish();
        $this->assertSame('farmyard-animals', $series->fresh()?->slug);
        $this->assertEquals($firstPublished, $series->fresh()?->published_at);
        $series->archive();
        $this->assertSame(ListingStatus::Archived, $series->status);
        $this->assertFalse($series->isOnSite());

        // The save contract's lock version, as on a piece.
        $version = $series->fresh()->lock_version;
        $series->update(['lead_time' => 'A month']);
        $this->assertSame($version + 1, $series->fresh()?->lock_version);
        $this->assertTrue(Schema::hasColumns('series', ['lock_version', 'last_save_id']));

        // Trashed, never deleted; and not published by a plain save.
        $series->delete();
        $this->assertTrue($series->fresh()?->trashed());
        $this->assertSame(0, Series::withTrashed()->published()->whereKey($series->id)->count());

        try {
            $series->forceDelete();
            $this->fail('A series was deleted for good.');
        } catch (PermanentDeletionException) {
            $this->assertSame(1, Series::withTrashed()->whereKey($series->id)->count());
        }

        $this->expectException(LogicException::class);
        Series::factory()->create()->forceFill(['status' => ListingStatus::Published])->save();
    }

    public function test_a_series_has_styles_and_choices_with_adjustments_either_way(): void
    {
        $series = Series::factory()->create();
        $sheep = SeriesStyle::factory()->for($series)->create(['label' => 'Sheep', 'sort_order' => 1, 'price_adjustment_cents' => 500]);
        $pig = SeriesStyle::factory()->for($series)->create(['label' => 'Pig', 'sort_order' => 0]);
        SeriesStyle::factory()->for($series)->inactive()->create(['label' => 'Goose', 'sort_order' => 2]);
        SeriesOption::factory()->for($series)->create(['group_label' => 'Size', 'label' => 'Small', 'price_adjustment_cents' => -1500]);
        SeriesOption::factory()->for($series)->create(['group_label' => 'Size', 'label' => 'Large', 'price_adjustment_cents' => 1500, 'sort_order' => 1]);
        SeriesOption::factory()->for($series)->create(['group_label' => 'Finish', 'label' => 'Small']);

        $this->assertSame(['Pig', 'Sheep', 'Goose'], $series->styles->pluck('label')->all());
        $this->assertSame(['Pig', 'Sheep'], $series->styles()->where('is_active', true)->pluck('label')->all());
        $this->assertSame(500, $sheep->fresh()?->price_adjustment_cents);
        $this->assertSame(0, $pig->fresh()?->price_adjustment_cents);
        $this->assertSame(-1500, $series->options()->where('label', 'Small')->where('group_label', 'Size')->value('price_adjustment_cents'));
        $this->assertTrue($series->is($sheep->series));

        try {
            SeriesStyle::factory()->for($series)->create(['label' => 'Sheep']);
            $this->fail('Two styles of one series share a label.');
        } catch (UniqueConstraintViolationException) {
        }

        $this->expectException(UniqueConstraintViolationException::class);
        SeriesOption::factory()->for($series)->create(['group_label' => 'Size', 'label' => 'Large']);
    }

    public function test_a_photograph_of_a_series_may_show_several_styles_without_a_second_file(): void
    {
        $series = Series::factory()->create();
        $all = Photograph::factory()->forSeries($series)->create(['position' => 0]);
        $sheepOnly = Photograph::factory()->forSeries($series)->create(['position' => 1]);
        $sheep = SeriesStyle::factory()->for($series)->create(['label' => 'Sheep']);
        $pig = SeriesStyle::factory()->for($series)->create(['label' => 'Pig']);

        // In the style's own order: its first is the main one (D-173).
        $sheep->photographs()->attach([$sheepOnly->id => ['position' => 0], $all->id => ['position' => 1]]);
        $pig->photographs()->attach($all->id, ['position' => 0]);

        $this->assertSame([$sheepOnly->id, $all->id], $sheep->photographs()->pluck('photographs.id')->all());
        $this->assertSame([$all->id], $pig->photographs()->pluck('photographs.id')->all());
        $this->assertSame(2, Photograph::query()->count(), 'no second row, so no second file');
        $this->assertSame(2, DB::table('photograph_series_style')->where('photograph_id', $all->id)->count());
        // The series' general photographs are all of them, in its own order.
        $this->assertSame([$all->id, $sheepOnly->id], $series->photographs()->pluck('id')->all());

        // A removed photograph leaves the style's list without being deleted.
        $sheepOnly->delete();
        $this->assertSame([$all->id], $sheep->photographs()->pluck('photographs.id')->all());

        $this->expectException(UniqueConstraintViolationException::class);
        $pig->photographs()->attach($all->id, ['position' => 5]);
    }

    public function test_a_photograph_belongs_to_exactly_one_piece_page_or_series(): void
    {
        $series = Series::factory()->create();
        $photo = Photograph::factory()->forSeries($series)->create();
        $piece = Artwork::factory()->create();

        $this->assertTrue($series->is($photo->fresh()?->owner()));
        $this->assertTrue($photo->belongsToOwner($series));
        $this->assertFalse($photo->belongsToOwner($piece));
        $this->assertSame('series_id', Photograph::ownerColumn($series));
        $this->assertSame('artwork_id', Photograph::ownerColumn($piece));
        $this->assertSame([$photo->id], Photograph::query()->of($series)->pluck('id')->all());
        $this->assertSame('series', $series->photoOwnerKind());

        foreach ([
            'two owners' => ['artwork_id' => $piece->id, 'series_id' => $series->id],
            'no owner' => ['artwork_id' => null, 'series_id' => null],
        ] as $case => $owners) {
            try {
                DB::table('photographs')->where('id', $photo->id)->update($owners);
                $this->fail("A photograph with {$case} was accepted.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('photographs_one_owner', $e->getMessage());
            }
        }

        // The database refuses to delete a series that has photographs.
        $this->expectException(QueryException::class);
        DB::table('series')->where('id', $series->id)->delete();
    }

    public function test_a_series_photographs_are_public_only_while_it_is_on_the_site(): void
    {
        $series = Series::factory()->create();
        $photo = Photograph::factory()->forSeries($series)->ready()->create();
        $publisher = app(PhotoPublisher::class);

        $this->assertFalse($publisher->shouldBePublic($photo->fresh()), 'a draft');

        $series->publish();
        $this->assertTrue($publisher->shouldBePublic($photo->fresh()));
        $this->assertFalse($publisher->shouldBePublic(Photograph::factory()->forSeries($series)->ready()->staged()->create()), 'staged until her Save');

        $series->archive();
        $this->assertFalse($publisher->shouldBePublic($photo->fresh()), 'hidden');

        $series->publish();
        $series->delete();
        $this->assertFalse($publisher->shouldBePublic($photo->fresh()), 'in the trash');
    }

    // ------------------------------------------------------------------------

    private function event(string $id, bool $withBuyer = false): GatewayEvent
    {
        return new GatewayEvent(
            id: $id,
            kind: GatewayEventKind::CheckoutCompleted,
            reference: 'ref_1',
            facts: new CheckoutFacts(
                reference: 'ref_1', status: CheckoutStatus::Complete, paid: true,
                subtotalCents: 12000, shippingCents: 900, taxCents: 0, totalCents: 12900,
                currency: 'USD', orderReference: '4827-1936',
                customer: $withBuyer ? new CustomerFacts('ada.example@example.com', 'Ada Example', 'Ada Example', '1 Example Street', null, 'Exampleville', 'IL', '00000', 'US') : null,
            ),
            occurredAt: CarbonImmutable::now(),
        );
    }

    private function assertRefusedAsDuplicate(callable $write): void
    {
        try {
            $write();
            $this->fail('The database accepted what its unique index should refuse.');
        } catch (UniqueConstraintViolationException $e) {
            $this->assertSame(1062, $e->errorInfo[1] ?? null);
            $this->assertStringContainsString('_unique', $e->getMessage());
        }
    }
}
