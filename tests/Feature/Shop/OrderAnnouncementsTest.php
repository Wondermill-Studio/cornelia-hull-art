<?php

namespace Tests\Feature\Shop;

use App\Enums\AnnouncementKind;
use App\Enums\PaymentState;
use App\Events\Shop\OrderNotCompleted;
use App\Events\Shop\OrderPaid;
use App\Jobs\Shop\DeliverOrderAnnouncements;
use App\Models\OrderAnnouncement;
use App\Models\PaymentEvent;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Announcements;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\Reconcile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * What follows a change to an order is not lost (App\Shop\Announcements).
 *
 * Found by an independent review (finding R-7): what follows a payment
 * (the emails of plan section 4) hung on an event fired after the
 * transaction committed. If the process stopped between the commit and
 * the event, or the first listener failed, nothing ever fired it again:
 * the message was applied, the order paid, and the buyer and the studio
 * never told. Now it is written down with the change and delivered until
 * it has been.
 */
class OrderAnnouncementsTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop();
    }

    public function test_what_follows_a_payment_still_happens_when_the_first_attempt_to_announce_it_failed(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $message = Control::pay($this->referenceOf($order));

        $announced = [];
        $failures = 1;
        Event::listen(OrderPaid::class, function (OrderPaid $paid) use (&$announced, &$failures): void {
            if ($failures-- > 0) {
                throw new RuntimeException('The queue could not be written just now.');
            }

            $announced[] = $paid->announcementId;
        });

        // The effects are committed and the message is finished: a failure
        // of what follows is not a failure of the message, and the gateway
        // is not asked to send it again for that.
        $this->deliver($message)->assertOk();
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        $this->assertTrue(PaymentEvent::query()->sole()->isApplied());

        $waiting = OrderAnnouncement::query()->sole();
        $this->assertSame([AnnouncementKind::Paid, $order->id, 1, null], [$waiting->kind, $waiting->order_id, $waiting->attempts, $waiting->delivered_at]);

        // Not at once again (it waits its turn), but the next runs make it good.
        $this->deliver($message)->assertOk();
        app(Reconcile::class)->run();
        $this->assertSame([], $announced);

        $this->travel(2)->minutes();
        app(Reconcile::class)->run();
        app(Reconcile::class)->run();
        app(Reconcile::class)->order($order);

        $this->assertSame([$waiting->id], $announced, 'Told once, with the announcement\'s number, and not again once delivered.');
        $this->assertNotNull($waiting->fresh()?->delivered_at);
    }

    public function test_a_process_that_stopped_before_handing_over_loses_nothing_and_one_failing_listener_does_not_hold_up_the_rest(): void
    {
        // The queue never gets the job: as if the process had stopped
        // right after its transaction committed.
        Bus::fake([DeliverOrderAnnouncements::class]);

        $paid = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $closed = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $this->deliver(Control::pay($this->referenceOf($paid)))->assertOk();
        $this->deliver(Control::expire($this->referenceOf($closed)))->assertOk();

        $this->assertSame([PaymentState::Paid, PaymentState::NotCompleted], [$paid->refresh()->payment_state, $closed->refresh()->payment_state]);
        $this->assertSame(2, OrderAnnouncement::query()->whereNull('delivered_at')->count());

        $told = [];
        Event::listen(OrderPaid::class, fn () => throw new RuntimeException('This listener is broken.'));
        Event::listen(OrderNotCompleted::class, function (OrderNotCompleted $event) use (&$told): void {
            $told[] = $event->orderId;
        });

        // Never throws, whatever a listener does; the other one is delivered.
        $this->assertSame(1, Announcements::deliverPending());
        $this->assertSame([$closed->id], $told);
        $this->assertSame(1, OrderAnnouncement::query()->whereNull('delivered_at')->where('kind', AnnouncementKind::Paid)->count());

        // The broken one is tried again later, less and less often, and never twice at once.
        $this->assertSame(0, Announcements::deliverPending());
        $this->assertSame(1, OrderAnnouncement::query()->where('kind', AnnouncementKind::Paid)->sole()->attempts);
        $this->travel(61)->seconds();
        $this->assertSame(0, Announcements::deliverPending());
        $this->assertSame(2, OrderAnnouncement::query()->where('kind', AnnouncementKind::Paid)->sole()->attempts);
        $this->assertSame([$closed->id], $told);
    }

    public function test_an_announcement_is_written_only_in_the_transaction_that_makes_the_change(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        Event::fake([OrderNotCompleted::class]);

        // The gateway cannot be reached: nothing changed, nothing to tell.
        Control::script('close', Control::UNREACHABLE);
        app(CloseCheckout::class)->close($order);
        $this->assertSame(0, OrderAnnouncement::query()->count());

        app(CloseCheckout::class)->close($order);
        app(CloseCheckout::class)->close($order);
        $this->assertSame(1, OrderAnnouncement::query()->where('kind', AnnouncementKind::NotCompleted)->whereNotNull('delivered_at')->count());
        Event::assertDispatchedTimes(OrderNotCompleted::class, 1);
    }
}
