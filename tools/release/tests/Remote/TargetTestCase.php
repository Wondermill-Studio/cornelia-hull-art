<?php

declare(strict_types=1);

namespace Release\Tests\Remote;

use PHPUnit\Framework\TestCase;
use Release\Artifact\Packager;
use Release\Artifact\Release;
use Release\Backup\RecoveryKey;
use Release\Deploy\Client;
use Release\Deploy\TargetConfig;
use Release\Plan\MigrationReviews;
use Release\Plan\Planner;
use Release\Tests\Support;
use Release\Transport\Local;

/**
 * A target on this machine for the operations, run as the CLI runs them:
 * the helper built, sent and run with its digest through a transport.
 * The releases are tiny, real archives whose artisan stands in for
 * Laravel's with an SQLite database.
 */
abstract class TargetTestCase extends TestCase
{
    protected string $base;

    protected TargetConfig $config;

    protected Client $client;

    protected RecoveryKey $key;

    /** @var list<string> what the operations told the operator */
    protected array $said = [];

    protected function setUp(): void
    {
        $this->base = Support::tempDir();
        mkdir($this->base.'/domains/staging.corneliahull.com/public_html', 0755, true);
        $this->config = new TargetConfig('staging', $this->base.'/apps/staging', $this->base.'/domains/staging.corneliahull.com/public_html', PHP_BINARY, 'local', null, 'test');
        $this->client = new Client($this->config, new Local, dirname(__DIR__, 2), function (string $line) {
            $this->said[] = $line;
        });
        $this->key = RecoveryKey::generate();
    }

    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    // ---- helpers ----

    /** The owner's own lines, as hPanel's password protection writes them. */
    protected const string OWNER_RULES = "# the owner's own line\nAuthType Basic\nAuthName \"Staging\"\nAuthUserFile /home/u/.htpasswds/staging/passwd\nRequire valid-user\n";

    protected function settings(string $extra = ''): string
    {
        return "APP_KEY=base64:dGVzdA==\nSITE_TARGET=staging\nAPP_URL=https://staging.corneliahull.com\nDB_CONNECTION=sqlite\nDB_DATABASE=\"".$this->base."/db.sqlite\"\n".$extra;
    }

