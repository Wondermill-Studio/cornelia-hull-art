<?php

namespace Tests\Feature\Shop;

use App\Enums\ActivityAction;
use App\Enums\AttentionReason;
use App\Enums\Availability;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\ReservationState;
use App\Enums\SendingState;
use App\Http\Controllers\Studio\OrderController;
use App\Models\ActivityLogEntry;
use App\Models\Order;
use App\Models\OrderEmail;
use App\Models\OrderItem;
use App\Models\Reservation;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\Shop\OrderCancelled;
use App\Notifications\Shop\OrderSent;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Checkout\LineRequest;
use App\Shop\Orders\AttentionGuide;
use App\Shop\Orders\OrderEmails;
use App\Shop\Orders\PutBackOnSale;
use App\Shop\Orders\Sending;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Shop\MakesOrders;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * Orders in the studio (plan section 11, work package 5): who may see
 * them, the list and its order, one order's page, and every action on it
 * through its real route: mark as sent and take that back, cancel, end,
 * check the payment, settle what needed attention, the private note, an
 * item that will not be sent, and putting a piece back on sale. Every
 * buyer here is made up.
 */
class StudioOrdersTest extends TestCase
{
    use MakesOrders;
    use RefreshDatabase;
    use RunsTheShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openTheShop(shippingCents: 1500);
        Notification::fake();
    }

    /**
     * What the order's page says came of the last action.
     *
     * @return array{type: string, message: string}|null
     */
    private function answerTo(TestResponse $response, Order $order): ?array
    {
        $response->assertRedirect('/studio/orders/'.$order->id);

        return $this->get('/studio/orders/'.$order->id)->assertOk()->viewData('page')['flash'][OrderController::ANSWER] ?? null;
    }

    /** @return list<string> */
    private function activity(): array
    {
        return ActivityLogEntry::query()->orderBy('id')->get()->map(fn (ActivityLogEntry $entry): string => $entry->action->value.' | '.$entry->summary)->all();
    }

    // Who ---------------------------------------------------------------------

    /**
     * @return array<string, array{0: string|null, 1: int}>
     */
    public static function people(): array
    {
        return [
            'owner' => ['owner', 200],
            'administrator (the artist)' => ['administrator', 200],
            'editor' => ['editor', 403],
            'signed out' => [null, 302],
        ];
    }

    #[DataProvider('people')]
    public function test_orders_are_for_owners_and_administrators_through_every_route(?string $role, int $expected): void
    {
        $order = $this->paidOrder();
        $item = $order->items->firstOrFail();
        $parcel = app(Sending::class)->markSent($order, [$item->id], null, null, false, User::factory()->owner()->create());
        $this->assertNotNull($parcel);
        $before = [Order::query()->toBase()->get()->toJson(), OrderItem::query()->toBase()->get()->toJson(), Shipment::query()->count(), ActivityLogEntry::query()->count()];

        if ($role !== null) {
            $this->actingAs(User::factory()->{$role}()->create());
        }

        $base = '/studio/orders/'.$order->id;

        foreach ([
            ['get', '/studio/orders', []],
            ['get', $base, []],
        ] as [$method, $url]) {
            $response = $this->{$method}($url);
            $response->assertStatus($expected);

            if ($expected === 302) {
                $response->assertRedirect(route('login'));
            }
        }

        if ($expected === 200) {
            return;
        }

        foreach ([
            ['post', $base.'/sent', ['items' => [$order->items->last()?->id], 'tell_buyer' => false]],
            ['delete', $base.'/parcels/'.$parcel['shipment']->id, []],
            ['post', $base.'/cancel', []],
            ['post', $base.'/end', ['reason' => 'No reason at all', 'understood' => true]],
            ['post', $base.'/check', []],
            ['post', $base.'/settled', ['done' => 'Looked at it']],
            ['put', $base.'/note', ['note' => 'Hello', 'was' => null]],
            ['post', $base.'/items/'.$item->id.'/will-not-be-sent', []],
            ['post', $base.'/items/'.$item->id.'/will-be-sent', []],
            ['post', $base.'/items/'.$item->id.'/back-on-sale', []],
        ] as [$method, $url, $data]) {
            $response = $this->{$method}($url, $data);
            $response->assertStatus($expected);
            $this->assertStringNotContainsString('Quillfeather', (string) $response->getContent(), $url);
        }

        $this->assertSame($before, [Order::query()->toBase()->get()->toJson(), OrderItem::query()->toBase()->get()->toJson(), Shipment::query()->count(), ActivityLogEntry::query()->count()]);
    }

    public function test_the_menu_offers_orders_only_to_those_who_may_see_them(): void
    {
        foreach (['owner' => true, 'administrator' => true, 'editor' => false] as $role => $may) {
            $page = $this->actingAs(User::factory()->{$role}()->create())->get('/studio')->assertOk()->viewData('page');

            $this->assertSame($may, $page['props']['auth']['permissions']['manageOrders'] ?? $page['props']['permissions']['manageOrders'] ?? null, $role);
        }
    }

    public function test_an_order_of_another_number_is_not_found_and_an_item_of_another_order_is_refused(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $other = $this->paidOrder(withPrint: false);
        $this->actingAs($this->administrator());

        $this->get('/studio/orders/999999')->assertNotFound();
        $this->get('/studio/orders/abc')->assertNotFound();
        $this->post('/studio/orders/'.$order->id.'/items/'.$other->items->firstOrFail()->id.'/will-not-be-sent')->assertNotFound();
        $this->assertFalse($other->items->firstOrFail()->refresh()->isDeclined());
    }

    // The list ------------------------------------------------------------------

    public function test_the_list_puts_what_needs_doing_first_then_what_waits_then_the_rest(): void
    {
        $sent = $this->paidOrder(withPrint: false);
        app(Sending::class)->markSent($sent, $sent->items->modelKeys(), null, null, false, $this->administrator());
        $waiting = $this->unpaidOrder(withPrint: false);
        $olderToSend = $this->paidOrder(withPrint: false);
        $newerToSend = $this->paidOrder(withPrint: false);
        $attention = $this->paidOrder(withPrint: false);
        $attention->raiseAttention(AttentionReason::Disputed, 'A dispute.');
        $neverPaid = $this->unpaidOrder(withPrint: false);
        Control::expire($this->referenceOf($neverPaid));
        $this->deliver(Control::messages($this->referenceOf($neverPaid))[0]['id'] ?? 0);
        $neverPaid->refresh();

        if ($neverPaid->payment_state !== PaymentState::NotCompleted) {
            $neverPaid->markNotCompleted();
        }

        $page = $this->actingAs($this->administrator())->get('/studio/orders')->assertOk()->viewData('page');
        $this->assertSame('studio/orders/index', $page['component']);
        $rows = $page['props']['orders'];

        $this->assertSame(
            [$attention->number, $olderToSend->number, $newerToSend->number, $waiting->number, $sent->number],
            array_column($rows, 'number'),
            'attention, then to send oldest first, then waiting, then the rest; an order never paid is not in the everyday list',
        );
        $this->assertSame(['Needs your attention', 'To send', 'To send', 'Waiting for payment', 'Sent'], array_map(fn (array $row): string => $row['status']['label'], $rows));
        $this->assertSame(3, $page['props']['toDo']);
        $this->assertTrue($page['props']['hasAny']);

        $row = $rows[1];
        $this->assertSame('Zephyrine Quillfeather', $row['buyer']);
        $this->assertSame('Heron at Dusk (original)', $row['what']);
        $this->assertSame('$135.00', $row['total']);
        $this->assertSame('Pack it and send it, then mark it as sent.', $row['status']['next']);
        $this->assertNull($rows[3]['buyer'], 'nobody is known until the order is paid');

        $shown = fn (string $show): array => array_column($this->get('/studio/orders?show='.$show)->assertOk()->viewData('page')['props']['orders'], 'number');
        $this->assertSame([$attention->number, $olderToSend->number, $newerToSend->number], $shown('to-do'));
        $this->assertSame([$waiting->number], $shown('waiting'));
        $this->assertSame([$sent->number], $shown('sent'));
        $this->assertSame([$neverPaid->number], $shown('not-paid'));
        $this->assertSame([], $shown('refunded'));
        $this->assertCount(5, $shown('nonsense'), 'an unknown filter is the everyday list');
    }

    public function test_an_order_is_found_by_its_number_or_its_buyer_whatever_is_shown(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $other = $this->unpaidOrder(withPrint: false);
        $this->actingAs($this->administrator());

        $found = fn (string $search): array => array_column($this->get('/studio/orders?'.http_build_query(['search' => $search]))->assertOk()->viewData('page')['props']['orders'], 'number');

        $this->assertSame([$order->number], $found($order->number));
        $this->assertSame([$order->number], $found(str_replace('-', '', $order->number)));
        $this->assertSame([$order->number], $found('quillfeather'));
        $this->assertSame([$order->number], $found('zq.marker@example.com'));
        $this->assertSame([$other->number], $found($other->number));
        $this->assertSame([], $found('100%'));
        $this->assertSame([], $found('nobody of that name'));
    }

    public function test_the_list_is_paged_and_says_when_there_are_no_orders(): void
    {
        $this->actingAs($this->administrator());
        $page = $this->get('/studio/orders')->assertOk()->viewData('page')['props'];
        $this->assertFalse($page['hasAny']);
        $this->assertSame([], $page['orders']);

        Order::factory()->count(OrderController::PER_PAGE + 2)->paid()->create()
            ->each(fn (Order $order) => OrderItem::factory()->for($order)->create());

        $first = $this->get('/studio/orders')->assertOk()->viewData('page')['props'];
        $this->assertCount(OrderController::PER_PAGE, $first['orders']);
        $this->assertSame(2, $first['paging']['lastPage']);
        $this->assertCount(2, $this->get('/studio/orders?page=2')->assertOk()->viewData('page')['props']['orders']);
    }

    // One order ---------------------------------------------------------------

    public function test_an_orders_page_shows_what_was_ordered_who_bought_it_and_where_it_goes(): void
    {
        $order = $this->paidOrder();
        $page = $this->studioOrder($order);

        $this->assertSame($order->number, $page['number']);
        $this->assertSame(['key' => 'to_send', 'label' => 'To send', 'next' => 'Pack it and send it, then mark it as sent.'], $page['status']);
        $this->assertSame('Paid: $225.00.', $page['payment']);
        $this->assertSame('Nothing has been sent yet.', $page['sending']);

        $this->assertCount(2, $page['lines']);
        [$original, $print] = $page['lines'];
        $this->assertSame(['Heron at Dusk', 'Original', 1, '$120.00', 'To send'], [$original['title'], $original['detail'], $original['quantity'], $original['total'], $original['state']['label']]);
        $this->assertSame(['Heron at Dusk', 2, '$45.00', '$90.00'], [$print['title'], $print['quantity'], $print['unitPrice'], $print['total']]);
        $this->assertStringContainsString('A4', $print['detail']);
        $this->assertNotNull($original['image'], 'a picture of the piece');
        $this->assertStringContainsString('/sizes/thumbnail', $original['image']['url']);
        $this->assertTrue($original['canSend']);
        $this->assertTrue($original['canDecline']);
        $this->assertFalse($original['canPutBack']);

        $this->assertSame(['subtotal' => '$210.00', 'shipping' => '$15.00', 'tax' => null, 'total' => '$225.00', 'refunded' => null, 'owed' => null], $page['totals']);

        $this->assertSame('Zephyrine Quillfeather', $page['buyer']['name']);
        $this->assertSame('zq.marker@example.com', $page['buyer']['email']);
        $this->assertSame(
            "Zephyrine Quillfeather\n77 Marker Lane\nFlat 2\nMarkerville, OR 99901\nUnited States",
            $page['buyer']['address']['text'],
            'ready to copy onto a label',
        );
        $this->assertStringEndsWith('/order/'.$order->public_token, $page['buyer']['page']);

        $this->assertSame(['send' => true, 'cancel' => false, 'end' => false, 'check' => true], $page['can']);
        $this->assertNull($page['attention']);
        $this->assertSame('', $page['note']);

        $history = implode("\n", array_column($page['history'], 'text'));
        $this->assertStringContainsString('The payment provider confirmed the payment of $225.00.', $history);
        $this->assertStringNotContainsStringIgnoringCase('stripe', $history);
        $this->assertStringNotContainsStringIgnoringCase('webhook', $history);
        $this->assertStringNotContainsStringIgnoringCase('gateway', $history);

        // What the payment provider calls things is kept apart.
        $technical = collect($page['technical'])->pluck('value', 'label');
        $this->assertSame($this->referenceOf($order), $technical['Payment page reference']);
    }

    public function test_an_unpaid_order_shows_no_buyer_and_offers_to_cancel_it(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        $page = $this->studioOrder($order);

        $this->assertSame('Waiting for payment', $page['status']['label']);
        $this->assertSame('Not paid yet.', $page['payment']);
        $this->assertNull($page['buyer']['name']);
        $this->assertNull($page['buyer']['address']);
        $this->assertSame(['send' => false, 'cancel' => true, 'end' => false, 'check' => true], $page['can']);
        $this->assertSame('Not paid yet', $page['lines'][0]['state']['label']);
    }

    // Mark as sent ------------------------------------------------------------

    public function test_marking_everything_as_sent_makes_one_parcel_tells_the_buyer_and_is_logged_without_her_details(): void
    {
        $order = $this->paidOrder();
        $cornelia = $this->administrator();

        $answer = $this->answerTo($this->actingAs($cornelia)->post('/studio/orders/'.$order->id.'/sent', [
            'items' => $order->items->modelKeys(), 'carrier' => ' USPS ', 'tracking' => ' 9400 1000 0000 ', 'tell_buyer' => true,
        ]), $order);

        $this->assertSame(['type' => 'success', 'message' => 'Marked as sent. The buyer has been emailed.'], $answer);

        $shipment = Shipment::query()->sole();
        $this->assertSame([$order->id, 'USPS', '9400 1000 0000', $cornelia->id], [$shipment->order_id, $shipment->carrier, $shipment->tracking_number, $shipment->created_by]);
        $this->assertNotNull($shipment->sent_at);
        $this->assertNotNull($shipment->buyer_told_at);
        $this->assertSame([1, 2], $shipment->items()->orderBy('order_items.id')->get()->map(fn (OrderItem $item): int => (int) $item->pivot->quantity)->all());
        $this->assertSame(SendingState::Sent, $order->refresh()->sendingState());

        Notification::assertSentTo($order, OrderSent::class, fn (OrderSent $mail): bool => $mail->shipment->is($shipment));
        $this->assertSame(1, OrderEmail::query()->where('marker', 'shipment:'.$shipment->id)->count());

        $page = $this->studioOrder($order, $cornelia);
        $this->assertSame('Sent', $page['status']['label']);
        $this->assertSame('Everything has been sent.', $page['sending']);
        $this->assertFalse($page['can']['send']);
        $this->assertSame(['USPS', '9400 1000 0000', true, true, 'Cornelia Example'], [
            $page['shipments'][0]['carrier'], $page['shipments'][0]['tracking'], $page['shipments'][0]['buyerTold'], $page['shipments'][0]['canTakeBack'], $page['shipments'][0]['by'],
        ]);

        $this->assertContains(ActivityAction::OrderSent->value.' | Order '.$order->number.': marked everything as sent, with a tracking number', $this->activity());

        // The buyer's own page shows it.
        $buyers = $this->get('/order/'.$order->public_token)->assertOk()->viewData('page')['props'];
        $this->assertSame('sent', $buyers['order']['state']);
        $this->assertSame('9400 1000 0000', $buyers['order']['shipments'][0]['tracking']);
    }

    public function test_an_order_can_go_in_several_parcels_and_each_is_told_rightly(): void
    {
        $order = $this->paidOrder();
        [$original, $print] = $order->items->all();
        $this->actingAs($this->administrator());

        $this->answerTo($this->post('/studio/orders/'.$order->id.'/sent', ['items' => [$print->id], 'tell_buyer' => true]), $order);

        $first = Shipment::query()->sole();
        $page = $this->studioOrder($order);
        $this->assertSame('To send', $page['status']['label']);
        $this->assertSame('Part of it has been sent. Send the rest, then mark it as sent.', $page['status']['next']);
        $this->assertSame('1 of 2 items has been sent.', $page['sending']);
        $this->assertSame(['To send', 'Sent'], array_map(fn (array $line): string => $line['state']['label'], $page['lines']));
        $this->assertStringContainsString('Part of your order '.$order->number.' has been sent', (string) (new OrderSent($first))->toMail($order)->subject);
        $this->assertSame('paid', $this->get('/order/'.$order->public_token)->viewData('page')['props']['order']['state'], 'not "sent" until all of it is');

        // The same item cannot go twice.
        $this->post('/studio/orders/'.$order->id.'/sent', ['items' => [$print->id], 'tell_buyer' => false])->assertSessionHasErrors('items');
        $this->assertSame(1, Shipment::query()->count());

        $this->answerTo($this->post('/studio/orders/'.$order->id.'/sent', ['items' => [$original->id], 'tell_buyer' => true]), $order);
        $second = Shipment::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(2, Shipment::query()->count());
        $this->assertSame('Sent', $this->studioOrder($order)['status']['label']);
        $this->assertStringContainsString('The rest of your order '.$order->number.' has been sent', (string) (new OrderSent($second))->toMail($order)->subject);
        Notification::assertSentToTimes($order, OrderSent::class, 2);

        $this->assertContains(ActivityAction::OrderSent->value.' | Order '.$order->number.': marked 1 item as sent', $this->activity());
    }

    public function test_marking_as_sent_needs_items_of_this_order_that_are_waiting_and_refuses_unpaid_orders(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $unpaid = $this->unpaidOrder(withPrint: false);
        $this->actingAs($this->administrator());
        Notification::fake();

        $this->post('/studio/orders/'.$order->id.'/sent', ['items' => [], 'tell_buyer' => true])->assertSessionHasErrors('items');
        $this->post('/studio/orders/'.$order->id.'/sent', ['items' => [$unpaid->items->firstOrFail()->id], 'tell_buyer' => true])->assertSessionHasErrors('items');
        $this->post('/studio/orders/'.$order->id.'/sent', ['items' => $order->items->modelKeys(), 'carrier' => str_repeat('x', Sending::CARRIER_MAX + 1), 'tell_buyer' => true])->assertSessionHasErrors('carrier');
        $this->post('/studio/orders/'.$unpaid->id.'/sent', ['items' => $unpaid->items->modelKeys(), 'tell_buyer' => true])->assertSessionHasErrors('items');

        $this->assertSame(0, Shipment::query()->count());
        Notification::assertNothingSent();
    }

    public function test_the_buyer_is_not_emailed_when_she_chose_not_to_and_the_page_says_so(): void
    {
        $order = $this->paidOrder(withPrint: false);
        Notification::fake();

        $answer = $this->answerTo($this->actingAs($this->administrator())->post('/studio/orders/'.$order->id.'/sent', ['items' => $order->items->modelKeys(), 'tell_buyer' => false]), $order);

        $this->assertSame('Marked as sent. The buyer was not emailed, as you chose.', $answer['message'] ?? null);
        $this->assertNull(Shipment::query()->sole()->buyer_told_at);
        Notification::assertNothingSent();
        $this->assertFalse($this->studioOrder($order)['shipments'][0]['buyerTold']);
    }

    public function test_marking_the_same_items_as_sent_twice_makes_one_parcel(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $by = $this->administrator();
        $sending = app(Sending::class);

        $this->assertNotNull($sending->markSent($order, $order->items->modelKeys(), null, null, true, $by));
        $this->assertNull($sending->markSent($order, $order->items->modelKeys(), null, null, true, $by));

        $this->assertSame(1, Shipment::query()->count());
        Notification::assertSentToTimes($order, OrderSent::class, 1);
    }

    public function test_a_parcel_marked_by_mistake_is_taken_back_and_can_be_marked_again(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $cornelia = $this->administrator();
        $this->actingAs($cornelia)->post('/studio/orders/'.$order->id.'/sent', ['items' => $order->items->modelKeys(), 'tell_buyer' => true]);
        $shipment = Shipment::query()->sole();

        $answer = $this->answerTo($this->delete('/studio/orders/'.$order->id.'/parcels/'.$shipment->id), $order);

        $this->assertSame('That parcel is no longer marked as sent, and what was in it is waiting to be sent again. The buyer was already emailed that it was sent: write to them if they should know.', $answer['message'] ?? null);
        $this->assertSame(0, Shipment::query()->count());
        $this->assertSame(SendingState::ToSend, $order->refresh()->sendingState());
        $this->assertSame('To send', $this->studioOrder($order, $cornelia)['status']['label']);
        $this->assertStringEndsWith('not sent after all', ActivityLogEntry::query()->where('action', ActivityAction::OrderNotSentAfterAll)->sole()->summary);

        // Twice does it once.
        $this->delete('/studio/orders/'.$order->id.'/parcels/'.$shipment->id)->assertNotFound();

        // A parcel of another order is not this order's.
        $other = $this->paidOrder(withPrint: false);
        $this->post('/studio/orders/'.$other->id.'/sent', ['items' => $other->items->modelKeys(), 'tell_buyer' => false]);
        $this->delete('/studio/orders/'.$order->id.'/parcels/'.Shipment::query()->sole()->id)->assertNotFound();
        $this->assertSame(1, Shipment::query()->count());

        $this->post('/studio/orders/'.$order->id.'/sent', ['items' => $order->items->modelKeys(), 'tell_buyer' => true]);
        $this->assertSame(SendingState::Sent, $order->refresh()->sendingState());
    }

    // Cancel, end, check --------------------------------------------------------

    public function test_cancelling_an_unpaid_order_closes_its_page_frees_the_piece_and_is_logged(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        $piece = $this->boughtPiece;
        $cornelia = $this->administrator();
        $this->assertSame(Availability::OnHold, $piece?->refresh()->availability);

        $answer = $this->answerTo($this->actingAs($cornelia)->post('/studio/orders/'.$order->id.'/cancel'), $order);

        $this->assertSame('The order is cancelled. Its payment page is closed, and what it held can be bought again. Nobody was emailed: the site does not know who the buyer was.', $answer['message'] ?? null);
        $order->refresh();
        $this->assertSame([PaymentState::NotCompleted, $cornelia->id], [$order->payment_state, $order->cancelled_by]);
        $this->assertNotNull($order->cancelled_at);
        $this->assertSame(CheckoutState::Closed, $this->checkoutOf($order)->state);
        $this->assertSame(Availability::Available, $piece?->refresh()->availability);
        $this->assertContains(ActivityAction::OrderCancelled->value.' | Order '.$order->number.': cancelled before it was paid', $this->activity());
        Notification::assertNothingSent();

        $page = $this->studioOrder($order, $cornelia);
        $this->assertSame('Cancelled', $page['status']['label']);
        $this->assertSame('Never paid: the order was cancelled.', $page['payment']);
        $this->assertFalse($page['can']['cancel']);

        // Twice does it once.
        $again = $this->answerTo($this->post('/studio/orders/'.$order->id.'/cancel'), $order);
        $this->assertSame('warning', $again['type'] ?? null);
        $this->assertStringContainsString('nothing to cancel', $again['message'] ?? '');
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::OrderCancelled)->count());
    }

    public function test_a_buyer_whose_email_is_known_is_told_her_order_was_cancelled(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        // As for an order made from a quote, whose buyer is known before she pays.
        Order::query()->whereKey($order->id)->toBase()->update(['email' => 'zq.marker@example.com', 'name' => 'Zephyrine Quillfeather']);

        $answer = $this->answerTo($this->actingAs($this->administrator())->post('/studio/orders/'.$order->id.'/cancel'), $order);

        $this->assertStringEndsWith('The buyer has been emailed.', $answer['message'] ?? '');
        Notification::assertSentTo($order->refresh(), OrderCancelled::class);
    }

    public function test_an_order_whose_page_cannot_be_closed_is_kept_and_she_is_told_plainly(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        Control::script('close', Control::UNREACHABLE, times: null);

        $answer = $this->answerTo($this->actingAs($this->administrator())->post('/studio/orders/'.$order->id.'/cancel'), $order);

        $this->assertSame(['type' => 'warning', 'message' => OrderController::KEPT], $answer);
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        $this->assertNull($order->cancelled_at);
        $this->assertSame(Availability::OnHold, $this->boughtPiece?->refresh()->availability);
        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::OrderCancelled)->count());
    }

    public function test_cancelling_an_order_that_was_paid_a_moment_ago_takes_the_payment_instead(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        // Paid at the provider; its message has not arrived.
        Control::pay($this->referenceOf($order), $this->markedBuyer());

        $answer = $this->answerTo($this->actingAs($this->administrator())->post('/studio/orders/'.$order->id.'/cancel'), $order);

        $this->assertSame('warning', $answer['type'] ?? null);
        $this->assertStringContainsString('turned out to have been paid', $answer['message'] ?? '');
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        $this->assertNull($order->cancelled_at);
    }

    public function test_an_order_that_closed_unpaid_by_itself_is_not_relabelled_cancelled(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        $this->deliver(Control::expire($this->referenceOf($order)))->assertOk();
        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);

        $answer = $this->answerTo($this->actingAs($this->administrator())->post('/studio/orders/'.$order->id.'/cancel'), $order);

        $this->assertStringContainsString('nothing to cancel', $answer['message'] ?? '');
        $this->assertNull($order->refresh()->cancelled_at);
        $this->assertSame('Never paid', $this->studioOrder($order)['status']['label']);
    }

    public function test_an_order_whose_page_was_never_offered_can_be_ended_with_a_reason_and_her_word(): void
    {
        $piece = $this->pieceForSale();
        Control::script('open', Control::UNKNOWN_AFTER_MAKING);
        Control::script('open', Control::NO_ANSWER, times: null);
        $order = $this->pressPay([LineRequest::original($piece->id)])->order;
        $this->assertNotNull($order);
        $cornelia = $this->administrator();
        $this->actingAs($cornelia);

        $this->assertFalse($this->studioOrder($order, $cornelia)['can']['end'], 'not while a page that may exist could still be paid');

        $this->travel(3)->days();
        $page = $this->studioOrder($order, $cornelia);
        $this->assertTrue($page['can']['end']);

        $this->post('/studio/orders/'.$order->id.'/end', ['reason' => '', 'understood' => true])->assertSessionHasErrors('reason');
        $this->post('/studio/orders/'.$order->id.'/end', ['reason' => 'The buyer wrote that she gave up.', 'understood' => false])->assertSessionHasErrors('understood');
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);

        $answer = $this->answerTo($this->post('/studio/orders/'.$order->id.'/end', ['reason' => 'The buyer wrote that she gave up.', 'understood' => true]), $order);

        $this->assertSame('success', $answer['type'] ?? null);
        $this->assertStringStartsWith('The order is ended, and what it held can be bought again.', $answer['message'] ?? '');
        $this->assertSame(PaymentState::NotCompleted, $order->refresh()->payment_state);
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
        $this->assertSame('The buyer wrote that she gave up.', $this->checkoutOf($order)->ended_why);
        $this->assertContains(ActivityAction::OrderEnded->value.' | Order '.$order->number.': ended by hand; no payment page was ever offered', $this->activity());

        $page = $this->studioOrder($order, $cornelia);
        $this->assertFalse($page['can']['end']);
        $this->assertStringContainsString('The buyer wrote that she gave up.', implode("\n", array_column($page['history'], 'text')));

        // Twice does it once.
        $again = $this->answerTo($this->post('/studio/orders/'.$order->id.'/end', ['reason' => 'Once more.', 'understood' => true]), $order);
        $this->assertSame('warning', $again['type'] ?? null);
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::OrderEnded)->count());
    }

    public function test_an_ordinary_unpaid_order_cannot_be_ended_by_hand(): void
    {
        $order = $this->unpaidOrder(withPrint: false);

        $answer = $this->answerTo($this->actingAs($this->administrator())->post('/studio/orders/'.$order->id.'/end', ['reason' => 'I would like to.', 'understood' => true]), $order);

        $this->assertSame('warning', $answer['type'] ?? null);
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::OrderEnded)->count());
    }

    public function test_checking_a_payment_again_takes_in_what_the_provider_says_and_answers_in_a_sentence(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        $this->actingAs($this->administrator());

        $same = $this->answerTo($this->post('/studio/orders/'.$order->id.'/check'), $order);
        $this->assertSame(['type' => 'success', 'message' => 'Checked with the payment provider just now. Nothing has changed: the order is still “Waiting for payment”.'], $same);

        // Paid at the provider; its message never arrived.
        Control::pay($this->referenceOf($order), $this->markedBuyer());
        $changed = $this->answerTo($this->post('/studio/orders/'.$order->id.'/check'), $order);

        $this->assertSame('Checked with the payment provider. The order has changed: it is now “To send”. Pack it and send it, then mark it as sent.', $changed['message'] ?? null);
        $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
        $this->assertSame(2, ActivityLogEntry::query()->where('action', ActivityAction::OrderPaymentChecked)->where('summary', 'Order '.$order->number)->count());
    }

    public function test_a_check_that_cannot_reach_the_provider_says_so_and_changes_nothing(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        Control::script('facts', Control::UNREACHABLE, times: null);

        $answer = $this->answerTo($this->actingAs($this->administrator())->post('/studio/orders/'.$order->id.'/check'), $order);

        $this->assertSame('warning', $answer['type'] ?? null);
        $this->assertStringNotContainsStringIgnoringCase('gateway', $answer['message'] ?? '');
        $this->assertStringNotContainsStringIgnoringCase('exception', $answer['message'] ?? '');
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
    }

    // Needs attention -----------------------------------------------------------

    /**
     * @return array<string, array{0: AttentionReason}>
     */
    public static function reasons(): array
    {
        $reasons = [];

        foreach (AttentionReason::cases() as $reason) {
            $reasons[$reason->value] = [$reason];
        }

        return $reasons;
    }

    #[DataProvider('reasons')]
    public function test_every_reason_an_order_needs_attention_is_explained_in_plain_words(AttentionReason $reason): void
    {
        foreach ([$this->paidOrder(withPrint: false), $this->unpaidOrder(withPrint: false)] as $order) {
            $order->raiseAttention($reason, 'Internal words: checkout.session.completed evt_123 SQLSTATE');
            $page = $this->studioOrder($order->refresh());

            $this->assertSame('Needs your attention', $page['status']['label']);
            $this->assertSame('Read what happened below, and follow its steps.', $page['status']['next']);
            // The provider may have taken money the site has not recorded.
            $this->assertSame($order->payment_state->wasPaid(), $page['payment'] !== 'Not marked as paid.');
            $guide = $page['attention'];
            $this->assertNotNull($guide);

            foreach (['label', 'happened', 'siteDid'] as $part) {
                $this->assertGreaterThan(10, mb_strlen($guide[$part]), $part);
            }

            $this->assertNotEmpty($guide['steps']);
            $words = implode(' ', [$guide['label'], $guide['happened'], $guide['siteDid'], ...$guide['steps']]);

            foreach (['stripe', 'webhook', 'gateway', 'checkout session', 'payment intent', 'reconcil', ':number'] as $jargon) {
                $this->assertStringNotContainsStringIgnoringCase($jargon, $words, $reason->value);
            }

            if (AttentionGuide::noteIsTechnical($reason)) {
                $this->assertNull($guide['recorded'], 'what the site wrote for itself is kept for the person who looks after the site');
                $this->assertContains('Internal words: checkout.session.completed evt_123 SQLSTATE', array_column($page['technical'], 'value'));
            }
        }
    }

    public function test_settling_needs_a_note_is_done_once_and_is_logged(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $order->raiseAttention(AttentionReason::Disputed, 'The buyer disputed the payment.');
        $cornelia = $this->administrator();
        $this->actingAs($cornelia);

        $this->post('/studio/orders/'.$order->id.'/settled', ['done' => ' '])->assertSessionHasErrors('done');
        $this->assertTrue($order->refresh()->needsAttention());

        $answer = $this->answerTo($this->post('/studio/orders/'.$order->id.'/settled', ['done' => 'Answered the dispute with the provider on Tuesday.']), $order);
        $this->assertSame(['type' => 'success', 'message' => 'Marked as settled. Your note is kept in the order’s history.'], $answer);

        $order->refresh();
        $this->assertFalse($order->needsAttention());
        $this->assertSame($cornelia->id, $order->attention_resolved_by);

        $again = $this->answerTo($this->post('/studio/orders/'.$order->id.'/settled', ['done' => 'Something else entirely.']), $order);
        $this->assertSame(['type' => 'warning', 'message' => 'This was already marked as settled.'], $again);
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::OrderAttentionSettled)->count());

        $page = $this->studioOrder($order, $cornelia);
        $this->assertNull($page['attention']);
        $this->assertSame('To send', $page['status']['label']);
        $history = implode("\n", array_column($page['history'], 'text'));
        $this->assertStringContainsString('Answered the dispute with the provider on Tuesday.', $history);
        $this->assertStringNotContainsString('Something else entirely.', $history);
    }

    // The private note ----------------------------------------------------------

    public function test_the_private_note_is_saved_when_asked_and_never_over_someone_elses(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $this->actingAs($this->administrator());

        $answer = $this->answerTo($this->put('/studio/orders/'.$order->id.'/note', ['note' => "Wrap it well.\r\nShe collects herons.", 'was' => '']), $order);
        $this->assertSame('The note is saved.', $answer['message'] ?? null);
        $this->assertSame("Wrap it well.\nShe collects herons.", $order->refresh()->studio_note);
        $this->assertSame("Wrap it well.\nShe collects herons.", $this->studioOrder($order)['note']);

        // Her page still shows the note as it was before someone else changed it.
        $this->put('/studio/orders/'.$order->id.'/note', ['note' => 'Mine instead', 'was' => ''])->assertSessionHasErrors('note');
        $this->assertSame("Wrap it well.\nShe collects herons.", $order->refresh()->studio_note);

        $this->put('/studio/orders/'.$order->id.'/note', ['note' => str_repeat('x', OrderController::NOTE_MAX + 1), 'was' => $order->studio_note])->assertSessionHasErrors('note');

        $this->answerTo($this->put('/studio/orders/'.$order->id.'/note', ['note' => '', 'was' => "Wrap it well.\nShe collects herons."]), $order);
        $this->assertNull($order->refresh()->studio_note);

        $entries = ActivityLogEntry::query()->where('action', ActivityAction::OrderNoteSaved)->get();
        $this->assertCount(2, $entries);
        $this->assertSame('Order '.$order->number, $entries[0]->summary, 'never what the note says');

        // The buyer never sees it.
        $this->put('/studio/orders/'.$order->id.'/note', ['note' => 'PRIVATE-WORDS', 'was' => '']);
        $this->assertStringNotContainsString('PRIVATE-WORDS', (string) $this->get('/order/'.$order->public_token)->getContent());
    }

    // An item that will not be sent, and putting a piece back -------------------

    public function test_an_item_that_will_not_be_sent_leaves_the_rest_of_the_order_alone_and_asks_for_its_refund(): void
    {
        $order = $this->paidOrder();
        [$original, $print] = $order->items->all();
        $cornelia = $this->administrator();
        $this->actingAs($cornelia);

        // Before she says so, each item's question can name what it would
        // leave to refund: that item's own price.
        $page = $this->studioOrder($order, $cornelia);
        $this->assertSame(['$120.00', '$90.00'], array_column($page['lines'], 'owedIfDeclined'));

        $answer = $this->answerTo($this->post('/studio/orders/'.$order->id.'/items/'.$print->id.'/will-not-be-sent'), $order);
        $this->assertSame(
            'Marked “Heron at Dusk” (print, A4, 2 copies) as “will not be sent”. No money has moved: refund $90.00 at the payment provider, '
            .'and this page will show the refund when the provider confirms it. The buyer has not been told; write to them yourself.',
            $answer['message'] ?? null,
            'the original and the print share a title: the answer says which, and how much',
        );
        $this->assertSame($cornelia->id, $print->refresh()->declined_by);

        $page = $this->studioOrder($order, $cornelia);
        $this->assertSame(['$210.00', null], array_column($page['lines'], 'owedIfDeclined'), 'the other item would add to what is owed; this one is said already');
        $this->assertContains('Cornelia Example said “Heron at Dusk” (print, A4, 2 copies) will not be sent.', array_column($page['history'], 'text'));
        $this->assertSame('To send', $page['status']['label'], 'the original still goes');
        $this->assertSame(['To send', 'Will not be sent'], array_map(fn (array $line): string => $line['state']['label'], $page['lines']));
        $this->assertSame('$90.00', $page['totals']['owed']);
        $this->assertFalse($page['lines'][1]['canSend']);
        $this->assertTrue($page['lines'][1]['canUndecline']);

        // Once the rest has gone, the line beside "Refund $90.00" does not
        // say that everything went.
        $original->forceFill(['sending_state' => SendingState::Sent])->save();
        $this->assertSame('Everything else has been sent.', $this->studioOrder($order->refresh(), $cornelia)['sending']);

        // It cannot go in a parcel.
        $this->post('/studio/orders/'.$order->id.'/sent', ['items' => [$print->id], 'tell_buyer' => false])->assertSessionHasErrors('items');

        // The rest is sent: what remains is the refund.
        $this->post('/studio/orders/'.$order->id.'/sent', ['items' => [$original->id], 'tell_buyer' => false]);
        $page = $this->studioOrder($order, $cornelia);
        $this->assertSame('To refund', $page['status']['label']);
        $this->assertSame('Something in it will not be sent. Refund $90.00 at the payment provider.', $page['status']['next']);
        $this->assertSame('sent', $this->get('/order/'.$order->public_token)->viewData('page')['props']['order']['state']);

        // The refund is made at the provider, and arrives.
        $this->deliver(Control::refund($this->referenceOf($order), 9000))->assertOk();
        $page = $this->studioOrder($order->refresh(), $cornelia);
        $this->assertSame('Partly refunded', $page['status']['label']);
        $this->assertSame('$90.00', $page['totals']['refunded']);
        $this->assertNull($page['totals']['owed']);

        $this->assertContains(ActivityAction::OrderItemDeclined->value.' | Order '.$order->number.': said “Heron at Dusk” (print, A4, 2 copies) will not be sent', $this->activity());
    }

    public function test_the_question_and_the_answer_say_so_when_an_earlier_refund_already_covers_the_item(): void
    {
        $order = $this->paidOrder();
        [, $print] = $order->items->all();
        $cornelia = $this->administrator();
        $this->actingAs($cornelia);

        // She refunded the prints at the provider first, and says so afterwards.
        $this->deliver(Control::refund($this->referenceOf($order), 9000))->assertOk();

        $page = $this->studioOrder($order->refresh(), $cornelia);
        $this->assertSame(['$30.00', null], array_column($page['lines'], 'owedIfDeclined'), 'the amounts are the server’s: each price less what was given back');

        $answer = $this->answerTo($this->post('/studio/orders/'.$order->id.'/items/'.$print->id.'/will-not-be-sent'), $order);
        $this->assertSame(
            'Marked “Heron at Dusk” (print, A4, 2 copies) as “will not be sent”. No money has moved: what has already been refunded covers it. '
            .'The buyer has not been told; write to them yourself.',
            $answer['message'] ?? null,
        );
        $this->assertNull($this->studioOrder($order, $cornelia)['totals']['owed']);
    }

    public function test_cancelling_is_not_offered_while_the_payment_does_not_add_up_and_the_page_says_why(): void
    {
        $order = $this->unpaidOrder(withPrint: false);
        $reference = $this->referenceOf($order);
        $cornelia = $this->administrator();
        $this->actingAs($cornelia);

        $page = $this->studioOrder($order, $cornelia);
        $this->assertTrue($page['can']['cancel']);
        $this->assertNull($page['cannotCancel']);

        // The provider says it took an amount that is not the order's.
        Control::misstate($reference, ['total_cents' => 99]);
        $this->deliver(Control::pay($reference, $this->markedBuyer()));
        $this->assertSame(AttentionReason::AmountMismatch, $order->refresh()->attention_reason);
        $this->assertSame(PaymentState::Waiting, $order->payment_state);

        $page = $this->studioOrder($order, $cornelia);
        $this->assertFalse($page['can']['cancel'], 'it would only be refused');
        $this->assertStringContainsString('cannot be cancelled here while its payment does not add up', (string) $page['cannotCancel']);
        $this->assertStringContainsString('“Needs your attention”', (string) $page['cannotCancel']);

        // The service still decides for itself, whatever the page offers.
        $refused = $this->answerTo($this->post('/studio/orders/'.$order->id.'/cancel'), $order);
        $this->assertSame('warning', $refused['type'] ?? null);
        $this->assertStringStartsWith('The order was not cancelled: what the payment provider says about its payment does not add up.', $refused['message'] ?? '');
        $this->assertSame(PaymentState::Waiting, $order->refresh()->payment_state);
        $this->assertTrue(Reservation::query()->where('order_id', $order->id)->live()->exists(), 'what it holds is kept');
    }

    public function test_cancelling_stays_offered_for_reasons_that_do_not_rule_it_out(): void
    {
        $cornelia = $this->administrator();

        // The provider could not be reached for a long time: cancelling
        // may well go through the next time it is tried.
        $order = $this->unpaidOrder(withPrint: false);
        $order->raiseAttention(AttentionReason::HeldTooLong, 'Could not be asked.');
        $page = $this->studioOrder($order->refresh(), $cornelia);
        $this->assertTrue($page['can']['cancel']);
        $this->assertNull($page['cannotCancel']);

        // A paid order is never offered it, and needs no sentence either.
        $paid = $this->paidOrder(withPrint: false);
        $paid->raiseAttention(AttentionReason::AmountMismatch, 'Does not add up.');
        $page = $this->studioOrder($paid->refresh(), $cornelia);
        $this->assertFalse($page['can']['cancel']);
        $this->assertNull($page['cannotCancel']);
    }

    public function test_will_not_be_sent_can_be_taken_back_and_is_refused_where_it_makes_no_sense(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $item = $order->items->firstOrFail();
        $unpaid = $this->unpaidOrder(withPrint: false);
        $this->actingAs($this->administrator());

        $this->post('/studio/orders/'.$order->id.'/items/'.$item->id.'/will-not-be-sent');
        $this->assertTrue($item->refresh()->isDeclined());
        $twice = $this->answerTo($this->post('/studio/orders/'.$order->id.'/items/'.$item->id.'/will-not-be-sent'), $order);
        $this->assertSame('warning', $twice['type'] ?? null);

        $back = $this->answerTo($this->post('/studio/orders/'.$order->id.'/items/'.$item->id.'/will-be-sent'), $order);
        $this->assertSame('That item is waiting to be sent again.', $back['message'] ?? null);
        $this->assertFalse($item->refresh()->isDeclined());
        $this->assertNull($item->declined_by);

        $refused = $this->answerTo($this->post('/studio/orders/'.$unpaid->id.'/items/'.$unpaid->items->firstOrFail()->id.'/will-not-be-sent'), $unpaid);
        $this->assertSame('warning', $refused['type'] ?? null);
        $this->assertFalse($unpaid->items->firstOrFail()->refresh()->isDeclined());

        // Sent is sent.
        $this->post('/studio/orders/'.$order->id.'/sent', ['items' => [$item->id], 'tell_buyer' => false]);
        $this->assertSame('warning', $this->answerTo($this->post('/studio/orders/'.$order->id.'/items/'.$item->id.'/will-not-be-sent'), $order)['type'] ?? null);
        $this->assertFalse($item->refresh()->isDeclined());
    }

    public function test_a_refunded_piece_stays_sold_until_she_puts_it_back_on_sale(): void
    {
        $order = $this->paidOrder(withPrint: false);
        $piece = $this->boughtPiece;
        $item = $order->items->firstOrFail();
        $cornelia = $this->administrator();
        $this->actingAs($cornelia);

        $this->assertFalse(PutBackOnSale::allows($order, $item));
        $refused = $this->answerTo($this->post('/studio/orders/'.$order->id.'/items/'.$item->id.'/back-on-sale'), $order);
        $this->assertSame('warning', $refused['type'] ?? null);
        $this->assertSame(Availability::Sold, $piece?->refresh()->availability);

        $this->deliver(Control::refund($this->referenceOf($order)))->assertOk();
        $this->assertSame(Availability::Sold, $piece?->refresh()->availability, 'a refund alone gives nothing back');
        $page = $this->studioOrder($order->refresh(), $cornelia);
        $this->assertSame('Refunded', $page['status']['label']);
        $this->assertTrue($page['lines'][0]['canPutBack']);

        $answer = $this->answerTo($this->post('/studio/orders/'.$order->id.'/items/'.$item->id.'/back-on-sale'), $order);
        $this->assertSame('“Heron at Dusk” (original) is back on sale: it can be bought again.', $answer['message'] ?? null);
        $this->assertSame(Availability::Available, $piece?->refresh()->availability);
        $this->assertSame(ReservationState::Released, Reservation::query()->where('order_id', $order->id)->sole()->state);
        $this->assertContains(ActivityAction::OrderPutBackOnSale->value.' | Order '.$order->number.': put “Heron at Dusk” (original) back on sale', $this->activity());

        // Twice does it once, and someone else can now buy it.
        $this->assertSame('warning', $this->answerTo($this->post('/studio/orders/'.$order->id.'/items/'.$item->id.'/back-on-sale'), $order)['type'] ?? null);
        $this->assertFalse($this->studioOrder($order, $cornelia)['lines'][0]['canPutBack']);
        $this->assertNotNull($piece);
        $this->orderAtThePaymentPage(LineRequest::original($piece->id));
    }

    public function test_copies_of_a_print_go_back_on_sale_the_same_way(): void
    {
        $order = $this->paidOrder();
        $print = $this->boughtPrint;
        $this->assertNotNull($print);
        $item = $order->items->last();
        $this->assertNotNull($item);
        $this->actingAs($this->administrator());

        $this->deliver(Control::refund($this->referenceOf($order)))->assertOk();
        $held = fn (): int => (int) Reservation::query()->where('print_option_id', $print->id)->live()->sum('quantity');
        $this->assertSame(2, $held());

        $this->post('/studio/orders/'.$order->id.'/items/'.$item->id.'/back-on-sale');

        $this->assertSame(0, $held());
    }

    // What the activity log may hold --------------------------------------------

    public function test_nothing_the_studio_does_to_an_order_writes_the_buyers_details_to_the_activity_log(): void
    {
        $order = $this->paidOrder();
        [$original, $print] = $order->items->all();
        $base = '/studio/orders/'.$order->id;
        $this->actingAs($this->administrator());

        $this->post($base.'/items/'.$print->id.'/will-not-be-sent');
        $this->post($base.'/items/'.$print->id.'/will-be-sent');
        $this->post($base.'/sent', ['items' => [$print->id], 'carrier' => 'USPS', 'tracking' => 'TRACK-1', 'tell_buyer' => true]);
        $this->delete($base.'/parcels/'.Shipment::query()->sole()->id);
        $this->post($base.'/sent', ['items' => [$original->id, $print->id], 'tell_buyer' => true]);
        $this->put($base.'/note', ['note' => 'Zephyrine Quillfeather rang about 77 Marker Lane', 'was' => '']);
        $this->post($base.'/check');
        $order->refresh()->raiseAttention(AttentionReason::Disputed, 'Zephyrine Quillfeather disputed it.');
        $this->post($base.'/settled', ['done' => 'Wrote to Zephyrine Quillfeather at zq.marker@example.com']);
        $this->deliver(Control::refund($this->referenceOf($order)))->assertOk();
        $this->post($base.'/items/'.$original->id.'/back-on-sale');

        $unpaid = $this->unpaidOrder(withPrint: false);
        $this->post('/studio/orders/'.$unpaid->id.'/cancel');

        $entries = ActivityLogEntry::query()->get();
        $actions = $entries->map(fn (ActivityLogEntry $entry): string => $entry->action->value)->unique()->values()->all();

        foreach ([
            ActivityAction::OrderItemDeclined, ActivityAction::OrderItemNotDeclined, ActivityAction::OrderSent, ActivityAction::OrderNotSentAfterAll,
            ActivityAction::OrderNoteSaved, ActivityAction::OrderPaymentChecked, ActivityAction::OrderAttentionSettled, ActivityAction::OrderPutBackOnSale,
            ActivityAction::OrderCancelled,
        ] as $expected) {
            $this->assertContains($expected->value, $actions);
        }

        foreach ($entries as $entry) {
            foreach (self::BUYER_MARKERS as $marker) {
                $this->assertStringNotContainsStringIgnoringCase($marker, $entry->summary, $entry->action->value);
            }

            if (str_starts_with($entry->action->value, 'order')) {
                $this->assertSame('Order', $entry->subject_type);
                $this->assertStringContainsString('Order ', $entry->summary);
                $this->assertNotNull($entry->user_id);
            }
        }

        $this->assertSame(OrderEmails::SENT, OrderEmail::query()->where('kind', 'sent')->latest('id')->value('outcome'));
    }
}
