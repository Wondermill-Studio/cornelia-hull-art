<?php

declare(strict_types=1);

namespace Release\Tests\Remote;

use Release\Deploy\Client;
use Release\Deploy\TargetConfig;
use Release\Host\Activator;
use Release\Operation\Recovery;
use Release\Tests\Support;
use Release\Transport\Local;
use RuntimeException;

/**
 * What the staging installation was prepared against: the preflight, an
 * installation that refuses faulty settings before anything is migrated
 * or served and may then be run again, the website's own .htaccess lines,
 * settings changes, the owner's resolution of a closed verdict, and what
 * interrupted operations leave behind.
 */
final class PreparationTest extends TargetTestCase
{
    public function test_the_preflight_changes_nothing_and_says_what_would_stop_an_installation(): void
    {
        $a = $this->release('a', 1_797_000_000);
        file_put_contents($this->config->public.'/.htaccess', self::OWNER_RULES);
        $home = (string) getenv('HOME');
        $before = glob($home.'/.release-check.*') ?: [];

        $empty = $this->preflight();

        $this->assertTrue($empty['ready'], json_encode($empty['refusals']) ?: '');
        $this->assertDirectoryDoesNotExist($this->config->root, 'Nothing is made in the target\'s folders.');
        $this->assertSame($before, glob($home.'/.release-check.*') ?: [], 'The helper\'s own folder is removed.');
        $this->assertTrue($empty['facts']['database']['reachable']);
        $this->assertSame(0, $empty['facts']['database']['tables']);
        $this->assertSame('Basic', $empty['facts']['htaccess']['auth_type']);
        $this->assertArrayHasKey('path', $empty['facts']['dump_client']);
        $this->assertSame(PHP_VERSION, $empty['facts']['php']['version']);
        $this->assertContains('.htaccess', $empty['facts']['website_folder']['entries']);

        $this->install($a);
        $installed = $this->preflight();

        $this->assertFalse($installed['ready']);
        $refusals = implode("\n", $installed['refusals']);
        $this->assertStringContainsString('private folder is not empty', $refusals);
        $this->assertStringContainsString('already holds index.php', $refusals);
        $this->assertStringContainsString('database is not empty', $refusals);
    }

    public function test_staging_is_installed_on_its_own_website_folder_and_open_when_the_owner_left_it_without_a_password(): void
    {
        $a = $this->release('a', 1_797_000_000);
        file_put_contents($this->config->public.'/.htaccess', "# nothing of the owner's yet\n");

        $open = $this->preflight();
        $this->assertTrue($open['ready'], json_encode($open['refusals']) ?: '');
        $this->assertStringContainsString('no password protection', implode("\n", $open['findings']));

        $answer = $this->install($a, expectSuccess: false, extra: "APP_URL=https://www.corneliahull.com\n");
        $this->assertFalse($answer['ok']);
        $this->assertStringContainsString('belongs to staging.corneliahull.com, but APP_URL names www.corneliahull.com', $answer['error']);
        $this->assertFileDoesNotExist($this->config->public.'/index.php');
        $this->assertDirectoryDoesNotExist($this->config->root.'/releases');

        $this->install($a);
        $this->assertStringStartsWith("# nothing of the owner's yet\n", (string) file_get_contents($this->config->public.'/.htaccess'), 'The host\'s lines are kept above the release\'s.');
        $this->assertSame($a->manifest->releaseName(), $this->client->call('status')['current']);
    }

