<?php

namespace Tests\Feature\Security;

use App\Actions\People\RevokeAccess;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Support\SecurityConfiguration;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Security review A7: settings that would quietly turn a protection off stop
 * the application (App\Support\SecurityConfiguration, run at every start
 * from AppServiceProvider::boot).
 */
class SecurityConfigurationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A production configuration with every rule met; each test breaks one.
     */
    private function production(): void
    {
        config([
            'session.driver' => 'database',
            'session.secure' => true,
            'session.block' => true,
            'session.block_store' => 'database',
            'app.url' => 'https://corneliahull.example',
            'app.debug' => false,
            'cache.default' => 'database',
            'cache.limiter' => null,
        ]);
    }

    /**
     * @return list<string>
     */
    private function problems(string $environment = 'production'): array
    {
        return SecurityConfiguration::problems($environment, app('config'), app('cache'));
    }

    public function test_a_safe_production_configuration_passes(): void
    {
        $this->production();

        $this->assertSame([], $this->problems());
    }

    public function test_the_browser_testing_instance_passes_with_its_own_settings(): void
    {
        // .env.e2e: database sessions and cache, plain http on localhost.
        config([
            'session.driver' => 'database',
            'session.secure' => null,
            'session.block' => true,
            'session.block_store' => null,
            'app.url' => 'http://localhost:8100',
            'app.debug' => false,
            'cache.default' => 'database',
            'cache.limiter' => null,
        ]);

        $this->assertSame([], $this->problems('e2e'));
    }

    public function test_local_development_and_the_tests_are_not_checked(): void
    {
        config(['session.driver' => 'file', 'app.url' => '', 'cache.default' => 'array']);

        $this->assertSame([], $this->problems('local'));
        $this->assertSame([], $this->problems('testing'));
        $this->assertNotSame([], $this->problems('staging'));
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function brokenSettings(): array
    {
        return [
            'file sessions, production' => ['production', ['session.driver' => 'file'], 'session.driver'],
            'cookie sessions, staging' => ['staging', ['session.driver' => 'cookie'], 'session.driver'],
            'redis sessions, e2e' => ['e2e', ['session.driver' => 'redis'], 'session.driver'],
            'no APP_URL' => ['staging', ['app.url' => ''], 'starting with http://'],
            'APP_URL not a web address' => ['e2e', ['app.url' => 'corneliahull.example'], 'starting with http://'],
            'APP_URL ftp' => ['production', ['app.url' => 'ftp://corneliahull.example'], 'starting with http://'],
            'APP_URL http in production' => ['production', ['app.url' => 'http://corneliahull.example'], 'https:// in production'],
            'insecure cookie' => ['production', ['session.secure' => false], 'session.secure'],
            'secure cookie unset' => ['production', ['session.secure' => null], 'session.secure'],
            'debug on' => ['production', ['app.debug' => true], 'app.debug'],
            'no session blocking' => ['production', ['session.block' => false], 'session.block'],
            'no session blocking, staging' => ['staging', ['session.block' => false], 'session.block'],
            'locks in an array store' => ['production', ['session.block_store' => 'array'], 'session.block'],
            'locks in an array store, e2e' => ['e2e', ['session.block_store' => 'array'], 'session.block'],
            'locks in a null store, staging' => ['staging', ['session.block_store' => 'null-store'], 'session.block'],
            'locks in a failover store that falls back to an array' => ['staging', ['session.block_store' => 'failover', 'cache.stores.failover.stores' => ['database', 'array']], 'session.block'],
            'locks in a failover store that falls back to nothing' => ['production', ['session.block_store' => 'failover', 'cache.stores.failover.stores' => ['database', 'null-store']], 'session.block'],
            'locks in a failover store with no stores' => ['production', ['session.block_store' => 'failover', 'cache.stores.failover.stores' => []], 'session.block'],
            'limits counted in a failover store that falls back to an array' => ['e2e', ['cache.limiter' => 'failover', 'cache.stores.failover.stores' => ['database', 'array']], 'cache.limiter'],
            'lock no longer than the wait' => ['staging', ['session.block_lock_seconds' => 10, 'session.block_wait_seconds' => 10], 'longer than session.block_wait_seconds'],
            'lock shorter than the wait' => ['production', ['session.block_lock_seconds' => 5], 'longer than session.block_wait_seconds'],
            'no mail timeout' => ['production', ['mail.mailers.smtp.timeout' => null], 'mail.mailers.smtp.timeout (MAIL_TIMEOUT) must be set'],
            'empty mail timeout' => ['e2e', ['mail.mailers.smtp.timeout' => ''], 'mail.mailers.smtp.timeout (MAIL_TIMEOUT) must be set'],
            'zero mail timeout' => ['staging', ['mail.mailers.smtp.timeout' => 0], 'mail.mailers.smtp.timeout (MAIL_TIMEOUT) must be set'],
            'mail timeout as long as the lock' => ['production', ['mail.mailers.smtp.timeout' => 30], 'seconds longer than mail.mailers.smtp.timeout'],
            'mail timeout within the margin of the lock' => ['staging', ['mail.mailers.smtp.timeout' => 21], 'seconds longer than mail.mailers.smtp.timeout'],
            'another SMTP mailer without a timeout' => ['production', ['mail.mailers.backup' => ['transport' => 'smtp', 'host' => 'mail.example']], 'mail.mailers.backup.timeout must be set'],
            'limits counted in an array store' => ['staging', ['cache.default' => 'array', 'session.block_store' => 'database'], 'cache.limiter'],
            'limits counted nowhere' => ['production', ['cache.limiter' => 'null-store'], 'cache.limiter'],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('brokenSettings')]
    public function test_each_unsafe_setting_is_named(string $environment, array $settings, string $named): void
    {
        $this->production();
        config(['cache.stores.null-store' => ['driver' => 'null'], 'cache.stores.failover' => ['driver' => 'failover', 'stores' => ['database', 'file']]]);
        config($settings);

        $problems = $this->problems($environment);

        $this->assertNotEmpty(array_filter($problems, fn (string $p): bool => str_contains($p, $named)), "Not named: {$named}\n".implode("\n", $problems));
    }

    public function test_photo_disks_that_overlap_stop_the_application(): void
    {
        $this->production();
        Storage::fake('public');
        $this->assertSame([], $this->problems());

        // The originals inside the public disk: served, and swept by reconcile.
        config(['filesystems.disks.originals.root' => Storage::disk('public')->path('originals')]);
        Storage::forgetDisk('originals');
        $problems = $this->problems('staging');
        $this->assertNotEmpty(array_filter($problems, fn (string $p): bool => str_contains($p, 'photos.disks.originals')), implode("\n", $problems));
        $this->assertSame([], $this->problems('local'));

        // An empty photo folder would hand the whole public disk to reconcile.
        config(['filesystems.disks.originals.root' => storage_path('app/photo-originals')]);
        Storage::forgetDisk('originals');
        config(['photos.public_directory' => '']);
        $this->assertNotEmpty(array_filter($this->problems('e2e'), fn (string $p): bool => str_contains($p, 'photos.public_directory')));

        $this->expectException(RuntimeException::class);
        SecurityConfiguration::enforce('production', app('config'), app('cache'), console: false, worker: false, warn: fn () => null);
    }

    public function test_the_shipped_lock_and_mail_timeout_leave_a_margin(): void
    {
        // config/session.php and config/mail.php, as the tests load them
        // (phpunit.xml sets neither SESSION_BLOCK_LOCK_SECONDS nor
        // MAIL_TIMEOUT).
        $this->assertSame(30, config('session.block_lock_seconds'));
        $this->assertSame(10, config('session.block_wait_seconds'));
        $this->assertEquals(5, config('mail.mailers.smtp.timeout'));
        $this->assertGreaterThanOrEqual(
            config('mail.mailers.smtp.timeout') + SecurityConfiguration::LOCK_MARGIN_SECONDS,
            config('session.block_lock_seconds'),
        );

        $this->production();
        $this->assertSame([], $this->problems());
        $this->assertSame([], $this->problems('staging'));
    }

    public function test_a_longer_mail_timeout_passes_with_a_longer_lock(): void
    {
        $this->production();
        config(['mail.mailers.smtp.timeout' => '20', 'session.block_lock_seconds' => 30]);

        $this->assertSame([], $this->problems());

        config(['session.block_lock_seconds' => 29]);

        $this->assertNotSame([], $this->problems());
    }

    public function test_mailers_that_do_not_use_smtp_need_no_timeout(): void
    {
        $this->production();
        config(['mail.mailers.log' => ['transport' => 'log'], 'mail.mailers.ses' => ['transport' => 'ses']]);

        $this->assertSame([], $this->problems());
    }

    public function test_a_failover_store_of_shared_stores_passes(): void
    {
        $this->production();
        config([
            'cache.stores.failover.stores' => ['database', 'file'],
            'session.block_store' => 'failover',
            'cache.limiter' => 'failover',
        ]);

        $this->assertSame([], $this->problems());
        $this->assertSame([], $this->problems('staging'));
    }

    public function test_a_failover_store_that_falls_back_to_itself_is_refused(): void
    {
        $this->production();
        config(['cache.stores.failover.stores' => ['failover'], 'session.block_store' => 'failover']);

        $this->assertNotEmpty(array_filter($this->problems(), fn (string $p): bool => str_contains($p, 'session.block')));
    }

    public function test_a_lock_store_that_cannot_lock_is_refused_in_production(): void
    {
        $this->production();
        Cache::extend('no-locks', fn () => Cache::repository(new class implements Store
        {
            public function get($key) {}

            public function many(array $keys)
            {
                return [];
            }

            public function put($key, $value, $seconds)
            {
                return true;
            }

            public function putMany(array $values, $seconds)
            {
                return true;
            }

            public function increment($key, $value = 1)
            {
                return 1;
            }

            public function decrement($key, $value = 1)
            {
                return 0;
            }

            public function forever($key, $value)
            {
                return true;
            }

            public function touch($key, $seconds)
            {
                return true;
            }

            public function forget($key)
            {
                return true;
            }

            public function flush()
            {
                return true;
            }

            public function getPrefix()
            {
                return '';
            }
        }));
        config(['cache.stores.no-locks' => ['driver' => 'no-locks'], 'session.block_store' => 'no-locks']);

        $this->assertCount(1, array_filter($this->problems(), fn (string $p): bool => str_contains($p, 'atomic locks')));
    }

    public function test_messages_name_the_setting_never_its_value(): void
    {
        $this->production();
        config(['app.url' => 'http://secret-host.example', 'session.driver' => 'secret-driver']);

        $message = implode(' ', $this->problems());

        $this->assertStringNotContainsString('secret-host', $message);
        $this->assertStringNotContainsString('secret-driver', $message);
    }

    public function test_web_requests_and_workers_are_stopped_other_commands_are_warned(): void
    {
        $this->production();
        config(['session.driver' => 'file']);
        $warnings = [];
        $warn = function (string $message) use (&$warnings): void {
            $warnings[] = $message;
        };

        foreach (['a web request' => [false, false], 'a worker' => [true, true]] as $label => [$console, $worker]) {
            try {
                SecurityConfiguration::enforce('production', app('config'), app('cache'), $console, $worker, $warn);
                $this->fail("{$label} was not stopped.");
            } catch (RuntimeException $stopped) {
                $this->assertStringContainsString('session.driver', $stopped->getMessage());
            }
        }
        $this->assertSame([], $warnings);

        SecurityConfiguration::enforce('production', app('config'), app('cache'), true, false, $warn);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('session.driver', $warnings[0]);

        // Nothing to say: nothing happens.
        $this->production();
        SecurityConfiguration::enforce('production', app('config'), app('cache'), false, false, $warn);
        $this->assertCount(1, $warnings);
    }

    public function test_the_application_checks_at_every_start(): void
    {
        $this->assertContains('queue:work', SecurityConfiguration::WORKER_COMMANDS);
        $this->assertContains('schedule:run', SecurityConfiguration::WORKER_COMMANDS);

        $source = (string) file_get_contents(app_path('Providers/AppServiceProvider.php'));
        $this->assertStringContainsString('SecurityConfiguration::enforce(', $source);
    }

    public function test_revoke_access_refuses_sessions_it_cannot_end(): void
    {
        $user = User::factory()->editor()->create();
        DB::table('sessions')->insert([
            'id' => 'elsewhere', 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => '', 'last_activity' => time(),
        ]);
        $token = $user->remember_token;

        foreach (['file', 'cookie', 'redis'] as $driver) {
            config(['session.driver' => $driver]);

            try {
                app(RevokeAccess::class)($user, RevocationReason::AccountDisabled);
                $this->fail("RevokeAccess appeared to end {$driver} sessions.");
            } catch (LogicException $refused) {
                $this->assertStringContainsString('session.driver', $refused->getMessage());
            }
        }

        // Nothing was half done.
        $this->assertSame($token, $user->fresh()?->remember_token);

        config(['session.driver' => 'database']);
        app(RevokeAccess::class)($user, RevocationReason::AccountDisabled);
        $this->assertDatabaseMissing('sessions', ['id' => 'elsewhere']);
    }
}
