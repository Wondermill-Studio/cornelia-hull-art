<?php

namespace Tests\Feature\Shop;

use App\Enums\AnnouncementKind;
use App\Enums\PaymentState;
use App\Models\Order;
use App\Models\OrderAnnouncement;
use App\Models\PrintOption;
use App\Models\Reservation;
use App\Payments\Fake\FakeGateway;
use App\Payments\Fake\FakeGatewayControl as Control;
use App\Shop\Announcements;
use App\Shop\Checkout\Applied;
use App\Shop\Checkout\ApplyPayment;
use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\StartStatus;
use App\Shop\PrintStock;
use App\Shop\ShopBusy;
use App\Shop\ShopTransaction;
use App\Support\ReadCommittedTransaction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use RuntimeException;
use Tests\Support\Shop\CommitsItsData;
use Tests\Support\Shop\RunsTheShop;
use Tests\TestCase;

/**
 * The shop's one order of locks (App\Shop\ShopTransaction): order, pieces,
 * print sizes, holds. Found by an independent review (finding R-8): a
 * lock-order inversion between paying (or closing) an order and starting
 * a checkout, which the database resolved by killing one of them (error
 * 1213, deadlock). As it was:
 *
 * - StartCheckout locks the PIECE, then the PRINT SIZE.
 * - ApplyPayment (paid() and giveUp()) changes each hold's `state`, then
 *   locks the PIECE of an original (PieceAvailability::sold()/released()).
 *   Changing a print hold's `state` rewrites its entry in the index
 *   (print_option_id, state), which is the index the foreign key
 *   reservations.print_option_id uses, so InnoDB checks the key again and
 *   takes a shared lock on the PRINT SIZE's row. So: PRINT SIZE, then PIECE.
 *
 * An order that holds an original and a print, paid or closed while
 * another visitor presses "Pay" for a cart that locks that piece and that
 * print size, is the cycle. Seen for real, with separate processes, in
 * TrulyParallelProcessesTest::test_paying_while_others_start_checkouts_on_the_same_pieces_and_sizes_fails_nobody
 * (four buyers of six got a 1213). This test shows the one fact the cycle
 * rests on, without any timing.
 *
 * Fixed three ways: the foreign key has a plain index of its own, which a
 * change of state does not rewrite (the first test); paying locks the
 * pieces and the print sizes before it touches a hold (the second); and
 * a transaction the database does kill is run again (the third).
 */
class ShopLockOrderTest extends TestCase
{
    use CommitsItsData;
    use RefreshDatabase;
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

        $this->setUpCommittedData(['settings', 'artworks', 'print_options', 'orders', 'reservations', 'checkouts', 'payment_events', 'fake_gateway_checkouts']);
        $this->openTheShop();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        ReadCommittedTransaction::pretendItCannotBeSet(null);
        DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        $this->tearDownCommittedData();