    public function test_a_faulty_setting_is_refused_before_anything_is_migrated_or_served_and_the_installation_runs_again(): void
    {
        $a = $this->release('a', 1_797_000_000);

        $answer = $this->install($a, expectSuccess: false, extra: "FAULTY=http://staging.corneliahull.com\n");

        $this->assertFalse($answer['ok']);
        $this->assertStringContainsString('nothing was migrated', $answer['error']);
        $this->assertStringContainsString('APP_URL must be', $answer['error']);
        $this->assertStringNotContainsString('settings table', $answer['error'], 'What an empty database explains is let through.');
        $tables = (new \PDO('sqlite:'.$this->base.'/db.sqlite'))->query("SELECT name FROM sqlite_master WHERE type = 'table'");
        $this->assertNotFalse($tables);
        $this->assertSame([], $tables->fetchAll(), 'Nothing was migrated.');
        $this->assertFileDoesNotExist($this->config->public.'/index.php');
        $this->assertFileDoesNotExist($this->config->root.'/current');
        $this->assertStringNotContainsString(Activator::RULES_MARKER, (string) file_get_contents($this->config->public.'/.htaccess'));
        $this->assertSame(Recovery::NOTHING_CHANGED, $this->client->call('status')['recovery']['verdict']);

        $this->install($a);

        $status = $this->client->call('status');
        $this->assertSame($a->manifest->releaseName(), $status['current']);
        $this->assertSame(Recovery::CLEAN, $status['recovery']['verdict']);
        $this->assertSame([], $status['leftovers']);
        $this->assertSame([$a->manifest->releaseName()], $status['releases']);
    }

    public function test_a_fault_found_once_migrated_leaves_the_website_as_the_host_made_it(): void
    {
        $a = $this->release('a', 1_797_000_000);

        $answer = $this->install($a, expectSuccess: false, extra: "FAULT_ONCE_MIGRATED=1\n");

        $this->assertFalse($answer['ok']);
        $this->assertStringContainsString('contact email', $answer['error']);
        $this->assertFileDoesNotExist($this->config->public.'/index.php');
        $this->assertFileDoesNotExist($this->config->public.'/storage');
        $this->assertFileDoesNotExist($this->config->root.'/current');
        $this->assertSame(self::OWNER_RULES, file_get_contents($this->config->public.'/.htaccess'));
        $this->assertSame(Recovery::RESUME_ACTIVATION, $this->client->call('status')['recovery']['verdict']);

        $again = $this->install($a, expectSuccess: false);
        $this->assertStringContainsString('reset by hand', $again['error']);
    }

    public function test_target_files_are_refused_when_the_folders_nest_or_the_name_differs(): void
    {
        $tool = Support::tempDir();
        mkdir($tool.'/targets');
        $write = fn (string $name, array $data) => file_put_contents($tool.'/targets/'.$name.'.json', (string) json_encode($data + ['name' => 'staging', 'php' => '/usr/bin/php', 'transport' => 'local']));

        $write('staging', ['root' => '/home/u/domains/staging.corneliahull.com/public_html/app', 'public' => '/home/u/domains/staging.corneliahull.com/public_html']);
        $this->assertRefused(fn () => TargetConfig::resolve('staging', $tool), 'one inside the other');

        $write('staging', ['root' => '/home/u/apps/staging', 'public' => '/home/u/apps/staging/public']);
        $this->assertRefused(fn () => TargetConfig::resolve('staging', $tool), 'one inside the other');

        $write('staging', ['root' => '/home/u/apps/../staging', 'public' => '/home/u/domains/staging.corneliahull.com/public_html']);
        $this->assertRefused(fn () => TargetConfig::resolve('staging', $tool), 'plain absolute paths');

        $write('production', ['root' => '/home/u/apps/staging', 'public' => '/home/u/domains/staging.corneliahull.com/public_html']);
        $this->assertRefused(fn () => TargetConfig::resolve('production', $tool), 'must agree');

        $write('staging', ['root' => '/home/u/apps/staging', 'public' => '/home/u/domains/staging.corneliahull.com/public_html']);
        $this->assertSame('staging', TargetConfig::resolve('staging', $tool)->name);

        $nested = new TargetConfig('staging', $this->config->public.'/app', $this->config->public, PHP_BINARY, 'local', null, 'test');
        $answer = (new Client($nested, new Local, dirname(__DIR__, 2), fn () => null))->call('status');
        $this->assertFalse($answer['ok']);
        $this->assertStringContainsString('one inside the other', $answer['error'], 'The helper refuses too.');
    }

