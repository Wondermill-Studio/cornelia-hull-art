<?php

declare(strict_types=1);

namespace Release\Tests\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Release\Core\ArchiveError;
use Release\Core\Entry;
use Release\Core\Manifest;

final class ManifestTest extends TestCase
{
    private const string COMMIT = '1bc7047954483066dde7eb60330eac9b81dbfe36481681d24bb1bce7a649fce0';

    private function manifest(): Manifest
    {
        return new Manifest(
            self::COMMIT,
            1_797_000_000,
            ['tool' => '0.1.0', 'php' => '8.4.1'],
            ['php' => '^8.3', 'extensions' => ['ext-gd', 'ext-intl']],
            ['composer.lock' => hash('sha256', 'lock')],
            false,
            [['path' => 'database/migrations/a.php', 'sha256' => hash('sha256', 'a')]],
            [Entry::dir('database'), Entry::file('database/a.php', 0644, 1, hash('sha256', 'a'))],
        );
    }

    public function test_it_reads_back_what_it_writes(): void
    {
        $manifest = $this->manifest();

        $this->assertEquals($manifest, Manifest::fromJson($manifest->toJson()));
        $this->assertSame('20261211T144000Z-1bc704795448', $manifest->releaseName());
        $this->assertSame(1, $manifest->fileCount());
    }

    public function test_it_holds_no_wall_clock_time(): void
    {
        $this->assertSame($this->manifest()->toJson(), $this->manifest()->toJson());
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>, string}> */
    public static function tampered(): iterable
    {
        yield 'unknown field' => [fn (array $d) => [...$d, 'deploy_hook' => 'curl evil'], 'fields are not the ones expected'];
        yield 'missing field' => [function (array $d) {
            unset($d['locks']);

            return $d;
        }, 'fields are not the ones expected'];
        yield 'other format' => [fn (array $d) => [...$d, 'format' => 'something-else'], 'version 1'];
        yield 'newer version' => [fn (array $d) => [...$d, 'version' => 2], 'version 1'];
        yield 'short commit' => [fn (array $d) => [...$d, 'commit' => '1bc7047'], 'full commit id'];
        yield 'release name' => [fn (array $d) => [...$d, 'release' => 'latest'], 'release name'];
        yield 'totals' => [fn (array $d) => [...$d, 'totals' => ['files' => 9, 'bytes' => 1]], 'totals'];
        yield 'unsafe entry' => [function (array $d) {
            $d['entries'][1]['path'] = '../a.php';

            return $d;
        }, '".." segment'];
        yield 'loose mode' => [function (array $d) {
            $d['entries'][1]['mode'] = '0777';

            return $d;
        }, 'mode 0644 or 0755'];
        yield 'link entry' => [function (array $d) {
            $d['entries'][1]['type'] = 'link';

            return $d;
        }, 'neither a file nor a folder'];
        yield 'duplicate entry' => [function (array $d) {
            $d['entries'][] = $d['entries'][1];
            $d['totals'] = ['files' => 2, 'bytes' => 2];

            return $d;
        }, 'twice'];
        yield 'bad digest' => [function (array $d) {
            $d['locks']['composer.lock'] = 'abc';

            return $d;
        }, 'not a SHA-256'];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $tamper */
    #[DataProvider('tampered')]
    public function test_a_tampered_manifest_is_refused(callable $tamper, string $reason): void
    {
        $data = json_decode($this->manifest()->toJson(), true);
        $this->assertIsArray($data);

        $this->expectException(ArchiveError::class);
        $this->expectExceptionMessage($reason);
        Manifest::fromJson((string) json_encode($tamper($data)));
    }

    public function test_not_json_is_refused(): void
    {
        $this->expectExceptionMessage('not valid JSON');
        Manifest::fromJson('{');
    }
}
