<?php

namespace Tests\Feature\Shop;

use App\Enums\Availability;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\ReservationState;
use App\Events\Shop\OrderNotCompleted;
use App\Events\Shop\OrderPaid;
use App\Models\Artwork;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentEvent;
use App\Models\Reservation;
use App\Payments\Fake\FakeGateway;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Checkout\Applied;
use App\Shop\Checkout\ApplyPayment;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\CheckoutStart;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\Reconcile;
use App\Shop\Checkout\StartStatus;
use App\Shop\PrintStock;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Shop\CommitsItsData;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * The shop's own code with two things happening at once (plan section 7),
 * the second on a database connection of its own, as
 * SaveWhilePhotoSizesAreMadeTest has the queue on one. OneBuyerAtATimeTest
 * shows the database's part; these show the services on top of it.
 *
 * One process cannot truly run two requests at the same instant. What it
 * can do is stop one of them half way: "the first" runs the shop's real
 * code on the second connection inside a transaction that is left open
 * (midway()), so that it holds every lock it took and nothing it wrote can
 * be seen yet; "the second" then runs on the first connection and must
 * wait. Here it is given one second and gives up (error 1205); a real
 * request waits until the first commits, and then finds what the test
 * finds when it asks again after the commit. For the moments that cannot
 * be staged that way (a second request committing between two statements
 * of the first), the other request is made to act at exactly that point.
 *
 * The tests do not run inside the usual test transaction, commit their
 * data, and empty the tables they used afterwards. The fake gateway is
 * held to "no call inside a transaction" at depth 0 throughout.
 */
class CheckoutUnderConcurrencyTest extends TestCase
{
    use CommitsItsData;
    use RefreshDatabase;
    use RunsTheShop;

    private string $usual;

    /**
     * @return list<string>
     */
    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCommittedData(['settings', 'artworks', 'print_options', 'orders', 'reservations', 'checkouts', 'payment_events', 'fake_gateway_checkouts']);
        $this->usual = (string) config('database.default');
        $this->openTheShop();
        $this->assertSame(0, config('shop.fake.max_transaction_level'));
        Event::fake([OrderPaid::class, OrderNotCompleted::class]);