    public function test_lines_below_the_release_marker_stop_a_deploy_and_a_rollback_until_moved_above_it(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $b = $this->release('b', 1_797_100_000);
        $this->assertTrue($this->deploy($b, $this->plan($a, $b))['ok']);
        $htaccess = $this->config->public.'/.htaccess';
        $this->assertStringStartsWith(self::OWNER_RULES, (string) file_get_contents($htaccess), 'Kept across a deploy.');
        $this->assertTrue($this->client->call('rollback', ['to' => $a->manifest->releaseName()])['ok']);
        $this->assertStringStartsWith(self::OWNER_RULES, (string) file_get_contents($htaccess), 'Kept across a rollback.');

        file_put_contents($htaccess, "\n# hPanel, later\nAuthName \"Staging again\"\n", FILE_APPEND);
        $kept = (string) file_get_contents($htaccess);

        $answer = $this->deploy($b, $this->plan($a, $b));
        $this->assertFalse($answer['ok']);
        $this->assertStringContainsString('below the release marker', $answer['error']);
        $this->assertSame($kept, file_get_contents($htaccess), 'Nothing was changed.');
        $this->assertFalse($this->client->call('status')['gate_closed']);

        $back = $this->client->call('rollback', ['to' => $b->manifest->releaseName()]);
        $this->assertFalse($back['ok']);
        $this->assertStringContainsString('below the release marker', $back['error']);

        [$own, $below] = explode(Activator::RULES_MARKER, $kept, 2);
        $rules = substr($below, 1, (int) strpos($below, "\n# hPanel, later") - 1);
        file_put_contents($htaccess, $own."AuthName \"Staging again\"\n".Activator::RULES_MARKER."\n".$rules);

        $this->assertTrue($this->deploy($b, $this->plan($a, $b))['ok']);
        $this->assertStringContainsString('AuthName "Staging again"', (string) file_get_contents($htaccess));
    }

    public function test_settings_are_changed_with_writes_paused_and_put_back_when_they_fail(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $release = $this->config->root.'/releases/'.$a->manifest->releaseName();

        $changed = $this->changeSettings($this->settings("STRIPE_MODE=test\n"));
        $this->assertTrue($changed['ok'], (string) ($changed['error'] ?? ''));
        $this->assertSame(['STRIPE_MODE'], $changed['changed']);
        $this->assertStringContainsString('STRIPE_MODE=test', (string) file_get_contents($this->config->root.'/shared/.env'));
        $this->assertStringContainsString('STRIPE_MODE=test', (string) file_get_contents($release.'/.env'));
        $this->assertStringNotContainsString('STRIPE_MODE', (string) file_get_contents($this->config->root.'/shared/.env.previous'));
        $this->assertSame('600', decoct(fileperms($this->config->root.'/shared/.env.previous') & 0777));
        $this->assertStringNotContainsString('test', (string) json_encode($changed), 'No value is told.');

        $before = (string) file_get_contents($this->config->root.'/shared/.env');
        $key = $this->changeSettings(str_replace('APP_KEY=base64:dGVzdA==', 'APP_KEY=base64:b3RoZXI=', $this->settings()));
        $this->assertFalse($key['ok']);
        $this->assertStringContainsString('another APP_KEY', $key['error']);
        $this->assertStringNotContainsString('b3RoZXI', $key['error']);
        $this->assertSame($before, file_get_contents($this->config->root.'/shared/.env'));

        $failing = $this->changeSettings($this->settings("STRIPE_MODE=test\nFAULTY=http://wrong\n"));
        $this->assertFalse($failing['ok']);
        $this->assertStringContainsString('previous settings are back', $failing['error']);
        $this->assertSame($before, file_get_contents($this->config->root.'/shared/.env'));
        $this->assertStringNotContainsString('FAULTY', (string) file_get_contents($release.'/.env'));
        $status = $this->client->call('status');
        $this->assertFalse($status['gate_closed']);
        $this->assertSame(Recovery::CLEAN, $status['recovery']['verdict']);
        $this->assertSame([], glob($this->config->root.'/incoming/settings-*'), 'No copy of the settings is left in incoming/.');
    }

