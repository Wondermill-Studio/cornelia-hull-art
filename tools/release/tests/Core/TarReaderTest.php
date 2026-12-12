<?php

declare(strict_types=1);

namespace Release\Tests\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Release\Core\ArchiveError;
use Release\Core\Limits;
use Release\Core\TarReader;
use Release\Tests\Support;

/** Every way an archive is refused, each made by hand. */
final class TarReaderTest extends TestCase
{
    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refused(): iterable
    {
        $file = fn (string $path, string $contents = 'x', int $mode = 0644) => [Support::header($path, '0', $mode, strlen($contents)), Support::body($contents)];

        yield 'symbolic link' => [[Support::header('evil', '2', 0644, 0, [157 => '/etc/passwd'])], 'symbolic link'];
        yield 'hard link' => [[Support::header('evil', '1', 0644, 0, [157 => 'artisan'])], 'hard link'];
        yield 'character device' => [[Support::header('dev', '3')], 'device'];
        yield 'named pipe' => [[Support::header('fifo', '6')], 'named pipe'];
        yield 'PAX header' => [[Support::header('pax', 'x', 0644, 0)], 'PAX'];
        yield 'GNU long name' => [[Support::header('././@LongLink', 'L', 0644, 0)], 'GNU long-name'];
        yield 'absolute path' => [$file('/etc/cron.d/x'), 'absolute'];
        yield 'escaping path' => [$file('../outside.php'), '".." segment'];
        yield 'escaping path in the prefix' => [[Support::header(str_repeat('a', 90).'/b', '0', 0644, 0, [345 => "..\0"])], '".." segment'];
        yield 'world-writable file' => [$file('a.php', 'x', 0666), 'mode 0644 or 0755'];
        yield 'set-uid file' => [$file('a.php', 'x', 04755), 'mode 0644 or 0755'];
        yield 'group-writable folder' => [[Support::header('app/', '5', 0775)], 'mode 0755'];
        yield 'duplicate' => [[...$file('a.php'), ...$file('a.php')], 'appears twice'];
        yield 'file before its folder' => [$file('app/a.php'), 'before the folder'];
        yield 'file inside a file' => [[...$file('app'), ...$file('app/a.php')], 'before the folder'];
        yield 'link target on a file' => [[Support::header('a.php', '0', 0644, 0, [157 => 'b'])], 'link target'];
        yield 'bad checksum' => [[Support::header('a.php', '0', 0644, 0, [0 => 'b'], checksum: false)], 'checksum'];
        yield 'old GNU magic' => [[Support::header('a.php', '0', 0644, 0, [257 => "ustar  \0"])], 'not POSIX ustar'];
        yield 'base-256 size' => [[Support::header('a.php', '0', 0644, 0, [124 => "\x80\0\0\0\0\0\0\0\0\0\0\1"])], 'malformed size'];
        yield 'folder written as a file' => [[Support::header('app/', '0', 0644, 0)], 'written as a folder'];
        yield 'truncated contents' => [[Support::header('a.php', '0', 0644, 2000), Support::body('short')], 'ends early'];
    }

    /** @param list<string> $blocks */
    #[DataProvider('refused')]
    public function test_refused(array $blocks, string $reason): void
    {
        $archive = Support::rawArchive($blocks);

        $this->expectException(ArchiveError::class);
        $this->expectExceptionMessage($reason);
        (new TarReader($archive))->validate();
    }

    public function test_a_valid_hand_made_archive_passes(): void
    {
        $archive = Support::rawArchive([Support::header('app/', '5', 0755), Support::header('app/a.php', '0', 0644, 2), Support::body('ok')]);

        $this->assertCount(2, (new TarReader($archive))->validate());
    }

    public function test_an_archive_without_its_end_marker_is_refused(): void
    {
        $archive = Support::rawArchive([Support::header('a.php', '0', 0644, 2), Support::body('ok')], end: false);

        $this->expectExceptionMessage('ends early');
        (new TarReader($archive))->validate();
    }

    public function test_data_after_the_end_marker_is_refused(): void
    {
        $archive = Support::rawArchive([Support::header('a.php', '0', 0644, 2), Support::body('ok'), str_repeat("\0", 1024), Support::header('hidden.php', '0', 0644, 0)], end: false);

        $this->expectExceptionMessage('after its end marker');
        (new TarReader($archive))->validate();
    }

    public function test_an_uncompressed_archive_is_refused(): void
    {
        $file = Support::tempDir().'/plain.tar';
        file_put_contents($file, Support::header('a.php').str_repeat("\0", 1024));

        $this->expectExceptionMessage('not gzip-compressed');
        (new TarReader($file))->validate();
    }

    public function test_limits_stop_a_large_archive(): void
    {
        $archive = Support::rawArchive([Support::header('a.php', '0', 0644, 600), Support::body(str_repeat('a', 600))]);

        try {
            (new TarReader($archive, new Limits(maxFileBytes: 512)))->validate();
            $this->fail('A file over the limit was accepted.');
        } catch (ArchiveError $error) {
            $this->assertStringContainsString('larger than', $error->getMessage());
        }

        $many = Support::rawArchive([Support::header('a/', '5', 0755), Support::header('b/', '5', 0755), Support::header('c/', '5', 0755)]);

        $this->expectExceptionMessage('more than 2 entries');
        (new TarReader($many, new Limits(maxEntries: 2)))->validate();
    }

    public function test_a_corrupted_archive_is_refused(): void
    {
        $archive = Support::rawArchive([Support::header('a.php', '0', 0644, 2), Support::body('ok')]);
        $bytes = (string) file_get_contents($archive);
        file_put_contents($archive, substr($bytes, 0, intdiv(strlen($bytes), 2)));

        $this->expectException(ArchiveError::class);
        (new TarReader($archive))->validate();
    }
}
