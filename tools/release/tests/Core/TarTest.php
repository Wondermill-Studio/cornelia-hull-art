<?php

declare(strict_types=1);

namespace Release\Tests\Core;

use PHPUnit\Framework\TestCase;
use Release\Core\ArchiveError;
use Release\Core\Entry;
use Release\Core\Extractor;
use Release\Core\TarReader;
use Release\Core\TarWriter;
use Release\Tests\Support;

final class TarTest extends TestCase
{
    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    private function write(string $file): string
    {
        $source = Support::tempDir().'/big.bin';
        file_put_contents($source, str_repeat('x', 513));

        $long = 'vendor/'.str_repeat('long-package-name/', 7).'File.php';
        $writer = new TarWriter($file, 1_700_000_000);
        $writer->addDirectory('vendor');

        $dir = 'vendor';

        foreach (array_filter(explode('/', substr(dirname($long), 7))) as $segment) {
            $dir .= '/'.$segment;
            $writer->addDirectory($dir);
        }

        $writer->addContents($long, "<?php\n");
        $writer->addContents('artisan', "#!/usr/bin/env php\n", 0755);
        $writer->addContents('empty.txt', '');
        $writer->addContents('block.txt', str_repeat('b', 512));
        $writer->addFile('big.bin', $source, 0644);

        return $writer->close();
    }

    public function test_what_is_written_reads_back_with_its_digests(): void
    {
        $file = Support::tempDir().'/a.tar.gz';
        $sha256 = $this->write($file);

        $this->assertSame(hash_file('sha256', $file), $sha256);

        $entries = (new TarReader($file))->validate();
        $byPath = [];

        foreach ($entries as $entry) {
            $byPath[$entry->path] = $entry;
        }

        $long = 'vendor/'.str_repeat('long-package-name/', 7).'File.php';
        $this->assertGreaterThan(100, strlen($long));
        $this->assertSame(hash('sha256', "<?php\n"), $byPath[$long]->sha256);
        $this->assertSame(0755, $byPath['artisan']->mode);
        $this->assertSame(0, $byPath['empty.txt']->size);
        $this->assertSame(hash('sha256', ''), $byPath['empty.txt']->sha256);
        $this->assertSame(512, $byPath['block.txt']->size);
        $this->assertSame(hash('sha256', str_repeat('x', 513)), $byPath['big.bin']->sha256);
        $this->assertSame(Entry::DIR, $byPath['vendor']->type);
    }

    public function test_the_same_entries_make_the_same_bytes(): void
    {
        $dir = Support::tempDir();

        $this->assertSame($this->write($dir.'/one.tar.gz'), $this->write($dir.'/two.tar.gz'));
    }

    public function test_system_tar_reads_it(): void
    {
        $dir = Support::tempDir();
        $this->write($dir.'/a.tar.gz');
        exec('tar -tzvf '.escapeshellarg($dir.'/a.tar.gz').' 2>&1', $lines, $status);

        $this->assertSame(0, $status, implode("\n", $lines));
        $this->assertStringContainsString('artisan', implode("\n", $lines));
    }

    public function test_extraction_recreates_files_and_modes(): void
    {
        $dir = Support::tempDir();
        $this->write($dir.'/a.tar.gz');

        $entries = (new Extractor)->extract($dir.'/a.tar.gz', $dir.'/out');

        $this->assertCount(13, $entries);
        $this->assertSame("#!/usr/bin/env php\n", file_get_contents($dir.'/out/artisan'));
        $this->assertSame(0755, fileperms($dir.'/out/artisan') & 0777);
        $this->assertSame(0644, fileperms($dir.'/out/block.txt') & 0777);
        $this->assertSame(0755, fileperms($dir.'/out/vendor') & 0777);
        $this->assertSame(str_repeat('x', 513), file_get_contents($dir.'/out/big.bin'));
    }

    public function test_extraction_needs_a_new_folder(): void
    {
        $dir = Support::tempDir();
        $this->write($dir.'/a.tar.gz');
        mkdir($dir.'/out');

        $this->expectExceptionMessage('already exists');
        (new Extractor)->extract($dir.'/a.tar.gz', $dir.'/out');
    }

    public function test_extraction_writes_nothing_when_a_late_entry_is_refused(): void
    {
        $archive = Support::rawArchive([
            Support::header('app/', '5', 0755),
            Support::header('app/a.php', '0', 0644, 2), Support::body('ok'),
            Support::header('app/link', '2', 0644, 0, [157 => '/etc/passwd']),
        ]);
        $out = Support::tempDir().'/out';

        try {
            (new Extractor)->extract($archive, $out);
            $this->fail('The archive was accepted.');
        } catch (ArchiveError $error) {
            $this->assertStringContainsString('link', $error->getMessage());
        }

        $this->assertFileDoesNotExist($out);
    }

    public function test_a_path_that_cannot_be_split_is_refused(): void
    {
        $writer = new TarWriter(Support::tempDir().'/a.tar.gz', 1);

        $this->expectExceptionMessage('too long for a ustar archive');
        $writer->addContents(str_repeat('a', 120), 'x');
    }

    public function test_an_existing_archive_is_not_overwritten(): void
    {
        $file = Support::tempDir().'/a.tar.gz';
        file_put_contents($file, 'keep me');

        try {
            new TarWriter($file, 1);
            $this->fail('The writer opened an existing file.');
        } catch (ArchiveError) {
            $this->assertSame('keep me', file_get_contents($file));
        }
    }
}