    public function test_the_owner_resolves_an_uncertain_database_by_saying_which_release_it_is_fit_for(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $c = $this->release('c', 1_797_200_000, [
            '2026_02_01_000000_add_captions.php' => "<?php // three\n",
            '2026_02_02_000000_breaks.php' => "<?php // FAILS\n",
        ]);
        $this->assertFalse($this->deploy($c, $this->plan($a, $c))['ok']);
        $this->assertSame(Recovery::UNCERTAIN_DATABASE, $this->client->call('status')['recovery']['verdict']);

        $wrong = $this->client->call('resolve', ['verdict' => Recovery::RESUME_ACTIVATION, 'serve' => $a->manifest->releaseName()]);
        $this->assertFalse($wrong['ok']);
        $this->assertStringContainsString('not resume-activation', $wrong['error']);

        $resolved = $this->client->call('resolve', ['verdict' => Recovery::UNCERTAIN_DATABASE, 'serve' => $a->manifest->releaseName()]);

        $this->assertTrue($resolved['ok'], (string) ($resolved['error'] ?? ''));
        $this->assertStringContainsString('asserts that its database is fit for release '.$a->manifest->releaseName(), $resolved['asserted']);
        $this->assertStringContainsString('2026_02_01_000000_add_captions', $resolved['asserted'], 'It says plainly what the database holds beyond that release.');
        $status = $this->client->call('status');
        $this->assertFalse($status['gate_closed']);
        $this->assertSame(Recovery::CLEAN, $status['recovery']['verdict']);
        $this->assertStringContainsString('"asserted"', (string) file_get_contents($this->config->root.'/shared/journal/operations.jsonl'));
    }

    public function test_a_journal_that_cannot_be_read_is_kept_aside_when_the_owner_resolves_it(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        file_put_contents($this->config->root.'/shared/journal/operations.jsonl', '{"cut short', FILE_APPEND);
        $this->assertSame(Recovery::UNKNOWN, $this->client->call('status')['recovery']['verdict']);

        $resolved = $this->client->call('resolve', ['verdict' => Recovery::UNKNOWN, 'serve' => $a->manifest->releaseName()]);

        $this->assertTrue($resolved['ok'], (string) ($resolved['error'] ?? ''));
        $this->assertIsString($resolved['journal_kept']);
        $this->assertFileExists($this->config->root.'/shared/journal/'.$resolved['journal_kept']);
        $this->assertSame(Recovery::CLEAN, $this->client->call('status')['recovery']['verdict']);
    }

    public function test_a_release_whose_checks_keep_failing_is_rolled_back_with_the_gate_still_closed(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $b = $this->release('b', 1_797_100_000);
        touch($this->config->root.'/shared/storage/framework/fail-checks-'.$b->manifest->releaseName());
        $this->assertFalse($this->deploy($b, $this->plan($a, $b))['ok']);
        $this->assertSame(Recovery::RESUME_CHECKS, $this->client->call('status')['recovery']['verdict']);

        $back = $this->client->call('rollback', ['to' => $a->manifest->releaseName()]);

        $this->assertTrue($back['ok'], (string) ($back['error'] ?? ''));
        $status = $this->client->call('status');
        $this->assertSame($a->manifest->releaseName(), $status['current']);
        $this->assertFalse($status['gate_closed']);
        $this->assertSame(Recovery::CLEAN, $status['recovery']['verdict']);
    }

    public function test_going_back_past_more_than_one_deploy_that_migrated_is_refused(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $b = $this->release('b', 1_797_100_000, ['2026_02_01_000000_add_captions.php' => "<?php // three\n"]);
        $this->assertTrue($this->deploy($b, $this->plan($a, $b))['ok']);
        $c = $this->release('c', 1_797_200_000, ['2026_02_01_000000_add_captions.php' => "<?php // three\n", '2026_03_01_000000_add_notes.php' => "<?php // four\n"]);
        $this->assertTrue($this->deploy($c, $this->plan($b, $c))['ok']);

        $far = $this->client->call('rollback', ['to' => $a->manifest->releaseName()]);
        $this->assertFalse($far['ok']);
        $this->assertStringContainsString('compatible with a later release', $far['error']);
        $this->assertStringContainsString('2026_03_01_000000_add_notes', $far['error']);

        $this->assertTrue($this->client->call('rollback', ['to' => $b->manifest->releaseName()])['ok']);
        $next = $this->client->call('rollback', ['to' => $a->manifest->releaseName()]);
        $this->assertFalse($next['ok'], 'The migration C added was reviewed against B, not A.');
    }

