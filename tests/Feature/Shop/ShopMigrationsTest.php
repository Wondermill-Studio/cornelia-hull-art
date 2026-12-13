<?php

namespace Tests\Feature\Shop;

use App\Models\Order;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Shop\CommitsItsData;
use Tests\TestCase;
use Throwable;

/**
 * The shop's migrations can be taken back and applied again, over a
 * catalog that already has pieces and photographs in it, as the owner's
 * local site and one day the live one do.
 *
 * Changing tables ends any open transaction in MariaDB, so this does not
 * run inside the usual test transaction; it commits a piece and a
 * photograph and removes them afterwards. Whatever happens, tearDown()
 * leaves every migration applied for the tests that follow.
 */
class ShopMigrationsTest extends TestCase
{
    use CommitsItsData;
    use RefreshDatabase;

    /** Every migration from the shop onward (7 December 2026), counted from the files. */
    private static function migrationsFromShopOnward(): int
    {
        return count(array_filter(
            glob(database_path('migrations/*.php')) ?: [],
            static fn (string $file): bool => basename($file) >= '2026_12_07_',
        ));
    }

    private const TABLES = [
        'orders', 'order_items', 'reservations', 'checkouts', 'payment_events', 'refunds', 'shipments', 'order_item_shipment',
        'series', 'series_styles', 'series_options', 'photograph_series_style', 'requests', 'quotes',
        'fake_gateway_checkouts', 'fake_gateway_refunds', 'fake_gateway_messages', 'fake_gateway_scripts', 'order_announcements', 'order_emails', 'request_emails',
    ];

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

