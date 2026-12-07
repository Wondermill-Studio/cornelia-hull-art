<?php

namespace Tests\Feature\Shop;

use App\Enums\Availability;
use App\Enums\CheckoutState;
use App\Enums\PaymentState;
use App\Enums\ReservationState;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\Reservation;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Checkout\LineRequest;
use App\Shop\PrintStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\Support\Shop\CommitsItsData;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * The shop under buyers, messages and reconciliation runs that truly
 * happen at once. CheckoutUnderConcurrencyTest and ShopLockOrderTest
 * stage an interleaving inside one process; these start several separate
 * PHP processes (tests/Support/Shop/parallel-worker.php), each with its
 * own database connection, released at the same instant, and look for
 * what staging cannot show: lost updates, double effects, deadlocks
 * (1213), "record has changed" (1020) and lock-wait timeouts (1205).
 * Written by an independent review of work packages 1 and 2, whose
 * findings R-8 and R-9 two of them showed first.
 *
 * Every assertion here is what the plan promises. They take about two
 * seconds for each release of processes (the wait for all of them to be
 * ready), under a minute in all, and run with every `make ci`; the group
 * is there to leave them out of a quick local run
 * (`php artisan test --exclude-group=parallel`).
 */
#[Group('parallel')]
class ParallelProcessesTest extends TestCase
{
    use CommitsItsData;
    use RefreshDatabase;
    use RunsTheShop;

