<?php

namespace Tests\Feature\Shop;

use App\Enums\ActivityAction;
use App\Enums\AttentionReason;
use App\Enums\Availability;
use App\Enums\PaymentState;
use App\Enums\ReservationState;
use App\Models\ActivityLogEntry;
use App\Models\Order;
use App\Models\OrderAnnouncement;
use App\Models\OrderEmail;
use App\Models\Reservation;
use App\Models\Shipment;
use App\Models\User;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Announcements;
use App\Shop\Checkout\LineRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Shop\CommitsItsData;
use Tests\Support\Shop\RunsAtOnce;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * What the studio and a buyer do to an order (work package 5), done by
 * several separate processes at the same instant: each thing happens
 * once, nobody fails, and nothing is done twice. The same harness as
 * ParallelProcessesTest (real processes, each with its own connection).
 */
#[Group('parallel')]
class OrderActionsAtOnceTest extends TestCase
{
    use CommitsItsData;
    use RefreshDatabase;
    use RunsAtOnce;
    use RunsTheShop;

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

        $this->setUpCommittedData(['settings', 'artworks', 'orders', 'reservations', 'checkouts', 'shipments', 'order_emails', 'activity_log', 'users', 'fake_gateway_checkouts']);
        $this->openTheShop();
    }

    protected function tearDown(): void
    {
        $this->tearDownCommittedData();

        parent::tearDown();
    }

    private function paid(): Order
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $this->deliver(Control::pay($this->referenceOf($order), Control::madeUpBuyer()))->assertOk();

        return $order->refresh();
    }

    public function test_six_people_marking_the_same_order_as_sent_make_one_parcel_and_tell_the_buyer_once(): void
    {
        $order = $this->paid();
        $by = User::factory()->administrator()->create();
        $items = $order->items->modelKeys();

        $results = $this->atOnce(array_fill(0, 6, ['mark-sent', ['order' => $order->id, 'items' => $items, 'by' => $by->id]]));

        $this->assertNoErrors($results);
        $this->assertSame(1, count(array_filter(array_column($results, 'sent'))), json_encode($results) ?: '');
        $this->assertSame(1, Shipment::query()->count());
        $this->assertSame(1, OrderEmail::query()->where('kind', 'sent')->count());
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::OrderSent)->count());
    }

    public function test_one_announcement_delivered_by_six_processes_at_once_sends_each_email_once(): void
    {
        $order = $this->paid();
        Announcements::deliverPending();
        $announcement = OrderAnnouncement::query()->where('order_id', $order->id)->orderBy('id')->firstOrFail();
        // As if it had not been delivered yet.
        OrderEmail::query()->delete();

        $results = $this->atOnce(array_fill(0, 6, ['emails-paid', ['order' => $order->id, 'announcement' => $announcement->id]]));

        $this->assertNoErrors($results);
        $this->assertSame(
            ['announcement:'.$announcement->id.':buyer', 'announcement:'.$announcement->id.':studio'],
            OrderEmail::query()->orderBy('marker')->pluck('marker')->all(),
        );
    }

    public function test_six_people_settling_at_once_settle_once_and_one_note_is_kept(): void
    {
        $order = $this->paid();
        $order->raiseAttention(AttentionReason::Disputed, 'A dispute.');
        $by = User::factory()->administrator()->create();

        $results = $this->atOnce(array_map(
            fn (int $n): array => ['settle', ['order' => $order->id, 'by' => $by->id, 'note' => 'Note number '.$n]],
            range(1, 6),
        ));

        $this->assertNoErrors($results);
        $this->assertSame(1, count(array_filter(array_column($results, 'settled'))));
        $this->assertFalse($order->refresh()->needsAttention());
        $this->assertMatchesRegularExpression('/^Note number [1-6]$/', (string) $order->attention_resolution);
    }

    public function test_a_buyer_and_the_studio_cancelling_at_once_cancel_once_and_free_the_piece_once(): void
    {
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));

        $results = $this->atOnce(array_fill(0, 6, ['cancel', ['order' => $order->id]]));

        $this->assertNoErrors($results);
        $closings = array_count_values(array_column($results, 'closing'));
        $this->assertSame(1, $closings['Closed'] ?? 0, json_encode($results) ?: '');
        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        $this->assertNotNull($order->cancelled_at);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->assertSame(ReservationState::Released, Reservation::query()->where('order_id', $order->id)->sole()->state);
    }

    /**
     * The review of Phase 5, L13: the same through the routes, which is
     * where the emails, the activity log and the answers are made: three
     * presses of the buyer's "Cancel this order" and three of the
     * studio's, in six processes at one instant.
     */
    public function test_a_buyer_and_the_studio_cancelling_at_once_through_their_routes_cancel_once(): void
    {
        $owner = User::factory()->owner()->create();
        $piece = $this->pieceForSale();
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
        DB::table('orders')->where('id', $order->id)->update(['email' => 'at-once-buyer@example.test']);

        $results = $this->atOnce([
            ...array_fill(0, 3, ['http', ['path' => '/order/'.$order->public_token.'/cancel']]),
            ...array_fill(0, 3, ['http', ['path' => '/studio/orders/'.$order->id.'/cancel', 'as' => $owner->id]]),
        ]);

        $this->assertNoErrors($results);

        foreach ($results as $result) {
            $this->assertContains($result['http'], [302, 303], json_encode($results) ?: '');
        }

        $order->refresh();
        $this->assertSame(PaymentState::NotCompleted, $order->payment_state);
        $this->assertNotNull($order->cancelled_at);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->assertSame(1, DB::table('reservations')->where('order_id', $order->id)->whereNotNull('released_at')->count());
        $this->assertSame(1, DB::table('checkouts')->where('order_id', $order->id)->where('state', 'closed')->count());

        // Cancelled once: said once in the activity log, by whoever it was,
        // and the buyer emailed at most once (only when the studio did it).
        $entries = ActivityLogEntry::query()->where('action', ActivityAction::OrderCancelled)->get();
        $this->assertCount(1, $entries, json_encode($results) ?: '');
        $this->assertSame($order->cancelled_by, $entries[0]->user_id, 'the log names whoever the order says cancelled it');
        $emails = DB::table('order_emails')->where('order_id', $order->id)->where('kind', 'cancelled')->count();
        $this->assertSame($order->cancelled_by !== null ? 1 : 0, $emails);
    }

    public function test_putting_a_refunded_piece_back_on_sale_six_times_at_once_does_it_once(): void
    {
        $order = $this->paid();
        $piece = $order->items->firstOrFail()->artwork;
        $this->deliver(Control::refund($this->referenceOf($order)))->assertOk();
        $by = User::factory()->administrator()->create();

        $results = $this->atOnce(array_fill(0, 6, ['put-back', ['order' => $order->id, 'by' => $by->id]]));

        $this->assertNoErrors($results);
        $this->assertSame(1, count(array_filter(array_column($results, 'done'))));
        $this->assertSame(Availability::Available, $piece?->refresh()->availability);
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::OrderPutBackOnSale)->count());
    }

    public function test_removing_a_buyers_details_six_times_at_once_does_it_once(): void
    {
        $order = $this->paid();

        $results = $this->atOnce(array_fill(0, 6, ['remove-details', ['order' => $order->id]]));

        $this->assertNoErrors($results);
        $this->assertSame(1, count(array_filter(array_column($results, 'removed'))));
        $this->assertNull($order->refresh()->email);
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::OrderBuyerDetailsRemoved)->count());
    }
}
