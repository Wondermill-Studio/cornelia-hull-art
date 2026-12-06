<?php

namespace Tests\Feature\Security;

use App\Support\ReadCommittedTransaction;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\TestCase;

/**
 * When App\Support\ReadCommittedTransaction sets READ COMMITTED, decided
 * from the binary log settings a server would report, without a server
 * configured that way.
 */
class ReadCommittedTransactionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->forgetWarning();
    }

    protected function tearDown(): void
    {
        $this->forgetWarning();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, array{log_bin: mixed, format: mixed}|null, bool}>
     */
    public static function servers(): array
    {
        return [
            'MariaDB, no binary log' => ['mariadb', ['log_bin' => 0, 'format' => 'MIXED'], true],
            'MariaDB, ROW binary log' => ['mariadb', ['log_bin' => 1, 'format' => 'ROW'], true],
            'MariaDB, MIXED binary log' => ['mariadb', ['log_bin' => '1', 'format' => 'MIXED'], true],
            'MariaDB, STATEMENT binary log' => ['mariadb', ['log_bin' => 1, 'format' => 'STATEMENT'], false],
            'MySQL, statement binary log' => ['mysql', ['log_bin' => '1', 'format' => 'statement'], false],
            'MySQL, STATEMENT format but no binary log' => ['mysql', ['log_bin' => 0, 'format' => 'STATEMENT'], true],
            'MariaDB, nothing reported' => ['mariadb', null, true],
            'SQLite' => ['sqlite', ['log_bin' => 0, 'format' => 'ROW'], false],
            'PostgreSQL' => ['pgsql', ['log_bin' => 0, 'format' => 'ROW'], false],
        ];
    }

    /**
     * @param  array{log_bin: mixed, format: mixed}|null  $settings
     */
    #[DataProvider('servers')]
    public function test_read_committed_is_set_only_where_writes_still_work(string $driver, ?array $settings, bool $set): void
    {
        $this->assertSame($set, ReadCommittedTransaction::canReadCommitted(
            $driver,
            fn (): ?object => $settings === null ? null : (object) $settings,
        ));
    }

    public function test_it_is_not_set_when_the_settings_cannot_be_read(): void
    {
        Log::spy();

        $this->assertFalse(ReadCommittedTransaction::canReadCommitted('mariadb', $this->unreadable(...)));

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message): bool => str_contains($message, 'not READ COMMITTED')
                && str_contains($message, 'could not be read')
                && ! str_contains($message, 'secret-host'),
        );
    }

    public function test_skipping_it_is_logged_once_per_process(): void
    {
        Log::spy();
        $statement = fn (): object => (object) ['log_bin' => 1, 'format' => 'STATEMENT'];

        ReadCommittedTransaction::canReadCommitted('mariadb', $statement);
        ReadCommittedTransaction::canReadCommitted('mariadb', $statement);
        ReadCommittedTransaction::canReadCommitted('mysql', $this->unreadable(...));

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message): bool => str_contains($message, 'STATEMENT format'),
        );
    }

    public function test_nothing_is_logged_when_it_is_set_or_not_needed(): void
    {
        Log::spy();

        ReadCommittedTransaction::canReadCommitted('mariadb', fn (): object => (object) ['log_bin' => 1, 'format' => 'ROW']);
        ReadCommittedTransaction::canReadCommitted('sqlite', $this->unreadable(...));

        Log::shouldNotHaveReceived('warning');
    }

    private function unreadable(): never
    {
        throw new QueryException(
            'mariadb',
            'select @@log_bin as log_bin, @@binlog_format as format',
            [],
            new Exception('Unknown system variable on secret-host'),
        );
    }

    private function forgetWarning(): void
    {
        (new ReflectionProperty(ReadCommittedTransaction::class, 'warned'))->setValue(null, false);
    }
}
