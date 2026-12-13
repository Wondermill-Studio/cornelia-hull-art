<?php

declare(strict_types=1);

namespace Release\Tests\Console;

use PHPUnit\Framework\TestCase;
use Release\Console\Application;
use Release\Tests\Artifact\PackagerTest;
use Release\Tests\Support;
use Symfony\Component\Console\Tester\CommandTester;

final class InspectCommandTest extends TestCase
{
    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    private function tester(): CommandTester
    {
        return new CommandTester((new Application('/nowhere'))->find('inspect'));
    }

    public function test_a_good_release_passes_against_its_digest_file(): void
    {
        $release = PackagerTest::package(Support::releaseTree());
        $tester = $this->tester();

        $this->assertSame(0, $tester->execute(['archive' => $release->archive]));
        $this->assertStringContainsString('compared with its .sha256 file', $tester->getDisplay());
        $this->assertStringContainsString('Passed.', $tester->getDisplay());
        $this->assertStringContainsString('migrations 2', $tester->getDisplay());
    }

    public function test_a_wrong_digest_fails(): void
    {
        $release = PackagerTest::package(Support::releaseTree());
        $tester = $this->tester();

        $this->assertSame(1, $tester->execute(['archive' => $release->archive, '--sha256' => str_repeat('a', 64)]));
        $this->assertStringContainsString('Refused.', $tester->getDisplay());
    }

    public function test_a_changed_digest_file_fails(): void
    {
        $release = PackagerTest::package(Support::releaseTree());
        file_put_contents($release->archive.'.sha256', str_repeat('b', 64).'  x.tar.gz');

        $this->assertSame(1, $this->tester()->execute(['archive' => $release->archive]));
    }

    public function test_json_output(): void
    {
        $release = PackagerTest::package(Support::releaseTree());
        $tester = $this->tester();
        $tester->execute(['archive' => $release->archive, '--json' => true]);
        $result = json_decode($tester->getDisplay(), true);

        $this->assertIsArray($result);
        $this->assertTrue($result['passed']);
        $this->assertSame($release->sha256, $result['sha256']);
        $this->assertSame(PackagerTest::COMMIT, $result['commit']);
        $this->assertSame([], $result['problems']);
    }
}
