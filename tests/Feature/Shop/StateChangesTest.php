<?php

namespace Tests\Feature\Shop;

use App\Enums\AttentionReason;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\QuoteState;
use App\Enums\ReservationState;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\Quote;
use App\Models\Reservation;
use App\Models\User;
use App\Payments\RefusalCode;
use App\Shop\StateChange;
use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Every change of state of the shop, tried from every state (plan section
 * 6, step 3): it happens exactly where the state's table allows it, says
 * so, stamps its time, and asked for again changes nothing.
 */
class StateChangesTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_orders_payment_changes_from_exactly_the_states_allowed(): void
    {
        $this->assertChanges(
            fn () => Order::factory()->create(),
            'payment_state',
            PaymentState::cases(),
            [
                'paid' => [fn (Order $order) => $order->markPaid(), 'paid_at'],
                'not_completed' => [fn (Order $order) => $order->markNotCompleted(), 'not_completed_at'],
                'partly_refunded' => [fn (Order $order) => $order->markPartlyRefunded(), 'refunded_at'],
                'refunded' => [fn (Order $order) => $order->markRefunded(), 'refunded_at'],
            ],
        );
    }

    public function test_a_checkout_changes_from_exactly_the_states_allowed(): void
    {
        $this->assertChanges(
            fn () => Checkout::factory()->create(),
            'state',
            CheckoutState::cases(),
            [
                'open' => [fn (Checkout $checkout) => $checkout->markOpen('ref_'.$checkout->id, 'https://pay.example/'.$checkout->id), 'opened_at'],
                'paid' => [fn (Checkout $checkout) => $checkout->markPaid(), 'paid_at'],
                'closed' => [fn (Checkout $checkout) => $checkout->markClosed(), 'closed_at'],
                'failed' => [fn (Checkout $checkout) => $checkout->markFailed(RefusalCode::Other), 'failed_at'],
                'ended' => [fn (Checkout $checkout) => $checkout->markEnded(null, 'Never offered.'), 'ended_at'],
            ],
        );
    }

    public function test_a_quote_changes_from_exactly_the_states_allowed(): void
    {
        $newer = Quote::factory()->create();

        $this->assertChanges(
            fn () => Quote::factory()->create(),
            'state',
            QuoteState::cases(),
            [
                'being_withdrawn' => [fn (Quote $quote) => $quote->beginWithdrawing(), 'being_withdrawn_at'],
                'withdrawn' => [fn (Quote $quote) => $quote->withdraw(), 'withdrawn_at'],
                'replaced' => [fn (Quote $quote) => $quote->markReplacedBy($newer), 'replaced_at'],
                'expired' => [fn (Quote $quote) => $quote->expire(), 'expired_at'],
                'paid' => [fn (Quote $quote) => $quote->markPaid(), 'paid_at'],
            ],
        );
    }

    public function test_a_reservation_is_taken_released_and_given_back_from_exactly_the_states_allowed(): void
    {
        // Two ways lead to "released", so each method is tried by itself.
        $methods = [
            'take' => [fn (Reservation $r) => $r->take(), ReservationState::Taken, [ReservationState::Held], 'taken_at'],
            'release' => [fn (Reservation $r) => $r->release(), ReservationState::Released, [ReservationState::Held], 'released_at'],
            'giveBack' => [fn (Reservation $r) => $r->giveBack(), ReservationState::Released, [ReservationState::Taken], 'released_at'],
        ];

        foreach ($methods as $name => [$method, $to, $allowedFrom, $stamp]) {
            foreach (ReservationState::cases() as $from) {
                $reservation = Reservation::factory()->create();
                DB::table('reservations')->where('id', $reservation->id)->update(['state' => $from->value]);
                $reservation = $reservation->fresh();
                $allowed = in_array($from, $allowedFrom, true);

                $this->assertSame($allowed, $method($reservation), "{$name}() from {$from->value}");
                $this->assertSame($allowed ? $to : $from, $reservation->fresh()->state, "{$name}() from {$from->value}");
                $this->assertSame($allowed, $reservation->fresh()->getAttribute($stamp) !== null);
                $this->assertFalse($method($reservation), "{$name}() a second time");
            }
        }

        // Time alone is never one of the ways: only release() releases a hold.
        $this->assertSame([ReservationState::Held, ReservationState::Taken], ReservationState::thatCanBecome(ReservationState::Released));
    }

    public function test_a_change_is_one_conditional_statement_and_the_model_then_holds_what_the_database_holds(): void
    {
        $order = Order::factory()->create();
        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $this->travelTo(now()->startOfSecond());
        $this->assertTrue($order->markPaid());

        $this->assertCount(1, $statements);
        $this->assertStringStartsWith('update `orders` set `payment_state` = ?', $statements[0]);
        $this->assertStringContainsString('where `orders`.`id` = ? and `payment_state` in (?)', $statements[0]);

        $this->assertSame(PaymentState::Paid, $order->payment_state);
        $this->assertTrue($order->paid_at?->equalTo(now()));
        $this->assertFalse($order->isDirty(), 'nothing is left for a later save to write again');
        $this->assertTrue($order->fresh()?->paid_at?->equalTo(now()));
        $this->assertTrue($order->fresh()?->updated_at?->equalTo(now()));
    }

    public function test_two_copies_of_a_record_cannot_both_make_the_same_change(): void
    {
        $order = Order::factory()->create();
        $elsewhere = Order::query()->findOrFail($order->id);

        // As a message delivered twice, or the webhook and reconciliation at once.
        $this->assertTrue($order->markPaid());
        $this->assertFalse($elsewhere->markPaid());
        $this->assertSame(PaymentState::Waiting, $elsewhere->payment_state, 'a copy that was refused is left as it was read');
        $this->assertSame(PaymentState::Paid, $elsewhere->refresh()->payment_state);

        // "Expired" after "paid": refused, and paid stays paid.
        $this->assertFalse($elsewhere->markNotCompleted());
        $this->assertSame(PaymentState::Paid, $order->fresh()?->payment_state);
        $this->assertNull($order->fresh()?->not_completed_at);

        $reservation = Reservation::factory()->create();
        $copy = Reservation::query()->findOrFail($reservation->id);
        $this->assertTrue($reservation->take());
        $this->assertFalse($copy->release(), 'what was paid for is not released as an expired hold');
        $this->assertSame(ReservationState::Taken, $reservation->fresh()?->state);
    }

    public function test_no_change_is_tried_that_the_table_does_not_allow_or_on_a_record_not_yet_stored(): void
    {
        $order = Order::factory()->create();

        $this->assertFalse(StateChange::apply($order, 'payment_state', PaymentState::Waiting, PaymentState::thatCanBecome(PaymentState::Waiting)));
        $this->assertFalse(StateChange::apply(new Order, 'payment_state', PaymentState::Paid, [PaymentState::Waiting]));
        $this->assertSame(PaymentState::Waiting, $order->fresh()?->payment_state);
    }

    public function test_opening_a_checkout_records_the_gateways_reference_and_failing_one_says_why(): void
    {
        $checkout = Checkout::factory()->create();

        $this->assertTrue($checkout->markOpen('ref_abc', 'https://pay.example/abc'));
        $this->assertSame(['ref_abc', 'https://pay.example/abc'], [$checkout->fresh()?->gateway_reference, $checkout->fresh()?->page_url]);
        // A second answer for the same request changes nothing.
        $this->assertFalse($checkout->markOpen('ref_other', 'https://pay.example/other'));
        $this->assertSame('ref_abc', $checkout->fresh()?->gateway_reference);

        $refused = Checkout::factory()->create();
        // A code of the site's own is kept, never the gateway's words (finding R-10).
        $this->assertTrue($refused->markFailed(RefusalCode::NothingToPay));
        $this->assertSame(RefusalCode::NothingToPay, $refused->fresh()?->failure_code);
        $this->assertFalse(Schema::hasColumn('checkouts', 'failure_reason'));
        $this->assertNull($refused->fresh()?->gateway_reference);
    }

    public function test_a_replaced_quote_names_the_one_that_replaced_it(): void
    {
        // A request has one quote at a time (the database's own rule), so
        // the earlier one gives way first and is told which followed it.
        $old = Quote::factory()->create();
        $this->assertTrue($old->markReplaced());
        $this->assertFalse($old->isOpen());
        $new = Quote::factory()->create(['request_id' => $old->request_id]);
        $old->noteReplacement($new);

        $this->assertSame($new->id, $old->fresh()?->replaced_by_id);
        $this->assertSame(QuoteState::Replaced, $old->fresh()?->state);
        $this->assertTrue($new->isOpen());

        // Paid before it could be withdrawn: the payment stands (plan section 9).
        $late = Quote::factory()->create();
        $this->assertTrue($late->beginWithdrawing());
        $this->assertFalse($late->isOpen(), 'the invitation ends at once');
        $this->assertTrue($late->markPaid());
        $this->assertFalse($late->withdraw());
        $this->assertSame(QuoteState::Paid, $late->fresh()?->state);
    }

    public function test_attention_is_raised_once_and_kept_as_history_when_settled(): void
    {
        $order = Order::factory()->create();
        $copy = Order::query()->findOrFail($order->id);
        $this->assertFalse($order->needsAttention());
        $this->assertFalse($order->resolveAttention(null, 'Nothing to settle.'));

        $this->assertTrue($order->raiseAttention(AttentionReason::AmountMismatch, 'The payment was for $10.00 and the order is for $129.00. Nothing was marked paid.'));
        $this->assertFalse($copy->raiseAttention(AttentionReason::WrongOrder, 'A second report of the same thing.'), 'the first open reason is kept');

        $order = $order->fresh();
        $this->assertTrue($order->needsAttention());
        $this->assertSame(AttentionReason::AmountMismatch, $order->attention_reason);
        $this->assertStringContainsString('Nothing was marked paid', (string) $order->attention_note);
        $this->assertSame([$order->id], Order::query()->needingAttention()->pluck('id')->all());
        // Attention changes nothing else: not the payment, not what is held.
        $this->assertSame(PaymentState::Waiting, $order->payment_state);

        $owner = User::factory()->owner()->create();
        $this->assertTrue($order->resolveAttention($owner, 'Refunded the $10.00 in the dashboard.'));
        $this->assertFalse($copy->resolveAttention($owner, 'Again.'));

        $order = $order->fresh();
        $this->assertFalse($order->needsAttention());
        $this->assertSame(AttentionReason::AmountMismatch, $order->attention_reason, 'what happened stays on the order');
        $this->assertSame('Refunded the $10.00 in the dashboard.', $order->attention_resolution);
        $this->assertSame($owner->id, $order->attention_resolved_by);
        $this->assertSame(0, Order::query()->needingAttention()->count());

        // Something new may be raised after the first was settled.
        $this->assertTrue($order->raiseAttention(AttentionReason::HeldTooLong, 'The gateway could not be reached for two hours.'));
        $this->assertTrue($order->fresh()?->needsAttention());
        $this->assertNull($order->fresh()?->attention_resolution);
    }

    /**
     * Tries every change from every state.
     *
     * @param  Closure(): Model  $make
     * @param  list<BackedEnum>  $states
     * @param  array<string, array{0: Closure, 1: string}>  $changes  By the state they lead to: the method, and the time it stamps.
     */
    private function assertChanges(Closure $make, string $column, array $states, array $changes): void
    {
        foreach ($changes as $to => [$change, $stamp]) {
            $to = $states[0]::from($to);

            foreach ($states as $from) {
                $record = $make();
                // Put there behind the model's back, to start from any state.
                DB::table($record->getTable())->where('id', $record->getKey())->update([$column => $from->value]);
                $record = $record->fresh();
                $allowed = $from->canBecome($to);
                $label = "{$from->value} -> {$to->value}";

                $this->assertSame($allowed, $change($record), $label);
                $this->assertSame($allowed ? $to : $from, $record->fresh()->getAttribute($column), $label);
                $this->assertSame($allowed ? $to : $from, $record->getAttribute($column), "{$label}: the model itself");
                $this->assertSame($allowed, $record->fresh()->getAttribute($stamp) !== null, "{$label}: {$stamp}");

                // Asked for again, on the same copy and on a fresh one: nothing more.
                $this->assertFalse($change($record), "{$label}, a second time");
                $this->assertFalse($change($record->fresh()), "{$label}, a second time, read afresh");
                $this->assertSame($allowed ? $to : $from, $record->fresh()->getAttribute($column), "{$label}, afterwards");
            }
        }

        // Every state that can be reached has a method that reaches it.
        $reachable = [];
        foreach ($states as $from) {
            foreach ($states as $candidate) {
                if ($from->canBecome($candidate)) {
                    $reachable[$candidate->value] = true;
                }
            }
        }
        $this->assertEqualsCanonicalizing(array_keys($reachable), array_keys($changes));
    }
}