    public function test_redeploying_the_active_release_is_refused(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $b = $this->release('b', 1_797_100_000);
        $plan = $this->plan($a, $b);
        $this->assertTrue($this->deploy($b, $plan)['ok']);

        $plan['expected']['active_release'] = $b->manifest->releaseName();
        $again = $this->deploy($b, $plan);

        $this->assertFalse($again['ok']);
        $this->assertStringContainsString('already the active release', $again['error']);
    }

    public function test_what_interrupted_operations_left_is_reported_and_removed_under_the_lock(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $root = $this->config->root;
        mkdir($root.'/releases/.partial-'.$a->manifest->releaseName().'-0badf00d', 0700);
        file_put_contents($root.'/releases/.partial-'.$a->manifest->releaseName().'-0badf00d/artisan', '<?php');
        file_put_contents($root.'/incoming/settings-0123456789ab.env', "APP_KEY=secret\n");
        file_put_contents($root.'/incoming/release.tar.gz.partial', 'cut short');
        mkdir($root.'/shared/backups/.partial-20260101T000000Z-abcdef', 0700);

        $status = $this->client->call('status');

        $this->assertSame([
            'incoming/release.tar.gz.partial',
            'incoming/settings-0123456789ab.env',
            'releases/.partial-'.$a->manifest->releaseName().'-0badf00d',
            'shared/backups/.partial-20260101T000000Z-abcdef',
        ], $status['leftovers']);
        $this->assertSame(['20260101T000000Z-abcdef'], $status['unfinished_backups']);
        $this->assertNotContains('.partial-20260101T000000Z-abcdef', $status['backups']);

        $this->assertTrue($this->client->call('backup')['ok']);

        $status = $this->client->call('status');
        $this->assertSame([], $status['leftovers']);
        $this->assertCount(1, $status['backups']);
        $this->assertSame([], $status['unfinished_backups']);
    }

    public function test_backup_and_rollback_refuse_a_target_with_another_targets_settings(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $b = $this->release('b', 1_797_100_000);
        $this->assertTrue($this->deploy($b, $this->plan($a, $b))['ok']);
        $env = $this->config->root.'/shared/.env';
        file_put_contents($env, str_replace('SITE_TARGET=staging', 'SITE_TARGET=production', (string) file_get_contents($env)));

        foreach ([$this->client->call('backup'), $this->client->call('rollback', ['to' => $a->manifest->releaseName()])] as $answer) {
            $this->assertFalse($answer['ok']);
            $this->assertStringContainsString('SITE_TARGET=\'production\'', $answer['error']);
        }

        $this->assertSame($b->manifest->releaseName(), $this->client->call('status')['current']);
    }

    // ---- helpers ----

    /** @return array<string, mixed> */
    private function preflight(): array
    {
        $env = $this->base.'/preflight.env';
        file_put_contents($env, $this->settings());
        $client = new Client($this->config, new Local, dirname(__DIR__, 2), fn () => null);
        $client->outsideTheTarget();

        try {
            $answer = $client->call('preflight', ['settings_on_stdin' => true, 'extensions' => ['ext-json']], 60, $env);
        } finally {
            $client->finish();
        }

        $this->assertTrue($answer['ok'], (string) ($answer['error'] ?? ''));

        return $answer;
    }

    /** @return array<string, mixed> */
    private function changeSettings(string $contents): array
    {
        $env = $this->base.'/new.env';
        file_put_contents($env, $contents);
        $name = $this->client->send($env, 'settings-'.bin2hex(random_bytes(6)).'.env');
        $answer = $this->client->call('settings', ['env' => $name]);
        $this->client->call('discard', ['name' => $name]);

        return $answer;
    }

    private function assertRefused(callable $call, string $words): void
    {
        try {
            $call();
        } catch (RuntimeException $error) {
            $this->assertStringContainsString($words, $error->getMessage());

            return;
        }

        $this->fail('Not refused: '.$words);
    }
}
