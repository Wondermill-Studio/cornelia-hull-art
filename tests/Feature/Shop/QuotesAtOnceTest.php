<?php

namespace Tests\Feature\Shop;

use App\Enums\AttentionReason;
use App\Enums\PaymentState;
use App\Enums\QuoteState;
use App\Enums\RequestState;
use App\Models\ActivityLogEntry;
use App\Models\Order;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Models\RequestEmail;
use App\Models\User;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Requests\Quotes;
use App\Shop\Requests\Sending;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Shop\CommitsItsData;
use Tests\Support\Shop\MakesRequests;
use Tests\Support\Shop\RunsAtOnce;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * Quotes under real concurrency (work package 7): several separate PHP
 * processes, each with its own database connection, doing one thing to
 * the same quote at the same instant. The same harness as
 * ParallelProcessesTest and OrderActionsAtOnceTest. In the workers the
 * fake gateway refuses any call made inside a database transaction, so
 * each of these also proves that none is.
 */
#[Group('parallel')]
class QuotesAtOnceTest extends TestCase
{
    use CommitsItsData;
    use MakesRequests;
    use RefreshDatabase;
    use RunsAtOnce;
    use RunsTheShop;

    private User $owner;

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

        $this->setUpCommittedData(['settings', 'requests', 'quotes', 'request_emails', 'orders', 'checkouts', 'activity_log', 'users', 'fake_gateway_checkouts']);
        $this->openTheShop();
        $this->owner = User::factory()->owner()->create();
    }

    protected function tearDown(): void
    {
        $this->tearDownCommittedData();

        parent::tearDown();
    }

    public function test_six_payers_pressing_pay_for_this_on_one_quote_at_once_make_one_order(): void
    {
        $quote = $this->sentQuote();
        $token = $this->quoteTokens[$quote->id];

        $results = $this->atOnce(array_fill(0, 6, ['quote-pay', ['token' => $token]]));

        $this->assertNoErrors($results);
        $this->assertSame(1, Order::query()->where('quote_id', $quote->id)->count(), json_encode($results) ?: '');
        $order = Order::query()->where('quote_id', $quote->id)->sole();
        $this->assertSame(PaymentState::Waiting, $order->payment_state);
        $this->assertSame(1, DB::table('fake_gateway_checkouts')->count(), 'one payment page at the provider');

        // Everyone was sent somewhere sensible: to that one payment page,
        // or back to the quote's page to press again. Nobody saw an error.
        foreach ($results as $result) {
            $this->assertContains($result['http'], [302, 303, 409], json_encode($result) ?: '');
            $this->assertTrue(
                str_contains($result['to'], '/fake-gateway/pay/'.$this->referenceOf($order)) || str_ends_with($result['to'], '/quote/'.$token) || str_contains($result['to'], '/order/'.$order->public_token),
                json_encode($result) ?: '',
            );
        }

        $this->assertGreaterThanOrEqual(1, count(array_filter($results, fn (array $result): bool => str_contains($result['to'], '/fake-gateway/pay/'))));

        // Paid once.
        $this->deliver(Control::pay($this->referenceOf($order), Control::madeUpBuyer()))->assertOk();
        $this->assertSame(QuoteState::Paid, $quote->refresh()->state);
        $this->assertSame(1, Order::query()->where('payment_state', PaymentState::Paid)->count());
    }

    public function test_send_to_the_buyer_pressed_six_times_at_once_writes_one_quote_and_sends_one_email(): void
    {
        $request = $this->commissionRequest();
        $this->draftFor($request);

        $results = $this->atOnce(array_fill(0, 6, ['quote-send', ['request' => $request->id, 'by' => $this->owner->id]]));

        $this->assertNoErrors($results);
        $this->assertSame(1, Quote::query()->count(), json_encode($results) ?: '');
        $this->assertSame(1, count(array_filter($results, fn (array $result): bool => $result['status'] === Sending::SENT)), json_encode($results) ?: '');
        $this->assertSame(5, count(array_filter($results, fn (array $result): bool => $result['status'] === Sending::ALREADY_SENT)), json_encode($results) ?: '');
        $this->assertSame(['invitation:'.Quote::query()->sole()->id], RequestEmail::query()->pluck('marker')->all());
        $this->assertSame(1, ActivityLogEntry::query()->where('action', 'quote_sent')->count());
        $this->assertNull($request->refresh()->draft);
    }

    public function test_quotes_for_different_requests_sent_at_the_same_moment_are_all_sent(): void
    {
        // Each counts its email in the one count of the site's emails,
        // which the site keeps in the database. In the transaction that
        // records the email, that count's locked read met "record has
        // changed since last read" (1020) whenever another sending had
        // just counted: the answer was a server error.
        $shared = ['CACHE_STORE' => 'database'];
        DB::table('cache')->delete();

        foreach (range(1, 3) as $round) {
            $requests = array_map(function (int $n) use ($round): PieceRequest {
                $request = $this->commissionRequest(['email' => "at-once-{$round}-{$n}@example.test"]);
                $this->draftFor($request);

                return $request;
            }, range(1, 8));

            $results = $this->atOnce(array_map(fn (PieceRequest $request): array => ['quote-send', ['request' => $request->id, 'by' => $this->owner->id]], $requests), $shared);

            $this->assertNoErrors($results);
            $this->assertSame(8, count(array_filter($results, fn (array $result): bool => $result['status'] === Sending::SENT)), json_encode($results) ?: '');
        }

        $this->assertSame(24, RequestEmail::query()->where('kind', 'invitation')->where('outcome', 'sent')->count());
        // Every one was counted: none of the 24 took the same number.
        $this->assertSame(24, (int) preg_replace('/\D/', '', (string) DB::table('cache')->where('key', 'like', '%mail:site')->value('value')), 'as the cache stores a number');
        DB::table('cache')->delete();
    }

    public function test_withdrawing_at_the_instant_buyers_press_pay_never_leaves_a_withdrawn_quote_with_a_live_order(): void
    {
        foreach (range(1, 3) as $round) {
            $quote = $this->sentQuote($this->commissionRequest(['email' => "round{$round}@example.test"]));
            $token = $this->quoteTokens[$quote->id];

            $results = $this->atOnce([
                ['quote-pay', ['token' => $token]],
                ['quote-withdraw', ['quote' => $quote->id, 'by' => $this->owner->id]],
                ['quote-pay', ['token' => $token]],
                ['quote-pay', ['token' => $token]],
            ]);

            $this->assertNoErrors($results);
            $quote->refresh();

            // If a buyer's payment page was still being made at the provider
            // when she withdrew, the quote waits as "being withdrawn" and is
            // closed to new payments; the scheduled run finishes it.
            if ($quote->state === QuoteState::BeingWithdrawn) {
                $this->assertSame('BeingWithdrawn', $results[1]['withdrawal']);
                app(Quotes::class)->sweep();
                $quote->refresh();
            }

            // Whichever came first: the quote is withdrawn and nothing can
            // still be paid for it; never "withdrawn" with a payment page open.
            $this->assertSame(QuoteState::Withdrawn, $quote->state, "round {$round}: ".json_encode($results));
            $this->assertSame(0, Order::query()->where('quote_id', $quote->id)->where('payment_state', PaymentState::Waiting)->count(), "round {$round}: a withdrawn quote still has an order that can be paid");
            $this->assertLessThanOrEqual(1, Order::query()->where('quote_id', $quote->id)->count());

            foreach (DB::table('fake_gateway_checkouts')->get() as $page) {
                $this->assertFalse($page->status === 'open' && ! $page->paid, "round {$round}: a payment page is still open at the provider");
            }

            // And pressing again afterwards makes nothing.
            $this->post('/quote/'.$token.'/pay')->assertRedirect('/quote/'.$token);
            $this->assertSame(0, Order::query()->where('quote_id', $quote->id)->where('payment_state', PaymentState::Waiting)->count());
        }
    }

    public function test_a_buyer_paying_at_the_instant_she_withdraws_ends_as_paid_with_attention_or_withdrawn_and_unpaid(): void
    {
        $quote = $this->sentQuote();
        $order = $this->startPayingQuote($quote);
        // She pays at the provider; its message is delivered at the same instant as the withdrawal.
        $message = Control::pay($this->referenceOf($order), Control::madeUpBuyer());

        $results = $this->atOnce([
            ['deliver', ['message' => $message]],
            ['quote-withdraw', ['quote' => $quote->id, 'by' => $this->owner->id]],
        ]);

        $this->assertNoErrors($results);
        $quote->refresh();
        $order->refresh();

        // The money was taken, so the payment stands whichever came first.
        $this->assertSame(QuoteState::Paid, $quote->state, json_encode($results) ?: '');
        $this->assertSame(PaymentState::Paid, $order->payment_state);
        $this->assertSame('Paid', $results[1]['withdrawal']);
        $this->assertSame(1, Order::query()->count());

        // Attention exactly when the withdrawal got in first.
        if ($order->needsAttention()) {
            $this->assertSame(AttentionReason::QuoteWithdrawn, $order->attention_reason);
            $this->assertNotNull($quote->being_withdrawn_at);
        } else {
            $this->assertNull($quote->being_withdrawn_at);
        }

    }

    /**
     * The review of Phase 5, L11: declining took no lock, while sending a
     * quote holds the request's row. Both pressed at the same instant, by
     * two people in the studio, through the routes: whichever is second
     * must see what the first did. Never a declined request with a quote
     * that can be paid.
     */
    public function test_a_decline_and_a_send_at_the_same_instant_never_leave_a_declined_request_with_a_live_quote(): void
    {
        $other = User::factory()->owner()->create();

        foreach (range(1, 8) as $round) {
            $request = $this->commissionRequest(['email' => "decline-or-send-{$round}@example.test"]);
            $this->draftFor($request);

            $results = $this->atOnce([
                ['http', ['path' => '/studio/requests/'.$request->id.'/decline', 'as' => $other->id, 'data' => ['message' => 'Not this time.']]],
                ['quote-send', ['request' => $request->id, 'by' => $this->owner->id]],
            ]);

            $this->assertNoErrors($results);
            $this->assertSame(302, $results[0]['http'], json_encode($results) ?: '');

            $request->refresh();
            $live = Quote::query()->where('request_id', $request->id)->whereIn('state', [QuoteState::Sent, QuoteState::BeingWithdrawn, QuoteState::Paid])->count();
            $declined = $request->state === RequestState::Declined;

            $this->assertFalse($declined && $live > 0, 'declined, and yet a quote that can be paid: '.json_encode($results));
            $this->assertSame($declined ? 0 : 1, $live, 'one of the two happened: '.json_encode($results));
        }
    }
}