    /** @return array<string, mixed> */
    protected function install(Release $release, bool $expectSuccess = true, string $extra = ''): array
    {
        if (! is_file($this->config->public.'/.htaccess')) {
            file_put_contents($this->config->public.'/.htaccess', self::OWNER_RULES);
        }

        $env = $this->base.'/settings.env';
        file_put_contents($env, $this->settings($extra));
        $archive = $this->client->send($release->archive, basename($release->archive));
        $settings = $this->client->send($env, 'settings-'.bin2hex(random_bytes(4)).'.env');
        $answer = $this->client->call('install', ['archive' => $archive, 'sha256' => $release->sha256, 'env' => $settings, 'recovery_public_key' => $this->key->publicBase64()]);

        if ($expectSuccess) {
            $this->assertTrue($answer['ok'], (string) ($answer['error'] ?? ''));
        }

        return $answer;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    protected function deploy(Release $release, array $plan, bool $acknowledged = false): array
    {
        $archive = $this->client->send($release->archive, basename($release->archive));

        return $this->client->call('deploy', ['plan' => $plan, 'archive' => $archive, 'acknowledged' => $acknowledged]);
    }

    /** @return array<string, mixed> */
    protected function plan(Release $from, Release $to): array
    {
        $carried = $this->reviewsOf[$to->manifest->releaseName()] ?? [];
        $reviewed = [];

        foreach ($to->manifest->migrations as $migration) {
            if (isset($carried[$migration['path']])) {
                $reviewed[$migration['path']] = ['sha256' => $migration['sha256'], 'previous_release_compatible' => $carried[$migration['path']], 'note' => ''];
            }
        }

        $reviews = new MigrationReviews($reviewed);

        $plan = json_decode((new Planner)->plan('staging', $from->manifest, $to->manifest, $to->sha256, $reviews)->toJson(), true);
        $this->assertIsArray($plan);

        return $plan;
    }

    /** @var array<string, array<string, bool>> */
    protected array $reviewsOf = [];

    /** @param array<string, string> $migrations added to the two every release has */
    protected function release(string $letter, int $time, array $migrations = [], bool $compatible = true): Release
    {
        $root = Support::releaseTree();
        file_put_contents($root.'/artisan', self::ARTISAN);
        $files = [];

        foreach ($migrations as $name => $code) {
            $files['database/migrations/'.$name] = $code;
            $this->reviewsOf['pending']['database/migrations/'.$name] = $compatible;
        }

        if ($files !== []) {
            $reviews = [];

            foreach ($files as $path => $code) {
                $reviews[$path] = ['sha256' => hash('sha256', $code), 'previous_release_compatible' => $compatible, 'note' => 'test'];
            }

            $files[MigrationReviews::FILE] = (string) json_encode(['version' => 1, 'reviews' => $reviews]);
        }

        Support::tree($root, $files);
        $release = (new Packager)->package($root, Support::tempDir(), str_repeat($letter, 64), $time, ['tool' => 'test'], ['php' => '^8.4', 'extensions' => ['ext-json']], []);
        $this->reviewsOf[$release->manifest->releaseName()] = $this->reviewsOf['pending'] ?? [];
        unset($this->reviewsOf['pending']);

        return $release;
    }

    /**
     * Laravel's artisan as far as the operations use it, over SQLite: the
     * maintenance files, optimize, migrate (a migration whose file says
     * FAILS fails, after those before it ran), the target's mark, and its
     * check (failing while storage/framework/fail-checks exists).
     */
    private const string ARTISAN = <<<'PHP'
        <?php
        $env = [];
        foreach (file(__DIR__.'/.env', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^([A-Z_]+)=(.*)$/', $line, $m)) { $env[$m[1]] = trim($m[2], '"'); }
        }
        $storage = getenv('LARAVEL_STORAGE_PATH');
        $db = fn () => new PDO('sqlite:'.$env['DB_DATABASE'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        switch ($argv[1]) {
            case 'down':
                file_put_contents($storage.'/framework/down', '{}');
                file_put_contents($storage.'/framework/maintenance.php', '<?php http_response_code(503); exit;');
                break;
            case 'up':
                @unlink($storage.'/framework/down');
                @unlink($storage.'/framework/maintenance.php');
                break;
            case 'optimize':
                if (decoct(fileperms(__DIR__.'/.env') & 0777) !== '600') { exit(3); }
                file_put_contents(__DIR__.'/bootstrap/cache/config.php', '<?php return [];');
                break;
            case 'migrate':
                $pdo = $db();
                $pdo->exec('CREATE TABLE IF NOT EXISTS migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, migration TEXT, batch INTEGER)');
                $pdo->exec('CREATE TABLE IF NOT EXISTS settings ("key" TEXT PRIMARY KEY, value TEXT)');
                $done = $pdo->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
                $files = glob(__DIR__.'/database/migrations/*.php');
                sort($files);
                foreach ($files as $file) {
                    $name = basename($file, '.php');
                    if (in_array($name, $done, true)) { continue; }
                    if (str_contains(file_get_contents($file), 'FAILS')) { fwrite(STDERR, "Migration $name failed\n"); exit(1); }
                    $pdo->prepare('INSERT INTO migrations (migration, batch) VALUES (?, 1)')->execute([$name]);
                }
                break;
            case 'site:mark-target':
                $db()->prepare('INSERT OR IGNORE INTO settings ("key", value) VALUES (?, ?)')->execute(['deployment.target', json_encode($env['SITE_TARGET'])]);
                break;
            case 'site:check-target':
                $faults = [];
                if (is_file($storage.'/framework/fail-checks') || is_file($storage.'/framework/fail-checks-'.basename(__DIR__))) { $faults[] = 'check failed'; }
                if (($env['FAULTY'] ?? '') !== '') { $faults[] = 'APP_URL must be https://staging.corneliahull.com on staging; it is '.$env['FAULTY'].'.'; }
                try {
                    $mark = $db()->query("SELECT value FROM settings WHERE \"key\" = 'deployment.target'")->fetchColumn();
                    if (json_decode((string) $mark) !== $env['SITE_TARGET']) { $faults[] = 'Database: not marked.'; }
                    if (($env['FAULT_ONCE_MIGRATED'] ?? '') !== '') { $faults[] = 'Mail: the contact email is not set.'; }
                } catch (Throwable) {
                    $faults[] = 'Mail: Site settings could not be read (is the database reachable?), so the contact email was not checked.';
                    $faults[] = 'Database: it cannot be read, or it has no settings table yet.';
                }
                if (in_array('--json', $argv, true)) { echo "Some line before\n", json_encode(['target' => $env['SITE_TARGET'], 'passed' => $faults === [], 'faults' => $faults], JSON_PRETTY_PRINT), "\n"; }
                else { fwrite(STDERR, implode("\n", $faults)."\n"); }
                exit($faults === [] ? 0 : 1);
        }
        PHP;
}
