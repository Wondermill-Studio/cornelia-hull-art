<?php

declare(strict_types=1);

namespace Release\Tests\Remote;

use PHPUnit\Framework\Attributes\DataProvider;
use Release\Backup\BackupSet;
use Release\Console\PlanCommand;
use Release\Host\Activator;
use Release\Operation\Lock;
use Release\Operation\Recovery;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Every operation end to end, as the CLI runs them, against a target on
 * this machine (TargetTestCase).
 */
final class OperationsTest extends TargetTestCase
{
    public function test_install_deploy_backup_and_rollback_end_to_end(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);

        $status = $this->client->call('status');
        $this->assertTrue($status['installed']);
        $this->assertSame($a->manifest->releaseName(), $status['current']);
        $this->assertSame('staging', $status['database']['marked_as']);
        $this->assertCount(2, $status['database']['applied']);
        $this->assertSame(Recovery::CLEAN, $status['recovery']['verdict']);
        $this->assertTrue($status['front_controller']);
        $this->assertSame($this->key->fingerprint(), $status['recovery_key']);
        $this->assertTrue(is_link($this->config->public.'/storage'));
        $this->assertSame('711', decoct(fileperms($this->config->root) & 0777));
        $this->assertSame('600', decoct(fileperms($this->config->root.'/shared/.env') & 0777));
        $this->assertFileExists($this->config->root.'/cron.php');
        $this->assertFileExists($this->config->public.'/build/assets/app-abc123.js');
        $this->assertStringContainsString(Activator::RULES_MARKER, (string) file_get_contents($this->config->public.'/.htaccess'));
        $this->assertStringStartsWith('# the owner\'s own line', (string) file_get_contents($this->config->public.'/.htaccess'));

        $b = $this->release('b', 1_797_100_000, ['2026_02_01_000000_add_captions.php' => "<?php // three\n"]);
        $answer = $this->deploy($b, $this->plan($a, $b));

        $this->assertTrue($answer['ok'], (string) ($answer['error'] ?? ''));
        $this->assertSame($b->manifest->releaseName(), $answer['to']);
        $this->assertIsArray($answer['backup'], 'A deploy that migrates backs up first.');
        $status = $this->client->call('status');
        $this->assertSame($b->manifest->releaseName(), $status['current']);
        $this->assertCount(3, $status['database']['applied']);
        $this->assertFalse($status['gate_closed']);
        $this->assertSame(Recovery::CLEAN, $status['recovery']['verdict']);

        $set = $this->config->root.'/shared/backups/'.$answer['backup']['id'];
        $this->assertSame([], BackupSet::verify($set, $this->key), 'The set decrypts with the owner\'s key.');
        $restored = BackupSet::restore($set, $this->key, $this->base.'/restored');
        $this->assertIsString($restored['dump']);
        $this->assertStringContainsString('SQLite format 3', (string) gzdecode((string) file_get_contents($restored['dump'])));
        $this->assertSame([], glob($this->config->root.'/incoming/backup-*'), 'No plaintext dump is left behind.');

        $back = $this->client->call('rollback', ['to' => $a->manifest->releaseName()]);
        $this->assertTrue($back['ok'], (string) ($back['error'] ?? ''));
        $this->assertSame($a->manifest->releaseName(), $this->client->call('status')['current']);