    private const ROUNDS = 2;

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
        $this->openTheShop();
    }

    protected function tearDown(): void
    {
        $this->tearDownCommittedData();

        parent::tearDown();
    }

    /**
     * Run the given actions in as many processes, all released together.
     *
     * @param  list<array{0: string, 1: array<string, mixed>}>  $jobs
     * @return list<array<string, mixed>>
     */
    private function atOnce(array $jobs): array
    {
        $startAt = microtime(true) + 2.0;
        $processes = [];

        foreach ($jobs as [$action, $arguments]) {
            $process = new Process(
                [PHP_BINARY, base_path('tests/Support/Shop/parallel-worker.php'), sprintf('%.6F', $startAt), $action, json_encode($arguments, JSON_THROW_ON_ERROR)],
                base_path(),
                [
                    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mariadb', 'DB_DATABASE' => 'cornelia_test', 'DB_URL' => '',
                    'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array',
                    'SHOP_GATEWAY' => 'fake', 'APP_URL' => 'https://shop.example.test', 'LOG_CHANNEL' => 'null',
                    'PULSE_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false', 'NIGHTWATCH_ENABLED' => 'false',
                ],
            );
            $process->setTimeout(90);
            $process->start();
            $processes[] = $process;
        }

        $results = [];

        foreach ($processes as $process) {
            $process->wait();
            $out = trim($process->getOutput());
            $this->assertSame(0, $process->getExitCode(), 'A worker died: '.$process->getErrorOutput().$out);
            $results[] = json_decode($out, true, 16, JSON_THROW_ON_ERROR);
        }

        // They did start together, or the test showed nothing.
        $began = array_column($results, 'began');
        $this->assertLessThan(0.25, max($began) - min($began), 'The workers did not start together.');

        return $results;
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    private function assertNoErrors(array $results): void
    {
        $errors = array_values(array_filter($results, fn (array $result): bool => isset($result['error'])));

        $this->assertSame([], $errors, 'A process failed: '.json_encode($errors));
    }

    public function test_eight_processes_pressing_pay_for_one_original_make_one_order_and_one_hold(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $piece = $this->pieceForSale();

            $results = $this->atOnce(array_map(
                fn (): array => ['pay', ['key' => (string) Str::uuid(), 'lines' => [['original', $piece->id]]]],
                range(1, 8),
            ));

            $this->assertNoErrors($results);
            $statuses = array_count_values(array_column($results, 'status'));
            $this->assertSame(1, $statuses['pay_at'] ?? 0, json_encode($results));
            $this->assertSame(7, $statuses['changed'] ?? 0, json_encode($results));

            foreach ($results as $result) {
                if ($result['status'] === 'changed') {
                    $this->assertSame(['being_bought'], $result['changes']);
                }
            }

            $this->assertSame(1, Reservation::query()->where('artwork_id', $piece->id)->count());
            $this->assertSame(1, Order::query()->whereHas('items', fn ($items) => $items->where('artwork_id', $piece->id))->count());
            $this->assertSame(Availability::OnHold, $piece->refresh()->availability);
        }

        $this->assertSame(self::ROUNDS, DB::table('fake_gateway_checkouts')->count());
        $this->assertSame(self::ROUNDS, Checkout::query()->count());
    }

    public function test_eight_processes_wanting_the_last_three_prints_reserve_exactly_three(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $size = $this->printOf($this->pieceForSale(), stock: 3, label: 'A'.$round);

            $results = $this->atOnce(array_map(
                fn (): array => ['pay', ['key' => (string) Str::uuid(), 'lines' => [['print', $size->id, 1]]]],
                range(1, 8),
            ));

            $this->assertNoErrors($results);
            $statuses = array_count_values(array_column($results, 'status'));
            $this->assertSame(3, $statuses['pay_at'] ?? 0, json_encode($results));
            $this->assertSame(5, $statuses['changed'] ?? 0, json_encode($results));
            $this->assertSame(3, PrintStock::reserved($size->id));
            // The review's mutations M12 and M13: the shop's transactions run at READ COMMITTED where it can be set.
            $this->assertSame(['READ COMMITTED'], array_values(array_unique(array_column($results, 'level'))));
        }
    }

    public function test_prints_of_two_each_never_reserve_more_than_the_stock(): void
    {
        $size = $this->printOf($this->pieceForSale(), stock: 5);

        $results = $this->atOnce(array_map(
            fn (): array => ['pay', ['key' => (string) Str::uuid(), 'lines' => [['print', $size->id, 2]]]],
            range(1, 8),
        ));

        $this->assertNoErrors($results);
        $this->assertSame(4, PrintStock::reserved($size->id), json_encode($results));
        $this->assertSame(2, (array_count_values(array_column($results, 'status'))['pay_at'] ?? 0));
    }

    /**
     * Finding R-9. The stock count was only right at READ COMMITTED.
     * App\Support\ReadCommittedTransaction falls back, by design, to the
     * server's own level (REPEATABLE READ) when the binary log is in
     * STATEMENT format or its settings cannot be read. There, the count
     * of what is reserved was read from a snapshot taken before the buyer
     * waited for the lock: every buyer saw the stock as it was, and all
     * eight were let in for a stock of three. Snapshot isolation did not
     * save it: a print order changes neither the piece's row nor the
     * print size's, so no "record has changed" (1020) was raised.
     *
     * The count is now a locking read under the print size's lock, right
     * at any level. Shown on a server that truly cannot set READ
     * COMMITTED (the workers are told to behave as on one), with MariaDB's
     * snapshot isolation on, as it is by default, and off, which is how
     * MySQL and older MariaDB behave.
     *
     * @return array<string, array{0: string}>
     */
    public static function snapshotIsolation(): array
    {
        return ['snapshot isolation on' => ['on'], 'snapshot isolation off' => ['off']];
    }

    #[DataProvider('snapshotIsolation')]
    public function test_the_last_three_prints_are_three_at_repeatable_read_where_read_committed_cannot_be_set(string $snapshot): void
    {
        $size = $this->printOf($this->pieceForSale(), stock: 3);

        $results = $this->atOnce(array_map(
            fn (): array => ['pay', ['key' => (string) Str::uuid(), 'lines' => [['print', $size->id, 1]], 'level' => 'cannot-read-committed', 'snapshot' => $snapshot]],
            range(1, 8),
        ));

        $this->assertNoErrors($results);
        $this->assertSame(['server default, REPEATABLE-READ'], array_values(array_unique(array_column($results, 'level'))), 'The race was not run at REPEATABLE READ.');
        $this->assertSame(3, PrintStock::reserved($size->id), 'Prints reserved against a stock of 3: '.json_encode(array_column($results, 'status')));
        $this->assertSame(3, array_count_values(array_column($results, 'status'))['pay_at'] ?? 0, json_encode($results));
    }

    /**
     * The same race as the review first ran it: each buyer's checkout
     * inside an outer transaction whose snapshot is older than her wait
     * for the lock. No code of the shop's runs that way, but nothing may
     * be oversold even so.
     *
     * Without snapshot isolation the locking read sees the others' holds
     * and exactly three are let in. With it (MariaDB 11.6 and later) the
     * database refuses a locking read of rows committed after the
     * snapshot (1020): the only honest answers inside such a transaction
     * are "sold out" and "try again", so three or fewer are let in, never
     * more, and nobody sees an error.
     */
    #[DataProvider('snapshotIsolation')]
    public function test_prints_are_never_oversold_even_inside_a_transaction_whose_snapshot_is_older_than_the_lock(string $snapshot): void
    {
        $size = $this->printOf($this->pieceForSale(), stock: 3);

        $results = $this->atOnce(array_map(
            fn (): array => ['pay', ['key' => (string) Str::uuid(), 'lines' => [['print', $size->id, 1]], 'level' => 'inside-an-older-transaction', 'snapshot' => $snapshot]],
            range(1, 8),
        ));

        $this->assertNoErrors($results);
        $statuses = array_count_values(array_column($results, 'status'));
        $this->assertSame([], array_values(array_diff(array_keys($statuses), ['pay_at', 'changed', 'try_again'])), json_encode($results));
        $this->assertSame($statuses['pay_at'] ?? 0, PrintStock::reserved($size->id));

        if ($snapshot === 'off') {
            $this->assertSame(3, PrintStock::reserved($size->id), json_encode($results));
        } else {
            $this->assertLessThanOrEqual(3, PrintStock::reserved($size->id), json_encode($results));
            $this->assertGreaterThanOrEqual(1, PrintStock::reserved($size->id), json_encode($results));
        }
    }

    public function test_one_form_sent_by_six_processes_at_once_is_one_order_one_checkout_and_one_payment_page(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $piece = $this->pieceForSale();
            $key = (string) Str::uuid();

            $results = $this->atOnce(array_map(
                fn (): array => ['pay', ['key' => $key, 'lines' => [['original', $piece->id]]]],
                range(1, 6),
            ));

            $this->assertNoErrors($results);
            $this->assertCount(1, array_unique(array_column($results, 'order')), json_encode($results));
            $this->assertSame(['pay_at'], array_values(array_unique(array_column($results, 'status'))), json_encode($results));
            $this->assertSame(1, Order::query()->where('submission_key', $key)->count());
        }

        $this->assertSame(self::ROUNDS, Order::query()->count());
        $this->assertSame(self::ROUNDS, Checkout::query()->count());
        $this->assertSame(self::ROUNDS, Reservation::query()->count());
        $this->assertSame(self::ROUNDS, DB::table('fake_gateway_checkouts')->count());
    }

    /** Nothing to lock: only the submission key's unique index stands between the copies. */
    public function test_one_form_with_nothing_to_lock_sent_by_six_processes_at_once_is_one_order(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $key = (string) Str::uuid();

            $results = $this->atOnce(array_map(
                fn (): array => ['pay', ['key' => $key, 'lines' => [['made', 'A pig, to order', 9000]]]],
                range(1, 6),
            ));

            $this->assertNoErrors($results);
            $this->assertCount(1, array_unique(array_column($results, 'order')), json_encode($results));
            $this->assertSame(1, Order::query()->where('submission_key', $key)->count());
        }

        $this->assertSame(self::ROUNDS, Checkout::query()->count());
        $this->assertSame(self::ROUNDS, DB::table('fake_gateway_checkouts')->count());
    }

    /** Carts that overlap, named in opposite orders, with prints of each other's pieces. */
    public function test_overlapping_carts_in_opposite_orders_do_not_deadlock_and_never_share_an_original(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $a = $this->pieceForSale();
            $b = $this->pieceForSale();
            $c = $this->pieceForSale();
            $sizeA = $this->printOf($a, stock: 2);
            $sizeB = $this->printOf($b, stock: 2);

            $carts = [
                [['original', $a->id], ['original', $b->id]],
                [['original', $b->id], ['original', $a->id]],
                [['print', $sizeB->id, 1], ['original', $a->id]],
                [['original', $b->id], ['print', $sizeA->id, 1]],
                [['original', $c->id], ['print', $sizeA->id, 1], ['print', $sizeB->id, 1]],
                [['print', $sizeB->id, 1], ['print', $sizeA->id, 1], ['original', $c->id]],
                [['original', $c->id], ['original', $b->id], ['original', $a->id]],
                [['print', $sizeA->id, 2]],
            ];

            $results = $this->atOnce(array_map(
                fn (array $cart): array => ['pay', ['key' => (string) Str::uuid(), 'lines' => $cart]],
                $carts,
            ));

            $this->assertNoErrors($results);

            foreach ([$a, $b, $c] as $piece) {
                $this->assertLessThanOrEqual(1, Reservation::query()->where('artwork_id', $piece->id)->live()->count());
            }

            $this->assertLessThanOrEqual(2, PrintStock::reserved($sizeA->id));
            $this->assertLessThanOrEqual(2, PrintStock::reserved($sizeB->id));

            // Whoever was let in holds everything she asked for; whoever was not holds nothing.
            foreach ($results as $number => $result) {
                if ($result['status'] === 'pay_at') {
                    $this->assertSame(count($carts[$number]), Reservation::query()->where('order_id', $result['order'])->where('state', ReservationState::Held)->count());
                } else {
                    $this->assertSame('changed', $result['status'], json_encode($result));
                }
            }
        }
    }

    public function test_one_paid_message_delivered_by_six_processes_while_two_reconcile_pays_the_order_once(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $piece = $this->pieceForSale();
            $size = $this->printOf($this->pieceForSale(), stock: 4);
            $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id), LineRequest::print($size->id, 2));
            $message = Control::pay($this->referenceOf($order));

            // Old enough for the reconciliation run to take up as well.
            $jobs = array_map(fn (): array => ['deliver', ['message' => $message]], range(1, 6));
            $jobs[] = ['reconcile', []];
            $jobs[] = ['reconcile', []];
            $jobs[] = ['close', ['order' => $order->id]];

            $results = $this->atOnce($jobs);

            $this->assertNoErrors($results);

            foreach ($results as $result) {
                if (isset($result['http'])) {
                    $this->assertSame(200, $result['http'], json_encode($results));
                }
            }

            $order->refresh();
            $this->assertSame(PaymentState::Paid, $order->payment_state);
            $this->assertSame(CheckoutState::Paid, $this->checkoutOf($order)->state);
            $this->assertSame(2, Reservation::query()->where('order_id', $order->id)->where('state', ReservationState::Taken)->count());
            $this->assertSame(Availability::Sold, $piece->refresh()->availability);
            $this->assertSame(1, PaymentEvent::query()->where('reference', $this->referenceOf($order))->where('kind', 'checkout_completed')->whereNotNull('applied_at')->count());
            $this->assertSame(0, PaymentEvent::query()->whereNull('applied_at')->count());
            $this->assertFalse($order->needsAttention(), (string) $order->attention_note);
        }
    }

    /**
     * The page's time has come. At the same instant: the reconciliation
     * run (twice) closes it, the gateway's own "expired" message arrives
     * (three copies), and the visitor presses the form again. Then another
     * buyer must be able to have the piece, and only one.
     */
    public function test_closing_from_every_side_at_once_releases_once_and_the_piece_can_be_bought_again(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $piece = $this->pieceForSale();
            $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id));
            $reference = $this->referenceOf($order);

            // The fake gateway closes the page by itself and says so; the shop has not heard.
            $expired = Control::expire($reference);

            // The workers have no travelled clock: make the checkout due by its own row instead.
            DB::table('checkouts')->where('order_id', $order->id)->update(['closes_at' => now()->subMinutes(40)]);

            $jobs = [
                ['reconcile', []], ['reconcile', []],
                ['deliver', ['message' => $expired]], ['deliver', ['message' => $expired]], ['deliver', ['message' => $expired]],
                ['advance', ['order' => $order->id]],
                ['close', ['order' => $order->id]],
            ];

            $results = $this->atOnce($jobs);
            $this->assertNoErrors($results);

            $order->refresh();
            $this->assertSame(PaymentState::NotCompleted, $order->payment_state, json_encode($results));
            $this->assertSame(CheckoutState::Closed, $this->checkoutOf($order)->state);
            $this->assertSame(Availability::Available, $piece->refresh()->availability);
            $this->assertSame(0, Reservation::query()->where('artwork_id', $piece->id)->live()->count());

            $again = $this->atOnce(array_map(
                fn (): array => ['pay', ['key' => (string) Str::uuid(), 'lines' => [['original', $piece->id]]]],
                range(1, 4),
            ));
            $this->assertNoErrors($again);
            $this->assertSame(1, array_count_values(array_column($again, 'status'))['pay_at'] ?? 0);
            $this->assertSame(1, Reservation::query()->where('artwork_id', $piece->id)->live()->count());
        }
    }

    /**
     * An order that holds an original and prints is paid (the message, in
     * three processes) at the very moment other buyers start checkouts for
     * prints of the same sizes and for the same original: the payment
     * locks order, then holds, then piece; a checkout locks piece, then
     * print sizes, then writes holds. Nobody may fail.
     */
    public function test_paying_while_others_start_checkouts_on_the_same_pieces_and_sizes_fails_nobody(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $piece = $this->pieceForSale();
            $size = $this->printOf($piece, stock: 50);
            $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id), LineRequest::print($size->id, 1));
            $message = Control::pay($this->referenceOf($order));

            $jobs = [
                ['deliver', ['message' => $message]], ['deliver', ['message' => $message]], ['deliver', ['message' => $message]],
            ];

            foreach (range(1, 6) as $buyer) {
                $jobs[] = ['pay', ['key' => (string) Str::uuid(), 'lines' => $buyer % 2 === 0
                    ? [['print', $size->id, 1]]
                    : [['original', $piece->id], ['print', $size->id, 1]]]];
            }

            $results = $this->atOnce($jobs);
            $this->assertNoErrors($results);

            $this->assertSame(PaymentState::Paid, $order->refresh()->payment_state);
            $this->assertSame(Availability::Sold, $piece->refresh()->availability);
            $this->assertSame(1, Reservation::query()->where('artwork_id', $piece->id)->count());

            foreach ($results as $result) {
                if (isset($result['http'])) {
                    $this->assertSame(200, $result['http']);
                }

                if (($result['status'] ?? null) === 'changed') {
                    $this->assertContains($result['changes'][0], ['being_bought', 'sold']);
                }
            }
        }
    }
}
