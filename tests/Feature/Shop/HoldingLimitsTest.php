<?php

namespace Tests\Feature\Shop;

use App\Enums\AttentionReason;
use App\Enums\Availability;
use App\Enums\PaymentState;
use App\Models\Order;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\CheckoutStart;
use App\Shop\Checkout\CheckoutSubmission;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\Closing;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\StartCheckout;
use App\Shop\Checkout\StartStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\Shop\RunsTheShop;
use Tests\Support\Shop\UsesTheCart;
use Tests\Support\Site\MakesPublicPieces;
use Tests\TestCase;

/**
 * The limits on holding without paying bind (the review of Phase 5, M1).
 *
 * - The one cancellation that does not start the wait (D-186) is not
 *   renewed by waiting out the wait: it is given only when nothing else
 *   was let go of that piece, by her or from her address, in the longer
 *   look-back.
 * - A visitor who throws her cookie away is a new "visitor", so the wait
 *   and the most unpaid orders are also counted by network address, of
 *   which only a keyed HMAC is kept.
 * - An order that waits for the studio (it needs attention) is not
 *   counted against its buyer.
 */
class HoldingLimitsTest extends TestCase
{
    use MakesPublicPieces;
    use RefreshDatabase;
    use RunsTheShop;
    use UsesTheCart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCatalog();
        $this->openTheShop();
        config([
            'shop.holds.max_unpaid' => 3,
            'shop.holds.max_unpaid_per_address' => 6,
            'shop.holds.cooldown_minutes' => 10,
            'shop.holds.exemption_lookback_minutes' => 60,
            'shop.holds.by_address' => true,
        ]);
        Notification::fake();
    }

    private function press(?string $visitor, int $pieceId, ?string $address = null): CheckoutStart
    {
        // Named only when given, as a quote's order gives neither.
        $from = array_filter(['source' => $visitor, 'address' => $address], fn (?string $value): bool => $value !== null);

        return app(StartCheckout::class)->start(new CheckoutSubmission((string) Str::uuid(), [LineRequest::original($pieceId)], ...$from));
    }

    private function cancelAsBuyer(CheckoutStart $start): void
    {
        $this->assertNotNull($start->order);
        $this->assertSame(Closing::Closed, app(CloseCheckout::class)->cancel($start->order));
    }

    /** M1 (A): cancelling every eleven minutes held a piece for ever without one wait. */
    public function test_the_one_free_cancellation_is_not_renewed_by_waiting_out_the_wait(): void
    {
        $piece = $this->pieceForSale();

        $first = $this->press('visitor a', $piece->id);
        $this->assertSame(StartStatus::PayAt, $first->status);
        $this->cancelAsBuyer($first);

        // Once: she changed her mind, and has her piece again at once.
        $second = $this->press('visitor a', $piece->id);
        $this->assertSame(StartStatus::PayAt, $second->status);

        // She holds it past the wait, then cancels again. The first
        // cancellation is now older than the wait, but not forgotten.
        $this->travel(11)->minutes();
        $this->cancelAsBuyer($second);

        $third = $this->press('visitor a', $piece->id);
        $this->assertSame(StartStatus::Changed, $third->status, 'a second cancellation within the hour starts the wait');
        $this->assertSame([ChangeKind::HeldRecently], array_map(fn ($change) => $change->kind, $third->changes));
        $this->assertSame(Availability::Available, $piece->refresh()->availability);

        // After the wait she may hold it again; anyone else could at once.
        $this->travel(11)->minutes();
        $fourth = $this->press('visitor a', $piece->id);
        $this->assertSame(StartStatus::PayAt, $fourth->status);

        // And with an hour in which nothing else was let go, one cancellation is free again.
        $this->travel(61)->minutes();
        $this->cancelAsBuyer($fourth);
        $this->assertSame(StartStatus::PayAt, $this->press('visitor a', $piece->id)->status);
    }

    /** M1 (B): a new cookie was a new visitor, and escaped the wait. */
    public function test_throwing_the_cookie_away_does_not_escape_the_wait(): void
    {
        $piece = $this->pieceForSale();

        $first = $this->press('visitor a', $piece->id, '203.0.113.7');
        $this->assertNotNull($first->order);
        $this->deliver(Control::expire($this->referenceOf($first->order)))->assertOk();

        $again = $this->press('a new cookie', $piece->id, '203.0.113.7');
        $this->assertSame(StartStatus::Changed, $again->status, 'the same address, whatever the cookie');
        $this->assertSame([ChangeKind::HeldRecently], array_map(fn ($change) => $change->kind, $again->changes));

        // Someone at another address may hold it at once.
        $this->assertSame(StartStatus::PayAt, $this->press('visitor b', $piece->id, '198.51.100.20')->status);
    }

    /** M1 (B): a new cookie escaped the most unpaid orders too. */
    public function test_throwing_the_cookie_away_does_not_escape_the_most_unpaid_orders(): void
    {
        config(['shop.holds.max_unpaid' => 1, 'shop.holds.max_unpaid_per_address' => 2]);

        $this->assertSame(StartStatus::PayAt, $this->press('cookie 1', $this->pieceForSale()->id, '203.0.113.7')->status);
        // A neighbour at the same address (a household, an office) is not stopped by the first.
        $this->assertSame(StartStatus::PayAt, $this->press('cookie 2', $this->pieceForSale()->id, '203.0.113.7')->status);

        $third = $this->press('cookie 3', $this->pieceForSale()->id, '203.0.113.7');
        $this->assertSame([StartStatus::TooManyUnpaid, null], [$third->status, $third->order]);

        // Another address is not held up; nor is an order with no address (a quote's).
        $this->assertSame(StartStatus::PayAt, $this->press('cookie 3', $this->pieceForSale()->id, '198.51.100.20')->status);
        $this->assertSame(StartStatus::PayAt, $this->press(null, $this->pieceForSale()->id)->status);
    }

    public function test_the_address_is_kept_only_as_a_keyed_hash(): void
    {
        $start = $this->press('visitor a', $this->pieceForSale()->id, '203.0.113.7');
        $this->assertNotNull($start->order);

        $hash = $start->order->refresh()->address_hash;
        $this->assertSame([64, StartCheckout::addressHash('203.0.113.7')], [strlen((string) $hash), $hash]);
        $this->assertNotSame(hash('sha256', '203.0.113.7'), $hash, 'keyed: not a plain hash that a list of addresses would undo');
        $this->assertNotSame(StartCheckout::sourceHash('203.0.113.7'), $hash);
        $this->assertStringNotContainsString('203.0.113.7', (string) json_encode(DB::table('orders')->get()));
    }

    public function test_counting_by_address_can_be_switched_off_where_every_visitor_shares_one(): void
    {
        config(['shop.holds.by_address' => false, 'shop.holds.max_unpaid' => 1, 'shop.holds.max_unpaid_per_address' => 1]);

        $first = $this->press('cookie 1', $this->pieceForSale()->id, '203.0.113.7');
        $this->assertSame(StartStatus::PayAt, $first->status);
        $this->assertNull($first->order?->refresh()->address_hash);
        $this->assertSame(StartStatus::PayAt, $this->press('cookie 2', $this->pieceForSale()->id, '203.0.113.7')->status);
    }

    /** M1 (B), as a visitor does it: the same browser address, a session thrown away. */
    public function test_a_visitor_who_starts_a_new_session_still_waits_for_the_piece_she_let_lapse(): void
    {
        $piece = $this->sellable();
        $this->addOriginal($piece);
        $this->checkOut();
        $order = Order::query()->sole();
        $this->deliver(Control::expire($this->referenceOf($order)))->assertOk();

        // A new session: no cookie, so a new "visitor" and an empty cart.
        $this->flushSession();
        $this->app['session']->driver()->flush();
        $this->app['session']->driver()->regenerate(true);
        $this->addOriginal($piece);
        $this->checkOut();

        $this->assertSame(1, Order::query()->count(), 'no second order for the piece inside the wait, whatever the session');
        $this->assertSame(Availability::Available, $piece->refresh()->availability);
    }

    /** The note under M1: D-193 says an order that needs attention no longer blocks her next checkout. */
    public function test_an_order_that_waits_for_the_studio_is_not_counted_against_its_buyer(): void
    {
        config(['shop.holds.max_unpaid' => 1, 'shop.holds.max_unpaid_per_address' => 1]);

        $held = $this->pieceForSale();
        $first = $this->press('visitor a', $held->id);
        $this->assertNotNull($first->order);
        $first->order->raiseAttention(AttentionReason::HeldTooLong, 'The provider could not be reached.');
        $this->assertSame(PaymentState::Waiting, $first->order->refresh()->payment_state);

        $this->assertSame(StartStatus::PayAt, $this->press('visitor a', $this->pieceForSale()->id)->status);
        // It still holds its own piece: nothing was let go.
        $this->assertSame(Availability::OnHold, $held->refresh()->availability);

        // The one that is hers to pay counts as ever.
        $this->assertSame(StartStatus::TooManyUnpaid, $this->press('visitor a', $this->pieceForSale()->id)->status);
    }
}