        parent::tearDown();
    }

    public function test_changing_a_print_holds_state_does_not_take_a_lock_on_the_print_size_that_a_checkout_takes_after_the_piece(): void
    {
        $piece = $this->pieceForSale();
        $size = $this->printOf($piece, stock: 10);
        $order = $this->orderAtThePaymentPage(LineRequest::original($piece->id), LineRequest::print($size->id, 1));
        $hold = Reservation::query()->where('order_id', $order->id)->where('print_option_id', $size->id)->sole();

        // "Paying", stopped where ApplyPayment::paid() is after `$hold->take()`
        // and before PieceAvailability::sold() asks for the piece's lock.
        $other = DB::connection(self::SOMEONE_ELSE);
        $other->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $other->beginTransaction();
        $other->table('reservations')->where('id', $hold->id)->where('state', 'held')->update(['state' => 'taken']);

        // A checkout, which already has the piece's lock, now asks for the print size's.
        try {
            DB::transaction(fn () => DB::table('print_options')->where('id', $size->id)->lockForUpdate()->get());
            $waited = false;
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1] ?? null);
            $waited = true;
        } finally {
            $other->rollBack();
        }

        $this->assertFalse($waited, 'Changing a hold\'s state holds a lock on its print size: paying locks size then piece, a checkout piece then size.');
    }

    /**
     * The tables locked with a locking read, in the order they were
     * locked, while the work ran.
     *
     * @return list<string>
     */
    private function tablesLockedBy(callable $work): array
    {
        $locked = [];
        DB::listen(function (QueryExecuted $query) use (&$locked): void {
            if (preg_match('/^select .* from `(\w+)` .* for update$/i', $query->sql, $found) === 1) {
                $locked[] = $found[1];
            }
        });

        try {
            $work();
        } finally {
            DB::getEventDispatcher()->forget(QueryExecuted::class);
        }

        return $locked;
    }

    /** Finding R-8, and the review's mutation M08 (the order's lock taken out of ApplyPayment). */
    public function test_paying_and_starting_a_checkout_lock_in_the_one_order_and_decide_only_on_locking_reads(): void
    {
        $piece = $this->pieceForSale();
        $size = $this->printOf($piece, stock: 10);
        $lines = [LineRequest::print($size->id, 1), LineRequest::original($piece->id)];

        $order = null;
        $starting = $this->tablesLockedBy(function () use ($lines, &$order): void {
            $order = $this->pressPay($lines)->order;
        });
        $this->assertInstanceOf(Order::class, $order);

        // A checkout: the pieces, then the print sizes, and what is
        // reserved of the size counted with a locking read after both.
        $this->assertSame(['artworks', 'print_options', 'reservations'], array_slice($starting, 0, 3));
        $this->assertNotContains('orders', $starting);

        // Paying: the order and its checkout, then the pieces, the print
        // sizes, and only then the holds. Never a hold before its piece or size.
        $facts = null;
        Control::pay($this->referenceOf($order));
        $facts = app(FakeGateway::class)->facts($this->referenceOf($order));
        $paying = $this->tablesLockedBy(fn () => $this->assertSame(Applied::Paid, app(ApplyPayment::class)->apply('fake', $facts)));

        $this->assertSame(['orders', 'checkouts', 'artworks', 'print_options', 'reservations'], array_slice($paying, 0, 5));
        // Later locks only go on, never back: the piece again for its availability.
        $this->assertSame([], array_values(array_diff(array_slice($paying, 5), ['artworks', 'quotes'])));
    }

    /** The review's mutations M12 and M13: the isolation level of the shop's transactions. */
    public function test_the_shops_transactions_ask_for_read_committed_and_say_so_in_the_shops_words_when_they_cannot_have_it(): void
    {
        $levels = [];
        DB::listen(function (QueryExecuted $query) use (&$levels): void {
            if (str_starts_with($query->sql, 'SET TRANSACTION ISOLATION LEVEL')) {
                $levels[] = $query->sql;
            }
        });

        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $this->assertSame(['SET TRANSACTION ISOLATION LEVEL READ COMMITTED'], $levels, 'Starting a checkout is one transaction, at READ COMMITTED.');

        $levels = [];
        Control::pay($this->referenceOf($order));
        app(ApplyPayment::class)->apply('fake', app(FakeGateway::class)->facts($this->referenceOf($order)));
        // The emails that follow a payment are sent in this test's own
        // process and are counted at READ COMMITTED too (OrderEmails), so
        // more than one transaction is seen: none at any other level.
        $this->assertNotSame([], $levels);
        $this->assertSame(['SET TRANSACTION ISOLATION LEVEL READ COMMITTED'], array_values(array_unique($levels)), 'Applying a payment, and what follows it, runs at READ COMMITTED.');

        // On a server where it may not be set, the shop goes on, and says
        // what that means for the shop: not for sign-in and saves.
        Log::spy();
        $levels = [];
        ReadCommittedTransaction::pretendItCannotBeSet();
        $this->assertSame(StartStatus::PayAt, $this->pressPay([LineRequest::original($this->pieceForSale()->id)])->status);
        $this->assertSame([], $levels);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $line): bool => str_contains($line, 'The shop\'s checkouts and payments run at the database\'s own isolation level')
            && str_contains($line, 'its binary log is in STATEMENT format') && str_contains($line, 'Nothing is sold twice'))->atLeast()->once();
    }

    /**
     * Finding R-9, without any timing. At REPEATABLE READ a plain read
     * answers from a snapshot that can be older than the wait for a lock.
     * A buyer whose transaction began before the last print was reserved
     * by someone else must still be told it has sold out. As it was, the
     * count came from her snapshot and she was let in: one print, two
     * holds.
     */
    public function test_the_last_print_is_not_sold_twice_to_a_buyer_whose_snapshot_is_older_than_the_other_buyers_hold(): void
    {
        $size = $this->printOf($this->pieceForSale(), stock: 1);
        config(['shop.fake.max_transaction_level' => 1]);

        // Her transaction, at the server's own level (REPEATABLE READ, or
        // set so where the server's is READ COMMITTED, as on the host),
        // has read something: its snapshot is taken.
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');

        try {
            $start = $this->olderSnapshotPressesPay($size);
        } finally {
            DB::statement('SET SESSION transaction_isolation = @@GLOBAL.transaction_isolation');
        }

        // Told it sold out; or, where the database refuses a locking read
        // behind a snapshot (MariaDB 11.6 and later, error 1020), asked to
        // try again. Never let in.
        $this->assertContains($start->status, [StartStatus::Changed, StartStatus::TryAgain]);

        if ($start->status === StartStatus::Changed) {
            $this->assertSame([ChangeKind::SoldOut], array_map(fn ($change) => $change->kind, $start->changes));
        }

        $this->assertSame(1, PrintStock::reserved($size->id));
        $this->assertSame(1, Order::query()->count());
    }

    private function olderSnapshotPressesPay(PrintOption $size): mixed
    {
        return DB::transaction(function () use ($size) {
            $this->assertSame('REPEATABLE-READ', DB::selectOne('select @@transaction_isolation as level')->level);
            $this->assertSame(0, PrintStock::reserved($size->id));

            // Someone else reserves the last print, and that is committed.
            $usual = DB::getDefaultConnection();
            DB::setDefaultConnection(self::SOMEONE_ELSE);
            config(['shop.fake.max_transaction_level' => 0]);

            try {
                $this->assertSame(StartStatus::PayAt, $this->pressPay([LineRequest::print($size->id, 1)])->status);
            } finally {
                config(['shop.fake.max_transaction_level' => 1]);
                DB::setDefaultConnection($usual);
            }

            // Her snapshot still shows none reserved.
            $this->assertSame(0, PrintStock::reserved($size->id));

            return $this->pressPay([LineRequest::print($size->id, 1)]);
        });
    }

    private function deadlock(): QueryException
    {
        $killed = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        $killed->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

        return new QueryException((string) config('database.default'), 'update `reservations` set `state` = ?', [], $killed);
    }

    /** Finding R-8: a transaction the database kills is run again, and what its first attempt wrote down to be told went with it. */
    public function test_a_transaction_that_has_to_give_way_is_run_again_and_announces_only_what_was_committed(): void
    {
        $order = $this->orderAtThePaymentPage(LineRequest::original($this->pieceForSale()->id));
        $attempts = 0;

        $result = ShopTransaction::run(function () use ($order, &$attempts): string {
            $attempts++;
            Announcements::record($order->id, AnnouncementKind::Paid);

            if ($attempts < 3) {
                throw $this->deadlock();
            }

            return 'done';
        });

        $this->assertSame(['done', 3], [$result, $attempts]);
        $this->assertSame(1, OrderAnnouncement::query()->where('order_id', $order->id)->count());

        // Any other error is not tried again.
        $attempts = 0;

        try {
            ShopTransaction::run(function () use (&$attempts): never {
                $attempts++;

                throw new RuntimeException('Something else.');
            });
        } catch (RuntimeException) {
            // As thrown.
        }

        $this->assertSame(1, $attempts);
    }

    public function test_after_the_last_attempt_nothing_is_written_and_every_caller_has_a_try_again_answer(): void
    {
        $attempts = 0;

        try {
            ShopTransaction::run(function () use (&$attempts): never {
                $attempts++;

                throw $this->deadlock();
            });
            $this->fail('It did not give up.');
        } catch (ShopBusy $busy) {
            $this->assertSame(ShopTransaction::ATTEMPTS, $attempts);
            $this->assertInstanceOf(QueryException::class, $busy->getPrevious());
        }

        // A buyer pressing "Pay" while the database keeps killing her
        // transaction is asked to try again: no error, nothing written.
        $piece = $this->pieceForSale();
        Order::creating(fn () => throw $this->deadlock());

        try {
            $start = $this->pressPay([LineRequest::original($piece->id)]);
        } finally {
            Order::flushEventListeners();
            Order::clearBootedModels();
        }

        $this->assertSame([StartStatus::TryAgain, null], [$start->status, $start->order]);
        $this->assertSame([0, 0], [Order::query()->count(), Reservation::query()->count()]);

        // And pressing again goes through.
        $this->assertSame(StartStatus::PayAt, $this->pressPay([LineRequest::original($piece->id)])->status);
        $this->assertSame(PaymentState::Waiting, Order::query()->sole()->payment_state);
    }
}
