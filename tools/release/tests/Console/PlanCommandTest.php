<?php

declare(strict_types=1);

namespace Release\Tests\Console;

use PHPUnit\Framework\TestCase;
use Release\Console\Application;
use Release\Tests\Artifact\PackagerTest;
use Release\Tests\Support;
use Symfony\Component\Console\Tester\CommandTester;

final class PlanCommandTest extends TestCase
{
    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    /** @return array{string, string} the current and next archives */
    private function releases(?bool $reviewedCompatible): array
    {
        $current = PackagerTest::package(Support::releaseTree());

        $root = Support::releaseTree();
        $added = 'database/migrations/2026_01_03_000000_add_frames_table.php';
        file_put_contents($root.'/'.$added, "<?php // three\n");

        if ($reviewedCompatible !== null) {
            file_put_contents($root.'/database/migration-reviews.json', (string) json_encode(['version' => 1, 'reviews' => [
                $added => ['sha256' => hash('sha256', "<?php // three\n"), 'previous_release_compatible' => $reviewedCompatible, 'note' => 'A new table; nothing reads it yet.'],
            ]]));
        }

        return [$current->archive, PackagerTest::package($root)->archive];
    }

    private function plan(string $current, string $next, string $out): CommandTester
    {
        $tester = new CommandTester((new Application('/nowhere'))->find('plan'));
        $tester->execute(['archive' => $next, '--target' => 'staging', '--from' => $current, '--out' => $out]);

        return $tester;
    }

    public function test_a_reviewed_compatible_migration_plans_and_records_it(): void
    {
        [$current, $next] = $this->releases(true);
        $out = Support::tempDir().'/plan.json';
        $tester = $this->plan($current, $next, $out);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('rollback class  compatible', $tester->getDisplay());
        $plan = json_decode((string) file_get_contents($out), true);
        $this->assertTrue($plan['needs_backup']);
        $this->assertCount(2, $plan['expected']['applied_migrations']);
    }

    public function test_an_unreviewed_migration_is_not_deployable(): void
    {
        [$current, $next] = $this->releases(null);
        $tester = $this->plan($current, $next, Support::tempDir().'/plan.json');

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('is not reviewed', $tester->getDisplay());
        $this->assertStringContainsString('Not deployable', $tester->getDisplay());
    }

    public function test_the_current_release_may_be_given_by_its_manifest(): void
    {
        [$current, $next] = $this->releases(false);
        $manifest = substr($current, 0, -strlen('.tar.gz')).'.manifest.json';
        $tester = $this->plan($manifest, $next, Support::tempDir().'/plan.json');

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('owner\'s acknowledgement', $tester->getDisplay());
    }

    public function test_a_release_that_fails_inspection_is_not_planned(): void
    {
        [$current, $next] = $this->releases(true);
        $tester = new CommandTester((new Application('/nowhere'))->find('plan'));
        $tester->execute(['archive' => $next, '--target' => 'staging', '--from' => $current, '--sha256' => str_repeat('0', 64), '--out' => Support::tempDir().'/p.json']);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('does not pass inspection', $tester->getDisplay());
    }
}