        // Whoever waits for a lock here waits one second, not the server's fifty.
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        DB::connection(self::SOMEONE_ELSE)->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->usual);
        DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        $this->tearDownCommittedData();

        parent::tearDown();
    }

    /**
     * Run the shop's code as another request that has not finished: on the
     * second connection, inside a transaction left open. Its gateway calls
     * are then one level deep, by this test's doing and not the shop's.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    private function midway(Closure $work): mixed
    {
        $other = DB::connection(self::SOMEONE_ELSE);
        $other->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $other->beginTransaction();
        DB::setDefaultConnection(self::SOMEONE_ELSE);
        config(['shop.fake.max_transaction_level' => 1]);

        try {
            return $work();
        } finally {
            config(['shop.fake.max_transaction_level' => 0]);
            DB::setDefaultConnection($this->usual);
        }
    }

    /** The other request finishes. */
    private function finish(): void
    {
        DB::connection(self::SOMEONE_ELSE)->commit();
    }

    private function assertWaitsForALock(Closure $work, string $message): void
    {
        // She waited for the lock, was run again and waited again
        // (App\Shop\ShopTransaction), and was then asked to try again:
        // nothing written, and no error for her to see.
        $start = $work();

        $this->assertInstanceOf(CheckoutStart::class, $start, $message);
        $this->assertSame([StartStatus::TryAgain, null], [$start->status, $start->order], $message);
    }

    /** Section 7: "Two visitors start checkout for the same original at once". */
    public function test_two_visitors_starting_checkout_for_the_same_original_are_taken_one_at_a_time(): void
    {
        $piece = $this->pieceForSale();

        /** @var CheckoutStart $first */
        $first = $this->midway(fn () => $this->pressPay([LineRequest::original($piece->id)]));
        $this->assertSame(StartStatus::PayAt, $first->status);

        // The second is neither let in nor told anything yet: the piece's
        // row lock orders them, and she waits.
        $this->assertWaitsForALock(
            fn () => $this->pressPay([LineRequest::original($piece->id)]),
            'A second visitor got past the first while the first was writing her order.',
        );
        $this->assertSame(0, Order::query()->count());

        $this->finish();

        // In her turn she finds the hold and is told the piece is being bought.
        $second = $this->pressPay([LineRequest::original($piece->id)]);
        $this->assertSame([StartStatus::Changed, ChangeKind::BeingBought], [$second->status, $second->changes[0]->kind]);
        $this->assertSame([$first->order?->id], Order::query()->pluck('id')->all());
        $this->assertSame(1, Reservation::query()->where('artwork_id', $piece->id)->live()->count());
        $this->assertSame(1, Checkout::query()->count());
        $this->assertSame(Availability::OnHold, $piece->refresh()->availability);
    }

    /** Section 7: "Two visitors want the last print of a size". */
    public function test_two_visitors_wanting_the_last_print_of_a_size_are_taken_one_at_a_time(): void
    {
        $size = $this->printOf($this->pieceForSale(), stock: 3);
        $this->orderAtThePaymentPage(LineRequest::print($size->id, 2));

        /** @var CheckoutStart $first */
        $first = $this->midway(fn () => $this->pressPay([LineRequest::print($size->id, 1)]));
        $this->assertSame(StartStatus::PayAt, $first->status);

        $this->assertWaitsForALock(
            fn () => $this->pressPay([LineRequest::print($size->id, 1)]),
            'A second visitor read the free stock while the first was reserving the last print.',
        );

        $this->finish();

        $second = $this->pressPay([LineRequest::print($size->id, 1)]);
        $this->assertSame([StartStatus::Changed, ChangeKind::SoldOut, 0], [$second->status, $second->changes[0]->kind, $second->changes[0]->left]);
        $this->assertSame(3, PrintStock::reserved($size->id));
        $this->assertSame(2, Order::query()->count());
    }

    /**
     * Section 7: "The checkout form is sent twice", at the same moment:
     * the other copy of the form commits its order while this one is
     * waiting for the piece's lock.
     */
    public function test_a_form_racing_itself_finds_the_order_its_other_copy_wrote_while_it_waited_for_the_locks(): void
    {
        $piece = $this->pieceForSale();
        $key = (string) Str::uuid();
        $done = false;

        // The moment this request has the piece's lock, the other copy's
        // order turns out to have been committed just before.
        Artwork::retrieved(function () use ($key, &$done): void {
            if (! $done && DB::transactionLevel() > 0) {
                $done = true;
                $this->otherCopyWrites($key);
            }
        });

        $start = $this->pressPay([LineRequest::original($piece->id)], $key);

        $this->assertTrue($done);
        $this->assertOneOrderWithOnePage($start, $key);
        // This request wrote no hold of its own.
        $this->assertSame(0, Reservation::query()->count());
    }

    public function test_a_form_racing_itself_with_nothing_to_lock_is_stopped_by_the_submission_keys_own_index(): void
    {
        $key = (string) Str::uuid();
        $done = false;

        // Nothing made to order is locked, so both copies reach the insert.
        Order::creating(function (Order $order) use ($key, &$done): void {
            if (! $done && DB::getDefaultConnection() === $this->usual) {
                $done = true;
                $this->otherCopyWrites($key);
            }
        });

        $start = $this->pressPay([LineRequest::madeToOrder('Painted stone, your pet', 8000)], $key);

        $this->assertTrue($done);
        $this->assertOneOrderWithOnePage($start, $key);
    }

    /**
     * Section 7: "The same message arrives twice" and "Messages… and
     * reconciliation use the same idempotent state changes": a webhook
     * message and the reconciliation run reach the same paid checkout at
     * the same moment.
     */
    public function test_a_webhook_message_and_reconciliation_reaching_the_same_checkout_at_once_pay_it_once(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $message = Control::pay($this->referenceOf($order));
        $facts = app(FakeGateway::class)->facts($this->referenceOf($order));

        // Reconciliation has the order's lock and has marked it paid, uncommitted.
        $this->assertSame(Applied::Paid, $this->midway(fn () => app(ApplyPayment::class)->apply('fake', $facts)));
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);

        // The message waits for that lock; given up on, it is told to come
        // again, and is stored, not applied.
        $this->deliver($message)->assertStatus(503);
        $stored = PaymentEvent::query()->sole();
        $this->assertSame([false, 1, 'The shop was busy with the same order at that moment.'], [$stored->isApplied(), $stored->attempts, $stored->last_error]);

        $this->finish();

        // In its turn it finds the order paid, and has nothing to add.
        $this->deliver($message)->assertOk();

        $this->assertTrue($stored->fresh()?->isApplied());
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        $this->assertSame(CheckoutState::Paid, $this->checkoutOf($order)->state);
        $this->assertSame([ReservationState::Taken], $order->reservations()->pluck('state')->all());
        $this->assertSame(Availability::Sold, $piece->refresh()->availability);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    public function test_two_reconciliation_runs_at_once_close_a_checkout_once(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        $checkout = $this->checkoutOf($order);
        $this->travel(41)->minutes();

        // The first run has had the gateway's word that the page is closed
        // and is giving up the hold under the order's lock, uncommitted.
        app(FakeGateway::class)->close($this->referenceOf($order));
        $this->assertSame(Applied::Closed, $this->midway(fn () => app(ApplyPayment::class)->closedAtGateway($checkout)));

        // The second gets the same word from the gateway and waits for the
        // lock. Given up on, it reports the order and goes on; nothing is
        // changed twice and nothing is left half done.
        $report = app(Reconcile::class)->run();
        $this->assertSame([0, ['Order '.$order->number.': the site failed while checking it (QueryException); it will be tried again.']], [$report->closed, $report->unsettled]);
        $this->assertSame([ReservationState::Held], $order->reservations()->pluck('state')->all());

        $this->finish();

        $this->assertSame([PaymentState::NotCompleted, CheckoutState::Closed], [$order->refresh()->payment_state, $this->checkoutOf($order)->state]);
        $after = app(Reconcile::class)->run();
        $this->assertSame([0, true], [$after->closed, $after->isClean()]);
        $this->assertSame([ReservationState::Released], $order->reservations()->pluck('state')->all());
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        Event::assertDispatchedTimes(OrderNotCompleted::class, 1);

        // And the piece can be bought again, once.
        $this->assertSame(StartStatus::PayAt, $this->pressPay([LineRequest::original($piece->id)])->status);
    }

    /**
     * The other copy of the same form, on its own connection: its order
     * and "starting" checkout, committed.
     */
    private function otherCopyWrites(string $key): void
    {
        DB::setDefaultConnection(self::SOMEONE_ELSE);

        try {
            $order = Order::factory()->create(['submission_key' => $key, 'subtotal_cents' => 8000, 'shipping_cents' => 1500, 'total_cents' => 9500]);
            // Without its link to the piece: this very moment the piece's
            // row is locked by the copy that is waiting to be told.
            OrderItem::factory()->create(['order_id' => $order->id, 'artwork_id' => null, 'unit_price_cents' => 8000]);
            Checkout::query()->create(['order_id' => $order->id, 'gateway' => 'fake', 'closes_at' => now()->startOfSecond()->addMinutes(35)]);
        } finally {
            DB::setDefaultConnection($this->usual);
        }
    }

    private function assertOneOrderWithOnePage(CheckoutStart $start, string $key): void
    {
        $this->assertSame(StartStatus::PayAt, $start->status);
        $this->assertSame([$start->order?->id], Order::query()->where('submission_key', $key)->pluck('id')->all());
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, OrderItem::query()->count());
        $this->assertSame([CheckoutState::Open], Checkout::query()->pluck('state')->all());
        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count());
        $this->assertSame($this->checkoutOf(Order::query()->firstOrFail())->page_url, $start->payAt);
    }
}
