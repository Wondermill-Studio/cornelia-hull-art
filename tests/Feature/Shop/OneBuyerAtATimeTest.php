<?php

namespace Tests\Feature\Shop;

use App\Models\Artwork;
use App\Models\Order;
use App\Models\PrintOption;
use App\Models\Reservation;
use App\Shop\PrintStock;
use App\Support\ReadCommittedTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Shop\CommitsItsData;
use Tests\TestCase;

/**
 * Two buyers at the same moment (plan section 7), with the second buyer on
 * a database connection of her own, as SaveWhilePhotoSizesAreMadeTest has
 * the queue on one.
 *
 * What is shown here is the database's part, which holds whatever the code
 * above it does:
 *
 * - One held or taken reservation per original. While the first buyer's
 *   transaction is open, the second's insert WAITS on the unique index
 *   (here it is given one second, then gives up: error 1205); once the
 *   first has committed, the second is refused (error 1062, a duplicate).
 *   At no moment are there two.
 * - Free print stock is read under a lock on the print size. The second
 *   buyer cannot read it while the first holds the lock, and afterwards
 *   sees what the first reserved.
 *
 * These are the queries to run on the real host before live commerce
 * (docs/hosting-verification.md): they depend on InnoDB row locks, on a
 * unique index over a stored generated column, and on READ COMMITTED.
 *
 * The tests do not run inside the usual test transaction, commit their
 * data, and empty the tables they used afterwards.
 */
class OneBuyerAtATimeTest extends TestCase
{
    use CommitsItsData;
    use RefreshDatabase;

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

        $this->setUpCommittedData(['users', 'artworks', 'print_options', 'orders', 'reservations']);

        // The second buyer waits one second for a lock, not the server's fifty.
        DB::connection(self::SOMEONE_ELSE)->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        $this->tearDownCommittedData();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function isolationLevels(): array
    {
        return [
            'as the server runs by default' => ['REPEATABLE READ'],
            'as the shop\'s transactions run (ReadCommittedTransaction)' => ['READ COMMITTED'],
        ];
    }

