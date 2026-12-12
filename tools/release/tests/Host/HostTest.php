<?php

declare(strict_types=1);

namespace Release\Tests\Host;

use PHPUnit\Framework\TestCase;
use Release\Host\Activator;
use Release\Host\Gate;
use Release\Host\Layout;
use Release\Host\Php;
use Release\Host\Pointer;
use Release\Host\Templates;
use Release\Tests\Support;
use RuntimeException;

/**
 * The host side of a deploy against a fake target: two tiny releases whose
 * artisan stands in for Laravel's, and the real front controller and cron
 * wrapper, the front controller behind PHP's built-in web server.
 */
final class HostTest extends TestCase
{
    private const string ONE = '20261211T144000Z-aaaaaaaaaaaa';

    private const string TWO = '20261212T090000Z-bbbbbbbbbbbb';

    private Layout $layout;

    /** @var resource|null */
    private $server = null;

    private int $port = 0;

    protected function setUp(): void
    {
        $base = Support::tempDir();
        $this->layout = new Layout($base.'/apps/staging', $base.'/public_html');

        foreach (['releases', 'incoming', 'shared/storage/framework', 'shared/storage/logs', 'shared/locks', 'shared/journal'] as $folder) {
            mkdir($this->layout->root.'/'.$folder, 0700, true);
        }

        mkdir($this->layout->public, 0755, true);
        file_put_contents($this->layout->env(), "APP_KEY=base64:test\n");
        file_put_contents($this->layout->public.'/index.php', Templates::frontController($this->layout));

        foreach ([self::ONE, self::TWO] as $release) {
            $this->fakeRelease($release);
        }
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server, 9);
            proc_close($this->server);
        }

        Support::cleanUp();
    }

    private function fakeRelease(string $name, string $page = ''): void
    {
        $directory = $this->layout->release($name);
        @mkdir($directory.'/public/build/assets', 0755, true);
        @mkdir($directory.'/bootstrap/cache', 0755, true);

        // What the release's index.php sees: its name and the storage it was given.
        file_put_contents($directory.'/public/index.php', '<?php '.$page.' echo '.var_export($name, true).', "|", $_SERVER["LARAVEL_STORAGE_PATH"] ?? "-";');
        file_put_contents($directory.'/public/build/assets/app-'.substr($name, -4).'.js', 'console.log('.var_export($name, true).');');
        file_put_contents($directory.'/public/build/assets/shared-1234.css', 'body{}');
        file_put_contents($directory.'/public/favicon.ico', 'icon of '.$name);
        file_put_contents($directory.'/public/hot', 'http://localhost:5173');

        // Laravel's artisan, as far as the deploy uses it.
        file_put_contents($directory.'/artisan', <<<'PHP'
            <?php
            $storage = getenv('LARAVEL_STORAGE_PATH');
            file_put_contents($storage.'/logs/artisan.log', basename(__DIR__).' '.implode(' ', array_slice($argv, 1))."\n", FILE_APPEND);
            match ($argv[1]) {
                'down' => [file_put_contents($storage.'/framework/down', '{}'), file_put_contents($storage.'/framework/maintenance.php', '<?php http_response_code(503); echo "the site\'s own 503"; exit;')],
                'up' => [unlink($storage.'/framework/down'), unlink($storage.'/framework/maintenance.php')],
                'optimize' => (decoct(fileperms(__DIR__.'/.env') & 0777) === '600' && file_get_contents(__DIR__.'/.env') !== '')
                    ? file_put_contents(__DIR__.'/bootstrap/cache/config.php', '<?php return [];') : exit(3),
                'fail' => exit(2),
                default => null,
            };
            PHP);
    }

    private function serve(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $this->port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
        fclose($socket);

        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$this->port, '-t', $this->layout->public, $this->layout->public.'/index.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4', 'PATH' => '/usr/bin:/bin']);
        $this->assertIsResource($server);
        $this->server = $server;

        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', $this->port);

            if ($probe !== false) {
                fclose($probe);

                return;
            }

            usleep(20_000);
        }

        $this->fail('The built-in server did not start.');
    }

    /** @return array{int, string, array<string, string>} */
    private function get(string $path = '/'): array
    {
        $body = @file_get_contents('http://127.0.0.1:'.$this->port.$path, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
        $headers = [];
        $status = 0;

        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)] = trim($value);
            }
        }

        return [$status, (string) $body, $headers];
    }

    public function test_the_first_request_after_every_switch_runs_the_release_the_pointer_names(): void
    {
        $this->serve();
        $pointer = new Pointer($this->layout);

        $this->assertSame(503, $this->get()[0], 'No pointer yet: nothing is served.');

        for ($i = 0; $i < 10; $i++) {
            $release = $i % 2 === 0 ? self::ONE : self::TWO;
            $pointer->switchTo($release);
            [$status, $body] = $this->get('/any/page?x='.$i);

            $this->assertSame(200, $status);
            $this->assertSame($release.'|'.$this->layout->storage(), $body);
        }

        $this->assertSame(self::TWO, $pointer->read());
        $this->assertSame('600', decoct(fileperms($this->layout->pointer()) & 0777));
    }

    public function test_a_pointer_that_is_missing_garbled_or_names_no_release_serves_nothing(): void
    {
        $this->serve();

        foreach (["../../etc\n", "20261211T144000Z-cccccccccccc\n", ''] as $content) {
            file_put_contents($this->layout->pointer(), $content);
            [$status, , $headers] = $this->get();

            $this->assertSame(503, $status);
            $this->assertSame('no-release', $headers['x-release-gate'] ?? null);
        }

        $this->expectException(RuntimeException::class);
        (new Pointer($this->layout))->switchTo('20261211T144000Z-cccccccccccc');
    }

    public function test_a_closed_gate_serves_the_sites_own_503_and_starts_nothing(): void
    {
        $this->serve();
        $php = new Php(PHP_BINARY);
        (new Pointer($this->layout))->switchTo(self::ONE);
        $gate = new Gate($this->layout, $php);

        $gate->close(self::ONE);
        [$status, $body] = $this->get();
        $this->assertSame(503, $status);
        $this->assertSame('the site\'s own 503', $body);

        // Without Laravel's rendered page the gate is still closed.
        unlink($this->layout->storage().'/framework/maintenance.php');
        [$status, $body, $headers] = $this->get();
        $this->assertSame(503, $status);
        $this->assertSame('closed', $headers['x-release-gate']);
        $this->assertSame('60', $headers['retry-after']);
        $this->assertStringNotContainsString(self::ONE, $body);

        file_put_contents($this->layout->storage().'/framework/maintenance.php', '<?php');
        $gate->open(self::ONE);
        $this->assertSame(200, $this->get()[0]);
    }

    public function test_draining_waits_for_requests_already_running_and_turns_new_ones_away(): void
    {
        $slow = '20261213T000000Z-cccccccccccc';
        $this->fakeRelease($slow, 'usleep(1_500_000);');
        (new Pointer($this->layout))->switchTo($slow);
        $this->serve();

        // A request in flight, then the gate closes behind it.
        $inFlight = stream_socket_client('tcp://127.0.0.1:'.$this->port);
        $this->assertIsResource($inFlight);
        fwrite($inFlight, "GET / HTTP/1.0\r\nHost: localhost\r\n\r\n");
        usleep(300_000);
        file_put_contents($this->layout->storage().'/framework/down', '{}');

        $began = microtime(true);
        $gate = new Gate($this->layout, new Php(PHP_BINARY));
        $gate->drain(10);
        $waited = microtime(true) - $began;

        $this->assertGreaterThan(0.8, $waited, 'The drain did not wait for the request in flight.');
        $this->assertStringContainsString('200', (string) fgets($inFlight));
        fclose($inFlight);

        // While drained, a new request is answered at once, not kept waiting.
        unlink($this->layout->storage().'/framework/down');
        $began = microtime(true);
        [$status, , $headers] = $this->get();
        $this->assertSame(503, $status);
        $this->assertSame('busy', $headers['x-release-gate']);
        $this->assertLessThan(1.0, microtime(true) - $began);
    }

    public function test_draining_gives_up_after_its_limit_and_needs_the_gate_closed_first(): void
    {
        try {
            (new Gate($this->layout, new Php(PHP_BINARY)))->drain(1);
            $this->fail('Drained with the gate open.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Close the gate', $error->getMessage());
        }

        file_put_contents($this->layout->storage().'/framework/down', '{}');
        $holder = fopen($this->layout->lock('gate'), 'c');
        $this->assertIsResource($holder);
        flock($holder, LOCK_SH);

        $this->expectExceptionMessage('the gate stays closed');
        (new Gate($this->layout, new Php(PHP_BINARY)))->drain(0.5);
    }

    public function test_prepare_copies_the_targets_settings_privately_and_builds_the_caches(): void
    {
        $activator = new Activator($this->layout, new Php(PHP_BINARY));
        $activator->prepare(self::ONE);

        $release = $this->layout->release(self::ONE);
        $this->assertSame("APP_KEY=base64:test\n", file_get_contents($release.'/.env'));
        $this->assertSame('600', decoct(fileperms($release.'/.env') & 0777));
        $this->assertFileExists($release.'/bootstrap/cache/config.php');
        $this->assertStringContainsString(self::ONE.' optimize --no-interaction', (string) file_get_contents($this->layout->storage().'/logs/artisan.log'));

        // A rollback copies the settings as they are now.
        file_put_contents($this->layout->env(), "APP_KEY=base64:rotated\n");
        $activator->prepare(self::ONE);
        $this->assertSame("APP_KEY=base64:rotated\n", file_get_contents($release.'/.env'));
    }

    public function test_a_failing_artisan_is_reported_with_its_output(): void
    {
        $this->expectExceptionMessage('artisan fail failed (exit 2)');
        (new Php(PHP_BINARY))->artisan($this->layout, self::ONE, ['fail']);
    }

    public function test_publishing_adds_hashed_assets_replaces_fixed_files_and_never_deletes(): void
    {
        $activator = new Activator($this->layout, new Php(PHP_BINARY));
        file_put_contents($this->layout->public.'/robots-kept.txt', 'not the release\'s');
        $front = (string) file_get_contents($this->layout->public.'/index.php');

        $this->assertSame(['added' => 3, 'replaced' => 0, 'unchanged' => 0], $activator->publish(self::ONE));
        $this->assertSame(['added' => 1, 'replaced' => 1, 'unchanged' => 1], $activator->publish(self::TWO));

        $assets = $this->layout->public.'/build/assets';
        $this->assertFileExists($assets.'/app-aaaa.js', 'The earlier release\'s assets stay for pages still open.');
        $this->assertFileExists($assets.'/app-bbbb.js');
        $this->assertSame('icon of '.self::TWO, file_get_contents($this->layout->public.'/favicon.ico'));
        $this->assertSame('644', decoct(fileperms($this->layout->public.'/favicon.ico') & 0777));
        $this->assertSame('755', decoct(fileperms($assets) & 0777));
        $this->assertFileExists($this->layout->public.'/robots-kept.txt');
        $this->assertSame($front, file_get_contents($this->layout->public.'/index.php'), 'The front controller is never replaced.');
        $this->assertFileDoesNotExist($this->layout->public.'/hot');

        // A hashed name with other contents is refused, not overwritten.
        file_put_contents($this->layout->release(self::TWO).'/public/build/assets/shared-1234.css', 'body{color:red}');
        $this->expectExceptionMessage('same name but other contents');
        $activator->publish(self::TWO);
    }

    public function test_the_targets_own_htaccess_lines_survive_every_deploy(): void
    {
        $activator = new Activator($this->layout, new Php(PHP_BINARY));
        $htaccess = $this->layout->public.'/.htaccess';
        $staging = "AuthType Basic\nSetEnvIf Request_URI \"^/payments/stripe/messages$\" open_hook\nRequire valid-user\n";

        foreach ([self::ONE, self::TWO] as $release) {
            file_put_contents($this->layout->release($release).'/public/.htaccess', "RewriteEngine On\n# rules of {$release}\n");
        }

        // First deploy: no file yet.
        $activator->publish(self::ONE);
        $this->assertSame(Activator::RULES_MARKER."\nRewriteEngine On\n# rules of ".self::ONE."\n", file_get_contents($htaccess));

        // The owner adds the staging password above the marker; deploys keep it.
        file_put_contents($htaccess, $staging.file_get_contents($htaccess));
        $activator->publish(self::TWO);
        $this->assertSame($staging.Activator::RULES_MARKER."\nRewriteEngine On\n# rules of ".self::TWO."\n", file_get_contents($htaccess));
        $this->assertSame('644', decoct(fileperms($htaccess) & 0777));

        // A file without the marker (hPanel's own, or an old one) is refused and left as it is.
        file_put_contents($htaccess, $staging);
        try {
            $activator->publish(self::ONE);
            $this->fail('Published over a .htaccess without the marker.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('no release marker', $error->getMessage());
        }

        $this->assertSame($staging, file_get_contents($htaccess));
    }

    public function test_the_cron_wrapper_runs_the_scheduler_and_the_queue_once_and_never_through_a_closed_gate(): void
    {
        $cron = $this->layout->root.'/cron.php';
        file_put_contents($cron, Templates::cron($this->layout, new Php(PHP_BINARY)));
        $log = $this->layout->storage().'/logs/artisan.log';
        $run = function () use ($cron): int {
            $process = proc_open([PHP_BINARY, $cron], [], $pipes);
            $this->assertIsResource($process);

            return proc_close($process);
        };

        $this->assertSame(1, $run(), 'No release yet.');
        (new Pointer($this->layout))->switchTo(self::TWO);

        $this->assertSame(0, $run());
        $this->assertSame([
            self::TWO.' schedule:run --no-interaction',
            self::TWO.' queue:work --stop-when-empty --max-time=50 --memory=512 --no-interaction',
        ], file($log, FILE_IGNORE_NEW_LINES));

        // Another run still going, a deploy draining, the gate closed: nothing runs.
        foreach (['cron' => LOCK_EX, 'gate' => LOCK_EX] as $lock => $mode) {
            $holder = fopen($this->layout->lock($lock), 'c');
            $this->assertIsResource($holder);
            flock($holder, $mode);
            $this->assertSame(0, $run());
            fclose($holder);
        }

        file_put_contents($this->layout->storage().'/framework/down', '{}');
        $this->assertSame(0, $run());
        $this->assertCount(2, (array) file($log, FILE_IGNORE_NEW_LINES));
    }

    public function test_templates_refuse_paths_that_are_not_plain(): void
    {
        $this->expectException(RuntimeException::class);
        Templates::frontController(new Layout("/home/u/apps/it's", '/home/u/public_html'));
    }
}
