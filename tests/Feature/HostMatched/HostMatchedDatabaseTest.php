<?php

namespace Tests\Feature\HostMatched;

use App\Enums\SizesState;
use App\Jobs\GeneratePhotoSizes;
use App\Models\Artwork;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\Conversion\ConversionOptions;
use App\Photos\Conversion\ConversionResult;
use App\Photos\Conversion\PhotoConverter;
use App\Photos\PhotoSizes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * What the Hostinger database does differently from development, tried
 * against the host-matched MariaDB (docs/host-matched-database.md): 12.3,
 * idle connections closed by the server after 20 seconds, READ COMMITTED.
 *
 * Runs only with `make hostdb-test` (HOST_MATCHED_DB=1); everywhere else
 * each test is skipped before it touches a database. Each waits longer than
 * the timeout, so the four take about a minute and a half.
 *
 * Not inside RefreshDatabase's transaction: a connection that is in a
 * transaction cannot be reconnected, which is half of what is tried here.
 * Instead each test starts and ends with an empty schema (migrate:fresh),
 * which the other tests, run after it, find as RefreshDatabase leaves it.
 */
#[Group('host-db')]
class HostMatchedDatabaseTest extends TestCase
{
    use WorksWithPhotos;

    /** Longer than the server's wait_timeout of 20 seconds. */
    private const IDLE_SECONDS = 23;

    protected function setUp(): void
    {
        if (getenv('HOST_MATCHED_DB') !== '1') {
            $this->markTestSkipped('Only against the host-matched MariaDB: make hostdb-test.');
        }

        parent::setUp();

        // Refuse to empty anything but the disposable server's test database.
        $this->assertSame(3307, (int) config('database.connections.mariadb.port'));
        $this->assertSame('cornelia_test', DB::connection()->getDatabaseName());
        $this->assertStringStartsWith('12.3.', (string) DB::selectOne('SELECT VERSION() AS v')->v);

        $this->artisan('migrate:fresh')->assertSuccessful();
        $this->beforeApplicationDestroyed(function () {
            DB::reconnect();
            $this->artisan('migrate:fresh')->assertSuccessful();
        });
    }

    public function test_the_server_is_configured_like_the_host(): void
    {
        $server = DB::selectOne(<<<'SQL'
            SELECT VERSION() AS version, @@global.wait_timeout AS wait_timeout,
                @@global.transaction_isolation AS isolation,
                @@character_set_server AS charset, @@collation_server AS collation,
                @@character_set_client AS client_charset, @@log_bin AS log_bin
            SQL);

        $this->assertStringStartsWith('12.3.4', $server->version);
        $this->assertSame(20, (int) $server->wait_timeout);
        $this->assertSame('READ-COMMITTED', $server->isolation);
        $this->assertSame('utf8mb4', $server->charset);
        $this->assertSame('utf8mb4_unicode_ci', $server->collation);
        $this->assertSame('utf8mb4', $server->client_charset);
        $this->assertSame(0, (int) $server->log_bin);
    }

    public function test_an_idle_connection_is_reconnected_for_a_query_outside_a_transaction(): void
    {
        $before = $this->connectionId();
        sleep(self::IDLE_SECONDS);

        $this->assertNotSame($before, $this->connectionId(), 'The server should have closed the idle connection, and Laravel opened a new one.');
    }

    public function test_an_idle_connection_is_reconnected_when_a_transaction_begins(): void
    {
        $before = $this->connectionId();
        sleep(self::IDLE_SECONDS);

        $user = DB::transaction(fn () => User::factory()->create());

        $this->assertNotSame($before, $this->connectionId());
        $this->assertTrue(User::whereKey($user->id)->exists());
    }

    /**
     * Inside a transaction Laravel does not reconnect: the server has
     * closed the connection and rolled the transaction back, so the work
     * done in it is gone and must not be carried on silently. The query
     * fails with a lost-connection error; the rollback that follows fails
     * too, but leaves the connection's transaction count at zero, so the
     * next query outside a transaction reconnects.
     */
    public function test_a_transaction_left_idle_fails_and_loses_its_work(): void
    {
        DB::beginTransaction();
        $user = User::factory()->create();
        sleep(self::IDLE_SECONDS);

        try {
            DB::select('SELECT 1');
            $this->fail('A query on a connection the server had closed, inside a transaction, succeeded.');
        } catch (QueryException $lost) {
            // MariaDB 12.3 with PHP's mysqlnd: 2006, which Laravel counts as a lost connection.
            $this->assertStringContainsString('2006 MySQL server has gone away', $lost->getMessage());
        }

        try {
            DB::rollBack();
        } catch (PDOException) {
            // Expected: PDO's own rollback has no connection to send it on
            // (2006, "MySQL server has gone away"); Laravel rethrows it as it is.
        }

        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(User::whereKey($user->id)->exists(), 'The server should have rolled the transaction back.');
    }

    /**
     * A photograph's sizes made through the database queue, as on the host,
     * with the image work held for longer than the server's timeout: the
     * worker's connection is closed while it converts, and must come back
     * for the job to record the sizes and to delete itself from the queue.
     */
    public function test_a_photo_job_that_works_longer_than_the_timeout_still_finishes(): void
    {
        $this->setUpPhotos();
        config(['queue.default' => 'database']);

        $editor = User::factory()->editor()->create();
        $piece = Artwork::factory()->create();

        $photo = $this->upload($editor, $piece);
        $this->assertStringContainsString(class_basename(GeneratePhotoSizes::class), (string) DB::table('jobs')->value('payload'), 'The upload should have queued its sizes job.');

        $this->app->bind(PhotoConverter::class, fn () => new class(ConversionOptions::fromConfig()) extends PhotoConverter
        {
            public function convert(string $sourcePath, string $kind, string $directory): ConversionResult
            {
                sleep(23);

                return parent::convert($sourcePath, $kind, $directory);
            }
        });
        $this->app->forgetInstance(PhotoSizes::class);

        $before = $this->connectionId();
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--memory' => 4096, '--queue' => (string) config('photos.generation.queue', 'default')])
            ->assertSuccessful();

        $photo = Photograph::withTrashed()->findOrFail($photo->id);
        $this->assertSame(SizesState::Ready, $photo->sizes_state);
        $this->assertNotEmpty($photo->sizes);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertNotSame($before, $this->connectionId());
    }

    private function connectionId(): int
    {
        return (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    }
}