    #[DataProvider('isolationLevels')]
    public function test_two_buyers_cannot_both_hold_the_same_original(string $level): void
    {
        $piece = Artwork::factory()->available()->create();
        $hers = Order::factory()->create();
        $theirs = Order::factory()->create();
        $other = DB::connection(self::SOMEONE_ELSE);

        // For the next transaction of each buyer only.
        DB::statement("SET TRANSACTION ISOLATION LEVEL {$level}");
        $other->statement("SET SESSION TRANSACTION ISOLATION LEVEL {$level}");
        DB::beginTransaction();
        Reservation::factory()->create(['order_id' => $hers->id, 'artwork_id' => $piece->id]);

        // The first has not committed: the second can neither get in nor be
        // told "taken" yet. She waits.
        try {
            $other->table('reservations')->insert($this->hold($theirs->id, ['artwork_id' => $piece->id]));
            $this->fail('A second hold on the same original was accepted while the first was being written.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1] ?? null, 'expected a lock wait timeout: '.$e->getMessage());
        }

        DB::commit();

        // Now she is refused outright.
        try {
            $other->table('reservations')->insert($this->hold($theirs->id, ['artwork_id' => $piece->id]));
            $this->fail('A second hold on the same original was accepted.');
        } catch (UniqueConstraintViolationException $e) {
            $this->assertSame(1062, $e->errorInfo[1] ?? null);
            $this->assertStringContainsString('reservations_live_artwork_id_unique', $e->getMessage());
        }

        $this->assertSame(1, $other->table('reservations')->where('artwork_id', $piece->id)->count());
    }

    public function test_a_first_buyer_who_gives_up_lets_the_second_in_and_one_who_pays_never_does(): void
    {
        $piece = Artwork::factory()->available()->create();
        $first = Reservation::factory()->create(['artwork_id' => $piece->id]);
        $theirs = Order::factory()->create();
        $other = DB::connection(self::SOMEONE_ELSE);
        $second = fn () => $other->table('reservations')->insert($this->hold($theirs->id, ['artwork_id' => $piece->id]));

        // Rolled back: it never was.
        DB::beginTransaction();
        $this->assertTrue($first->release());
        DB::rollBack();
        try {
            $second();
            $this->fail('A release that was undone let a second buyer in.');
        } catch (UniqueConstraintViolationException) {
        }

        // Released for good: the piece is free at once, on any connection.
        $this->assertTrue($first->fresh()?->release());
        $second();
        $this->assertSame(1, Reservation::query()->where('artwork_id', $piece->id)->live()->count());

        // Paid for: nobody else, ever, until a person gives it back.
        $taken = Reservation::query()->where('artwork_id', $piece->id)->live()->firstOrFail();
        $this->assertTrue($taken->take());
        try {
            $other->table('reservations')->insert($this->hold(Order::factory()->create()->id, ['artwork_id' => $piece->id]));
            $this->fail('A sold original was held for someone else.');
        } catch (UniqueConstraintViolationException) {
        }
    }

    public function test_two_buyers_of_different_originals_do_not_wait_for_each_other(): void
    {
        $one = Artwork::factory()->available()->create();
        $two = Artwork::factory()->available()->create();
        $size = PrintOption::factory()->create();
        $hers = Order::factory()->create();
        $theirs = Order::factory()->create();

        DB::beginTransaction();
        Reservation::factory()->create(['order_id' => $hers->id, 'artwork_id' => $one->id]);

        // No waiting, no refusal: the index holds each piece separately,
        // and any number of rows with nothing in it (prints, released).
        DB::connection(self::SOMEONE_ELSE)->table('reservations')->insert($this->hold($theirs->id, ['artwork_id' => $two->id]));
        DB::connection(self::SOMEONE_ELSE)->table('reservations')->insert($this->hold($theirs->id, ['print_option_id' => $size->id, 'quantity' => 2]));
        DB::commit();

        $this->assertSame(3, Reservation::query()->count());
    }

    public function test_the_last_print_of_a_size_goes_to_one_buyer(): void
    {
        $size = PrintOption::factory()->limitedTo(3)->create();
        Reservation::factory()->ofPrint($size, quantity: 2)->create();
        $hers = Order::factory()->create();
        $theirs = Order::factory()->create();
        $other = DB::connection(self::SOMEONE_ELSE);

        // The first buyer reads the free stock under the print size's lock…
        DB::beginTransaction();
        [$locked, $free] = PrintStock::free($size->id) ?? [null, null];
        $this->assertSame($size->id, $locked?->id);
        $this->assertSame(1, $free);

        // …and until she is done the second cannot read it to decide.
        $other->beginTransaction();
        try {
            $other->table('print_options')->where('id', $size->id)->lockForUpdate()->first();
            $this->fail('A second buyer read the free stock while the first held the lock.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1] ?? null, 'expected a lock wait timeout: '.$e->getMessage());
        }
        $other->rollBack();

        Reservation::factory()->ofPrint($size)->create(['order_id' => $hers->id]);
        DB::commit();

        // The second, in her turn, finds none left and takes none.
        $other->beginTransaction();
        $stock = (int) $other->table('print_options')->where('id', $size->id)->lockForUpdate()->value('stock');
        $reserved = (int) $other->table('reservations')->where('print_option_id', $size->id)->whereIn('state', ['held', 'taken'])->sum('quantity');
        $other->commit();
        $this->assertSame(0, $stock - $reserved);

        // The same answer through the helper, at READ COMMITTED as the shop will ask.
        $this->assertSame(0, ReadCommittedTransaction::run(fn () => PrintStock::free($size->id))[1] ?? null);
        $this->assertSame(3, PrintStock::reserved($size->id));
        unset($theirs);
    }

    public function test_free_stock_counts_what_is_held_or_taken_and_gets_back_what_is_released(): void
    {
        $size = PrintOption::factory()->limitedTo(5)->create();
        $held = Reservation::factory()->ofPrint($size, quantity: 2)->create();
        $taken = Reservation::factory()->ofPrint($size)->taken()->create();
        Reservation::factory()->ofPrint($size, quantity: 4)->released()->create();
        Reservation::factory()->ofPrint(quantity: 3)->create();

        $free = fn (int $id) => DB::transaction(fn () => PrintStock::free($id))[1] ?? 'none';

        $this->assertSame(2, $free($size->id));
        // The recorded stock itself is never counted down.
        $this->assertSame(5, $size->fresh()?->stock);

        // Released: its prints are free again, with nothing written to the size.
        $this->assertTrue($held->release());
        $this->assertSame(4, $free($size->id));
        $this->assertSame(5, $size->fresh()?->stock);

        // Given back by hand after a refund.
        $this->assertTrue($taken->giveBack());
        $this->assertSame(5, $free($size->id));

        // Stock lowered below what is reserved is none free, never less.
        Reservation::factory()->ofPrint($size, quantity: 4)->create();
        $size->update(['stock' => 1]);
        $this->assertSame(0, $free($size->id));

        // No recorded stock means unlimited; no such size means nothing.
        $unlimited = PrintOption::factory()->create(['stock' => null]);
        Reservation::factory()->ofPrint($unlimited, quantity: 50)->create();
        $this->assertNull(DB::transaction(fn () => PrintStock::free($unlimited->id))[1]);
        $this->assertNull(DB::transaction(fn () => PrintStock::free(987654321)));
    }

    public function test_free_stock_is_only_read_inside_the_transaction_that_will_reserve_it(): void
    {
        $size = PrintOption::factory()->limitedTo(1)->create();

        $this->expectException(LogicException::class);
        PrintStock::free($size->id);
    }

    /**
     * @param  array<string, int>  $what
     * @return array<string, mixed>
     */
    private function hold(int $orderId, array $what): array
    {
        return ['order_id' => $orderId, 'quantity' => 1, 'state' => 'held', 'close_after' => now()->addMinutes(40), 'created_at' => now(), 'updated_at' => now(), ...$what];
    }
}
