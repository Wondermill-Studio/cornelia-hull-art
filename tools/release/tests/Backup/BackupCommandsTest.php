<?php

declare(strict_types=1);

namespace Release\Tests\Backup;

use PHPUnit\Framework\TestCase;
use Release\Console\Application;
use Release\Tests\Artifact\PackagerTest;
use Release\Tests\Support;
use Symfony\Component\Console\Tester\CommandTester;

final class BackupCommandsTest extends TestCase
{
    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    private function tester(string $command): CommandTester
    {
        return new CommandTester((new Application('/nowhere'))->find($command));
    }

    public function test_keygen_seal_verify_and_restore(): void
    {
        $dir = Support::tempDir();
        $keygen = $this->tester('backup:keygen');

        $this->assertSame(0, $keygen->execute(['key-file' => $dir.'/recovery.key']));
        $this->assertSame(0600, fileperms($dir.'/recovery.key') & 0777);
        $this->assertSame(1, preg_match('/public key\s+(\S+)/', $keygen->getDisplay(), $match));
        $this->assertStringNotContainsString((string) file_get_contents($dir.'/recovery.key'), $keygen->getDisplay());

        $this->assertSame(1, $this->tester('backup:keygen')->execute(['key-file' => $dir.'/recovery.key']), 'keygen overwrote a key file');

        file_put_contents($dir.'/dump.sql', 'INSERT INTO artworks VALUES (1);');
        Support::tree($dir.'/media', ['photographs/1.jpg' => random_bytes(1000)]);
        $release = PackagerTest::package(Support::releaseTree());
        $manifest = substr($release->archive, 0, -strlen('.tar.gz')).'.manifest.json';

        $seal = $this->tester('backup:seal');
        $this->assertSame(0, $seal->execute([
            'set' => $dir.'/set',
            '--public-key' => $match[1] ?? '',
            '--database' => $dir.'/dump.sql',
            '--media' => $dir.'/media',
            '--release-manifest' => $manifest,
        ]), $seal->getDisplay());
        $this->assertStringContainsString($release->manifest->releaseName(), (string) file_get_contents($dir.'/set/set.json'));

        $verify = $this->tester('backup:verify');
        $this->assertSame(0, $verify->execute(['set' => $dir.'/set']));
        $this->assertStringContainsString('without the key', $verify->getDisplay());

        $this->assertSame(0, $verify->execute(['set' => $dir.'/set', '--key' => $dir.'/recovery.key']));
        $this->assertStringContainsString('every chunk decrypts', $verify->getDisplay());

        $this->assertSame(1, $verify->execute(['set' => $dir.'/set', '--restore-to' => $dir.'/restored']));
        $this->assertStringContainsString('needs --key', $verify->getDisplay());

        $this->assertSame(0, $verify->execute(['set' => $dir.'/set', '--key' => $dir.'/recovery.key', '--restore-to' => $dir.'/restored']));
        $this->assertSame('INSERT INTO artworks VALUES (1);', file_get_contents($dir.'/restored/dump.sql'));
        $this->assertFileExists($dir.'/restored/media/photographs/1.jpg');
    }

    public function test_a_bad_public_key_is_refused(): void
    {
        $dir = Support::tempDir();
        file_put_contents($dir.'/dump.sql', 'x');
        $seal = $this->tester('backup:seal');

        $this->assertSame(1, $seal->execute(['set' => $dir.'/set', '--public-key' => 'not-a-key', '--database' => $dir.'/dump.sql']));
        $this->assertStringContainsString('not a backup public key', $seal->getDisplay());
        $this->assertFileDoesNotExist($dir.'/set');
    }
}