        $this->setUpCommittedData(['artworks', 'photographs', 'categories']);
    }

    protected function tearDown(): void
    {
        Artisan::call('migrate', ['--force' => true]);
        $this->tearDownCommittedData();

        parent::tearDown();
    }

    public function test_the_shops_migrations_go_down_and_up_again_over_existing_pieces(): void
    {
        // A piece and its photograph from before the shop: written without
        // the new columns, and available with a price as the studio left it.
        $category = DB::table('categories')->insertGetId(['name' => 'Stones', 'singular' => 'Stone', 'slug' => 'stones']);
        $piece = DB::table('artworks')->insertGetId([
            'category_id' => $category, 'title' => 'Heron', 'availability' => 'available', 'price_cents' => 12000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $photo = DB::table('photographs')->insertGetId([
            'artwork_id' => $piece, 'source_path' => 'test/heron.jpg', 'original_name' => 'heron.jpg', 'mime_type' => 'image/jpeg',
            'byte_size' => 1000, 'checksum_sha256' => str_repeat('a', 64), 'width' => 10, 'height' => 10, 'public_token' => str_repeat('b', 32),
        ]);

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => self::migrationsFromShopOnward(), '--force' => true]), Artisan::output());

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} is still there after going down");
        }
        $this->assertFalse(Schema::hasColumn('artworks', 'sales_method'));
        $this->assertFalse(Schema::hasColumn('photographs', 'series_id'));
        // Nothing of the catalog was lost, and the earlier rule is back.
        $this->assertSame(12000, (int) DB::table('artworks')->where('id', $piece)->value('price_cents'));
        $this->assertSame($piece, (int) DB::table('photographs')->where('id', $photo)->value('artwork_id'));
        $this->assertOwnerRuleRefuses(['artwork_id' => null]);
        // The last migration before the shop is still applied.
        $this->assertTrue(Schema::hasTable('inquiries'));

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} did not come back");
        }
        // The piece from before behaves as before: at a fixed price.
        $row = DB::table('artworks')->where('id', $piece)->first();
        $this->assertSame(['fixed_price', 'available', 12000], [$row->sales_method, $row->availability, (int) $row->price_cents]);
        $this->assertNull(DB::table('photographs')->where('id', $photo)->value('series_id'));
        $this->assertOwnerRuleRefuses(['artwork_id' => null]);
        $this->assertSame(1, DB::table('permissions')->where('name', 'manage-orders')->count());

        // A second time round, so that neither direction leaves anything
        // behind that the other trips over (an index, a constraint).
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => self::migrationsFromShopOnward(), '--force' => true]), Artisan::output());
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->assertTrue(Schema::hasTable('reservations'));
    }

    /**
     * The review of Phase 5: taking a shop migration back drops what was
     * sold and asked for. On the live site that is refused once there is
     * anything to lose.
     */
    public function test_on_the_live_site_a_shop_migration_is_not_taken_back_once_there_are_orders(): void
    {
        foreach (glob(database_path('migrations/2026_12_0[78]_*.php')) ?: [] as $file) {
            $this->assertMatchesRegularExpression('/function down\(\): void\s*\{\s*CommerceRecords::refuseToLoseThem\(/', (string) file_get_contents($file), basename($file).' does not ask first');
        }

        $order = Order::factory()->create()->id;

        $latestShopMigration = 'database/migrations/2026_12_08_100000_add_address_hash_to_orders.php';

        try {
            $this->app->detectEnvironment(fn (): string => 'production');

            try {
                Artisan::call('migrate:rollback', ['--path' => $latestShopMigration, '--force' => true]);
                $refused = null;
            } catch (Throwable $error) {
                $refused = $error->getMessage();
            }

            $this->assertTrue(Schema::hasColumn('orders', 'address_hash'), 'the latest shop migration was taken back on the live site with an order in it');
            $this->assertStringContainsString('is not taken back on the live site', (string) $refused);
            $this->assertStringContainsString('orders', (string) $refused);

            // Elsewhere it goes down as before, whatever the tables hold.
            $this->app->detectEnvironment(fn (): string => 'testing');
            $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $latestShopMigration, '--force' => true]), Artisan::output());
            $this->assertFalse(Schema::hasColumn('orders', 'address_hash'));
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());

            // And on the live site too while there is nothing to lose.
            DB::table('orders')->where('id', $order)->delete();
            $this->app->detectEnvironment(fn (): string => 'production');
            $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $latestShopMigration, '--force' => true]), Artisan::output());
        } finally {
            $this->app->detectEnvironment(fn (): string => 'testing');
            DB::table('orders')->where('id', $order)->delete();
        }
    }

    public function test_the_rules_the_database_keeps_are_there_as_built(): void
    {
        $columns = fn (string $table) => collect(DB::select(
            'select column_name as name, generation_expression as expression, extra from information_schema.columns where table_schema = database() and table_name = ? and generation_expression is not null',
            [$table],
        ))->keyBy('name');

        // Stored generated columns, each under a unique index.
        foreach (['reservations' => 'live_artwork_id', 'checkouts' => 'live_order_id', 'orders' => 'live_quote_id'] as $table => $column) {
            $generated = $columns($table)->get($column);
            $this->assertNotNull($generated, "{$table}.{$column} is not a generated column");
            $this->assertStringContainsStringIgnoringCase('STORED', (string) $generated->extra, "{$table}.{$column}");

            $index = collect(Schema::getIndexes($table))->first(fn (array $index) => $index['columns'] === [$column]);
            $this->assertTrue($index['unique'] ?? false, "{$table}.{$column} has no unique index");
        }

        $this->assertStringContainsString("in ('held','taken')", (string) $columns('reservations')->get('live_artwork_id')?->expression);
        $this->assertStringContainsString("in ('starting','open','paid')", (string) $columns('checkouts')->get('live_order_id')?->expression);
        $this->assertStringContainsString("'not_completed'", (string) $columns('orders')->get('live_quote_id')?->expression);

        // Unique where the plan says once only.
        foreach ([
            'orders' => [['number'], ['public_token'], ['submission_key']],
            'checkouts' => [['idempotency_key'], ['gateway_reference']],
            'payment_events' => [['gateway', 'event_id']],
            'refunds' => [['gateway_reference'], ['idempotency_key']],
            'quotes' => [['token_hash']],
            'series' => [['slug']],
        ] as $table => $uniques) {
            foreach ($uniques as $unique) {
                $index = collect(Schema::getIndexes($table))->first(fn (array $index) => $index['columns'] === $unique);
                $this->assertTrue($index['unique'] ?? false, "{$table}: ".implode(', ', $unique));
            }
        }

        // Indexes for what the next packages ask often.
        foreach ([
            'orders' => ['payment_state', 'created_at'],
            'reservations' => ['state', 'close_after'],
            'checkouts' => ['state', 'closes_at'],
            'payment_events' => ['applied_at', 'received_at'],
        ] as $table => $wanted) {
            $this->assertNotNull(collect(Schema::getIndexes($table))->first(fn (array $index) => $index['columns'] === $wanted), "{$table}: ".implode(', ', $wanted));
        }

        // Secrets and the gateway's identifiers are compared byte for byte.
        foreach ([['orders', 'public_token'], ['checkouts', 'idempotency_key'], ['checkouts', 'gateway_reference'], ['payment_events', 'event_id'], ['refunds', 'gateway_reference']] as [$table, $column]) {
            $collation = DB::selectOne('select collation_name as name from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?', [$table, $column]);
            $this->assertSame('utf8mb4_bin', $collation?->name, "{$table}.{$column}");
        }

        // Every table of the shop is InnoDB: row locks and foreign keys depend on it.
        $engines = collect(DB::select('select table_name as name, engine from information_schema.tables where table_schema = database()'))->pluck('engine', 'name');
        foreach (self::TABLES as $table) {
            $this->assertSame('InnoDB', $engines[$table] ?? null, $table);
        }
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function assertOwnerRuleRefuses(array $change): void
    {
        try {
            DB::table('photographs')->update($change);
            $this->fail('A photograph with no owner was accepted.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('photographs_one_owner', $e->getMessage());
        }
    }
}
