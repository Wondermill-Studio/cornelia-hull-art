<?php

namespace Tests\Feature\Shop;

use App\Enums\AttentionReason;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Enums\SendingState;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Refund;
use App\Models\User;
use App\Shop\Orders\OrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * An order's one plain status (App\Shop\Orders\OrderStatus) is decided in
 * PHP for an order in hand and written once more as SQL for the list's
 * order and filters. These hold the two to each other over every
 * combination of payment, sending, declined items, refunds, attention
 * and cancelling that an order can be in.
 */
class OrderStatusTest extends TestCase
{
    use RefreshDatabase;

    private const FILTER_OF = [
        'attention' => 'to-do', 'to_send' => 'to-do', 'to_refund' => 'to-do',
        'waiting' => 'waiting', 'sent' => 'sent', 'partly_refunded' => 'sent',
        'refunded' => 'refunded', 'cancelled' => 'not-paid', 'not_completed' => 'not-paid',
    ];

    /**
     * @param  list<array{0: SendingState, 1: bool}>  $items  Each item's sending state, and whether it was declined.
     */
    private function order(PaymentState $payment, array $items, int $refundedCents = 0, bool $attention = false, bool $settled = false, bool $cancelled = false): Order
    {
        $order = Order::factory()->create();

        foreach ($items as [$sending, $declined]) {
            OrderItem::factory()->for($order)->create([
                'unit_price_cents' => 5000,
                'sending_state' => $sending,
                'declined_at' => $declined ? now() : null,
            ]);
        }

        if ($refundedCents > 0) {
            Refund::factory()->for($order)->create(['amount_cents' => $refundedCents]);
            // One that did not go through counts for nothing.
            Refund::factory()->for($order)->create(['amount_cents' => 99999, 'state' => RefundState::Failed]);
        }

        DB::table('orders')->where('id', $order->id)->update([
            'payment_state' => $payment->value,
            'cancelled_at' => $cancelled ? now() : null,
        ]);

        $order->refresh();

        if ($attention) {
            $order->raiseAttention(AttentionReason::Other, 'Something.');

            if ($settled) {
                $order->refresh()->resolveAttention(User::factory()->owner()->create(), 'Done.');
            }
        }

        return $order->refresh()->load('items');
    }

    public function test_the_status_in_php_and_the_list_in_sql_agree_for_every_kind_of_order(): void
    {
        $to = [SendingState::ToSend, false];
        $sent = [SendingState::Sent, false];
        $declined = [SendingState::ToSend, true];
        $notYet = [SendingState::NotYet, false];

        $expected = [];
        $add = function (OrderStatus $status, Order $order) use (&$expected): void {
            $expected[$order->id] = $status;
        };

        $add(OrderStatus::Waiting, $this->order(PaymentState::Waiting, [$notYet]));
        $add(OrderStatus::Attention, $this->order(PaymentState::Waiting, [$notYet], attention: true));
        $add(OrderStatus::Waiting, $this->order(PaymentState::Waiting, [$notYet], attention: true, settled: true));
        $add(OrderStatus::NotCompleted, $this->order(PaymentState::NotCompleted, [$notYet]));
        $add(OrderStatus::Cancelled, $this->order(PaymentState::NotCompleted, [$notYet], cancelled: true));
        $add(OrderStatus::Attention, $this->order(PaymentState::NotCompleted, [$notYet], attention: true));
        $add(OrderStatus::Attention, $this->order(PaymentState::NotCompleted, [$notYet], attention: true, cancelled: true));
        $add(OrderStatus::ToSend, $this->order(PaymentState::Paid, [$to]));
        $add(OrderStatus::ToSend, $this->order(PaymentState::Paid, [$to, $sent]));
        $add(OrderStatus::ToSend, $this->order(PaymentState::Paid, [$to, $declined]));
        $add(OrderStatus::ToSend, $this->order(PaymentState::PartlyRefunded, [$to, $sent], refundedCents: 1000));
        $add(OrderStatus::Attention, $this->order(PaymentState::Paid, [$to], attention: true));
        $add(OrderStatus::ToSend, $this->order(PaymentState::Paid, [$to], attention: true, settled: true));
        $add(OrderStatus::Sent, $this->order(PaymentState::Paid, [$sent, $sent]));
        $add(OrderStatus::ToRefund, $this->order(PaymentState::Paid, [$sent, $declined]));
        $add(OrderStatus::ToRefund, $this->order(PaymentState::Paid, [$declined]));
        $add(OrderStatus::ToRefund, $this->order(PaymentState::PartlyRefunded, [$sent, $declined], refundedCents: 4999));
        $add(OrderStatus::PartlyRefunded, $this->order(PaymentState::PartlyRefunded, [$sent, $declined], refundedCents: 5000));
        $add(OrderStatus::PartlyRefunded, $this->order(PaymentState::PartlyRefunded, [$sent], refundedCents: 700));
        $add(OrderStatus::Refunded, $this->order(PaymentState::Refunded, [$sent], refundedCents: 5900));
        $add(OrderStatus::Refunded, $this->order(PaymentState::Refunded, [$to, $declined], refundedCents: 10900));
        $add(OrderStatus::Attention, $this->order(PaymentState::Refunded, [$sent], refundedCents: 5900, attention: true));

        $ranks = DB::table('orders')->selectRaw('id, '.OrderStatus::RANK.' as position')->pluck('position', 'id');

        foreach ($expected as $id => $status) {
            $order = Order::query()->with('items')->findOrFail($id);

            $this->assertSame($status, OrderStatus::of($order), 'order '.$id);
            $this->assertSame($status->rankInList(), (int) $ranks[$id], 'the list puts order '.$id.' ('.$status->value.') where its status says');
            $this->assertNotSame('', $status->next($order));
            $this->assertNotSame('', $status->label());
            $this->assertSame($status->rankInList() < 2, $status->needsDoing());
        }

        foreach (OrderStatus::FILTERS as $filter) {
            $query = Order::query();
            OrderStatus::only($query, $filter);
            $found = $query->pluck('id')->sort()->values()->all();

            $want = collect($expected)->filter(fn (OrderStatus $status): bool => $filter === 'open'
                ? ! in_array($status, [OrderStatus::Cancelled, OrderStatus::NotCompleted], true)
                : self::FILTER_OF[$status->value] === $filter)->keys()->sort()->values()->all();

            $this->assertSame($want, $found, 'the filter "'.$filter.'"');
        }

        // Every status is one the filters know, and every status was tried.
        $this->assertSame([], array_diff(array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::cases()), array_keys(self::FILTER_OF)));
        $this->assertCount(count(OrderStatus::cases()), collect($expected)->map(fn (OrderStatus $status): string => $status->value)->unique());
    }
}