        $backup = $this->client->call('backup');
        $this->assertTrue($backup['ok'], (string) ($backup['error'] ?? ''));
        $this->assertFalse($this->client->call('status')['gate_closed']);
        $this->client->finish();
        $this->assertSame([], glob($this->config->root.'/incoming/helper-*'), 'The helper is removed afterwards.');
        $this->assertContains('  migrate…', $this->said, 'The operator is told each step as it happens.');
    }

    /** @return iterable<string, array{string}> */
    public static function stalePlans(): iterable
    {
        yield 'another target' => ['target'];
        yield 'another active release' => ['active'];
        yield 'other migrations' => ['migrations'];
        yield 'another archive' => ['sha256'];
        yield 'not deployable' => ['deployable'];
    }

    #[DataProvider('stalePlans')]
    public function test_a_target_not_as_the_plan_expects_is_refused_and_nothing_changes(string $change): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $b = $this->release('b', 1_797_100_000, ['2026_02_01_000000_add_captions.php' => "<?php // three\n"]);
        $plan = $this->plan($a, $b);

        match ($change) {
            'target' => $plan['target'] = 'production',
            'active' => $plan['expected']['active_release'] = '20260101T000000Z-cccccccccccc',
            'migrations' => $plan['expected']['applied_migrations'] = ['database/migrations/2026_01_01_000000_create_artworks_table.php'],
            'sha256' => $plan['to']['sha256'] = str_repeat('0', 64),
            'deployable' => $plan['deployable'] = false,
            default => $this->fail('No such change.'),
        };

        $answer = $this->deploy($b, $plan);

        $this->assertFalse($answer['ok']);
        $status = $this->client->call('status');
        $this->assertSame($a->manifest->releaseName(), $status['current']);
        $this->assertFalse($status['gate_closed']);
        $this->assertCount(2, $status['database']['applied']);
        $this->assertContains($status['recovery']['verdict'], [Recovery::CLEAN, Recovery::NOTHING_CHANGED]);
        $this->assertSame([], $status['backups']);
    }

    public function test_a_second_operation_while_one_runs_is_refused(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $held = Lock::acquire($this->config->root.'/shared/locks/deploy.lock', 'another deploy');

        $answer = $this->client->call('backup');

        $this->assertFalse($answer['ok']);
        $this->assertTrue($answer['refused']);
        $this->assertStringContainsString('another deploy', $answer['error']);
        $held->release();
    }

    public function test_a_migration_that_fails_part_way_leaves_writes_paused_for_the_owner(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $c = $this->release('c', 1_797_200_000, [
            '2026_02_01_000000_add_captions.php' => "<?php // three\n",
            '2026_02_02_000000_breaks.php' => "<?php // FAILS\n",
        ]);

        $answer = $this->deploy($c, $this->plan($a, $c));

        $this->assertFalse($answer['ok']);
        $status = $this->client->call('status');
        $this->assertTrue($status['gate_closed']);
        $this->assertSame($a->manifest->releaseName(), $status['current']);
        $this->assertCount(3, $status['database']['applied'], 'The first migration ran; the second failed.');
        $this->assertSame(Recovery::UNCERTAIN_DATABASE, $status['recovery']['verdict']);
        $this->assertCount(1, $status['backups'], 'The backup was taken before migrating.');

        mkdir($this->config->root.'/incoming/backup-20260101T000000Z-abcdef', 0700);
        file_put_contents($this->config->root.'/incoming/backup-20260101T000000Z-abcdef/database.sql.gz', 'a plaintext dump left by a crash');
        $this->assertSame(['incoming/backup-20260101T000000Z-abcdef'], $this->client->call('status')['leftovers']);

        $recovered = $this->client->call('recover', ['apply' => true]);
        $this->assertSame(Recovery::UNCERTAIN_DATABASE, $recovered['after']['verdict']);
        $this->assertSame([], glob($this->config->root.'/incoming/backup-*'), 'Recovery removes a crashed backup\'s plaintext dump.');
        $this->assertTrue($this->client->call('status')['gate_closed'], 'Recovery never reopens an uncertain database.');
        $this->assertFalse($this->deploy($c, $this->plan($a, $c))['ok'], 'Nothing runs until the owner has settled it.');
    }

    public function test_failed_checks_keep_the_gate_closed_until_they_pass(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $b = $this->release('b', 1_797_100_000);
        touch($this->config->root.'/shared/storage/framework/fail-checks');

        $answer = $this->deploy($b, $this->plan($a, $b));

        $this->assertFalse($answer['ok']);
        $status = $this->client->call('status');
        $this->assertTrue($status['gate_closed']);
        $this->assertSame($b->manifest->releaseName(), $status['current']);
        $this->assertSame(Recovery::RESUME_CHECKS, $status['recovery']['verdict']);

        $still = $this->client->call('recover', ['apply' => true]);
        $this->assertSame(Recovery::RESUME_CHECKS, $still['after']['verdict']);
        $this->assertTrue($this->client->call('status')['gate_closed']);

        unlink($this->config->root.'/shared/storage/framework/fail-checks');
        $recovered = $this->client->call('recover', ['apply' => true]);

        $this->assertSame(Recovery::CLEAN, $recovered['after']['verdict']);
        $this->assertFalse($this->client->call('status')['gate_closed']);
    }

    public function test_a_switch_whose_end_is_unknown_is_settled_by_the_pointer(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $b = $this->release('b', 1_797_100_000);
        touch($this->config->root.'/shared/storage/framework/fail-checks');
        $this->deploy($b, $this->plan($a, $b));
        unlink($this->config->root.'/shared/storage/framework/fail-checks');

        // Cut the journal back to "activate began": as if the process died during the switch.
        $journal = $this->config->root.'/shared/journal/operations.jsonl';
        $lines = file($journal, FILE_IGNORE_NEW_LINES) ?: [];
        $at = array_key_last(array_filter($lines, fn (string $line) => str_contains($line, '"step":"activate","state":"intent"')));
        file_put_contents($journal, implode("\n", array_slice($lines, 0, (int) $at + 1))."\n");
        $this->assertSame(Recovery::RECONCILE_ACTIVATION, $this->client->call('status')['recovery']['verdict']);

        $recovered = $this->client->call('recover', ['apply' => true]);

        $this->assertSame(Recovery::CLEAN, $recovered['after']['verdict'], json_encode($recovered) ?: '');
        $status = $this->client->call('status');
        $this->assertFalse($status['gate_closed']);
        $this->assertSame($b->manifest->releaseName(), $status['current']);
    }

    public function test_a_backup_that_fails_reopens_the_release_before_and_migrates_nothing(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $b = $this->release('b', 1_797_100_000, ['2026_02_01_000000_add_captions.php' => "<?php // three\n"]);
        unlink($this->config->root.'/shared/recovery.pub');

        $answer = $this->deploy($b, $this->plan($a, $b));

        $this->assertFalse($answer['ok']);
        $this->assertStringContainsString('recovery public key', $answer['error']);
        $status = $this->client->call('status');
        $this->assertFalse($status['gate_closed']);
        $this->assertSame($a->manifest->releaseName(), $status['current']);
        $this->assertCount(2, $status['database']['applied']);
        $this->assertSame(Recovery::CLEAN, $status['recovery']['verdict']);
    }

    public function test_going_back_over_a_migration_not_reviewed_as_compatible_is_refused(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $b = $this->release('b', 1_797_100_000, ['2026_02_01_000000_drop_titles.php' => "<?php // three\n"], compatible: false);
        $plan = $this->plan($a, $b);
        $this->assertTrue($plan['needs_acknowledgement']);

        $this->assertFalse($this->deploy($b, $plan)['ok'], 'Not without the owner\'s acknowledgement.');
        $this->assertTrue($this->deploy($b, $plan, acknowledged: true)['ok']);

        $back = $this->client->call('rollback', ['to' => $a->manifest->releaseName()]);

        $this->assertFalse($back['ok']);
        $this->assertStringContainsString('2026_02_01_000000_drop_titles', $back['error']);
        $this->assertSame($b->manifest->releaseName(), $this->client->call('status')['current']);
    }

    public function test_after_a_rollback_the_release_rolled_back_from_can_be_planned_and_deployed_again(): void
    {
        $a = $this->release('a', 1_797_000_000);
        $this->install($a);
        $b = $this->release('b', 1_797_100_000, ['2026_02_01_000000_add_captions.php' => "<?php // three\n"]);
        $this->assertTrue($this->deploy($b, $this->plan($a, $b))['ok']);
        $this->assertTrue($this->client->call('rollback', ['to' => $a->manifest->releaseName()])['ok']);

        $settings = $this->base.'/target.json';
        file_put_contents($settings, (string) json_encode(['name' => 'staging', 'root' => $this->config->root, 'public' => $this->config->public, 'php' => PHP_BINARY, 'transport' => 'local']));
        $planFile = $this->base.'/again.plan.json';
        $tester = new CommandTester(new PlanCommand(dirname(__DIR__, 4)));
        $exit = $tester->execute(['archive' => $b->archive, '--from-target' => $settings, '--out' => $planFile]);

        $this->assertSame(0, $exit, $tester->getDisplay());
        $plan = json_decode((string) file_get_contents($planFile), true);
        $this->assertIsArray($plan);
        $this->assertContains('database/migrations/2026_02_01_000000_add_captions.php', $plan['expected']['applied_migrations']);
        $this->assertSame($a->manifest->releaseName(), $plan['expected']['active_release']);

        $answer = $this->deploy($b, $plan);
        $this->assertTrue($answer['ok'], (string) ($answer['error'] ?? ''));
        $this->assertSame($b->manifest->releaseName(), $this->client->call('status')['current']);
    }

    public function test_installing_on_a_target_that_is_not_empty_is_refused(): void
    {
        $a = $this->release('a', 1_797_000_000);
        mkdir($this->config->root.'/releases', 0700, true);

        $answer = $this->install($a, expectSuccess: false);

        $this->assertFalse($answer['ok']);
        $this->assertStringContainsString('not empty', $answer['error']);
        $this->assertFileDoesNotExist($this->config->public.'/index.php');

        rmdir($this->config->root.'/releases');
        $database = new \PDO('sqlite:'.$this->base.'/db.sqlite');
        $database->exec('CREATE TABLE users (id INTEGER)');
        $answer = $this->install($a, expectSuccess: false);
        $this->assertStringContainsString('database is not empty', $answer['error']);
    }
}
