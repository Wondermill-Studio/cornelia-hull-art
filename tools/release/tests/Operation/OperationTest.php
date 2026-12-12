<?php

declare(strict_types=1);

namespace Release\Tests\Operation;

use PHPUnit\Framework\TestCase;
use Release\Operation\Journal;
use Release\Operation\Lock;
use Release\Operation\LockHeld;
use Release\Operation\Recovery;
use Release\Tests\Support;
use RuntimeException;

final class OperationTest extends TestCase
{
    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    public function test_one_operation_holds_the_lock_and_others_are_told_who(): void
    {
        $file = Support::tempDir().'/deploy.lock';
        $lock = Lock::acquire($file, 'deploy 20261212T055441Z-5d4f374bb760');

        try {
            Lock::acquire($file, 'rollback');
            $this->fail('A second operation took the lock.');
        } catch (LockHeld $held) {
            $this->assertStringContainsString('deploy 20261212T055441Z-5d4f374bb760', $held->holder);
        }

        $lock->release();
        Lock::acquire($file, 'rollback')->release();
        $this->addToAssertionCount(1);
    }

    public function test_the_lock_is_held_against_another_process_and_freed_when_it_ends(): void
    {
        $file = Support::tempDir().'/deploy.lock';
        $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
        $code = sprintf('require %s; $l = Release\Operation\Lock::acquire(%s, "child"); echo "held\n"; fflush(STDOUT); sleep(30);', var_export($autoload, true), var_export($file, true));
        $child = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($child);
        $this->assertSame("held\n", fgets($pipes[1]));

        try {
            Lock::acquire($file, 'parent');
            $this->fail('The lock was taken while another process held it.');
        } catch (LockHeld $held) {
            $this->assertStringContainsString('child', $held->holder);
        }

        proc_terminate($child, 9);
        proc_close($child);

        Lock::acquire($file, 'parent')->release();
    }

    public function test_the_journal_reads_back_and_notices_a_torn_last_record(): void
    {
        $file = Support::tempDir().'/journal.jsonl';
        $journal = new Journal($file);
        $journal->record('deploy-1', 'prepare', Journal::INTENT, ['release' => 'r2']);
        $journal->record('deploy-1', 'prepare', Journal::DONE);

        $read = $journal->read();
        $this->assertFalse($read['torn']);
        $this->assertCount(2, $read['records']);
        $this->assertSame('r2', $read['records'][0]['data']['release']);

        file_put_contents($file, '{"at":"2026-12-12T00:00:00Z","operation":"deploy-1","step":"migr', FILE_APPEND);
        $this->assertTrue($journal->read()['torn']);

        file_put_contents($file, "not json\n".file_get_contents($file));
        $this->expectException(RuntimeException::class);
        $journal->read();
    }

    /** @param list<array{string, string}> $steps */
    private function assess(array $steps, bool $torn = false): string
    {
        $records = array_map(fn (array $s) => ['at' => '', 'operation' => 'deploy-2', 'step' => $s[0], 'state' => $s[1], 'data' => []], $steps);

        return (new Recovery)->assess(['records' => $records, 'torn' => $torn])['verdict'];
    }

    public function test_recovery_fails_closed_at_every_step(): void
    {
        $d = Journal::DONE;
        $i = Journal::INTENT;
        $f = Journal::FAILED;
        $through = fn (string $last) => array_merge(...array_map(fn ($step) => [[$step, $i], [$step, $d]], array_slice(Recovery::STEPS, 0, array_search($last, Recovery::STEPS, true) + 1)));

        $this->assertSame(Recovery::CLEAN, $this->assess([]));
        $this->assertSame(Recovery::NOTHING_CHANGED, $this->assess([['prepare', $i]]));
        $this->assertSame(Recovery::NOTHING_CHANGED, $this->assess($through('prepare')));
        $this->assertSame(Recovery::SAFE_TO_REOPEN, $this->assess([...$through('prepare'), ['gate', $i]]));
        $this->assertSame(Recovery::SAFE_TO_REOPEN, $this->assess([...$through('gate'), ['backup', $i]]));
        $this->assertSame(Recovery::SAFE_TO_REOPEN, $this->assess([...$through('gate'), ['backup', $i], ['backup', $f]]));
        $this->assertSame(Recovery::UNCERTAIN_DATABASE, $this->assess([...$through('backup'), ['migrate', $i]]));
        $this->assertSame(Recovery::UNCERTAIN_DATABASE, $this->assess([...$through('backup'), ['migrate', $i], ['migrate', $f]]));
        $this->assertSame(Recovery::RESUME_ACTIVATION, $this->assess($through('migrate')));
        $this->assertSame(Recovery::RECONCILE_ACTIVATION, $this->assess([...$through('migrate'), ['activate', $i]]));
        $this->assertSame(Recovery::RESUME_CHECKS, $this->assess($through('activate')));
        $this->assertSame(Recovery::RESUME_CHECKS, $this->assess([...$through('activate'), ['check', $i], ['check', $f]]));
        $this->assertSame(Recovery::CLEAN, $this->assess($through('reopen')));

        // A deploy with nothing to migrate skips the backup and migration.
        $this->assertSame(Recovery::RECONCILE_ACTIVATION, $this->assess([...$through('gate'), ['activate', $i]]));

        // Not knowing is never taken for nothing having happened.
        $this->assertSame(Recovery::UNKNOWN, $this->assess($through('reopen'), torn: true));
        $this->assertSame(Recovery::UNKNOWN, $this->assess([['prepare', $i], ['tidy', $d]]));
    }

    public function test_only_the_last_operation_is_judged(): void
    {
        $records = [
            ['at' => '', 'operation' => 'deploy-1', 'step' => 'migrate', 'state' => Journal::INTENT, 'data' => []],
            ['at' => '', 'operation' => 'deploy-2', 'step' => 'reopen', 'state' => Journal::DONE, 'data' => []],
        ];

        $this->assertSame(Recovery::CLEAN, (new Recovery)->assess(['records' => $records, 'torn' => false])['verdict']);
    }
}
