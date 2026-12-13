<?php

declare(strict_types=1);

namespace Release\Tests\Artifact;

use PHPUnit\Framework\TestCase;
use Release\Artifact\Inspector;
use Release\Core\Entry;
use Release\Core\Manifest;
use Release\Core\TarReader;
use Release\Core\TarWriter;
use Release\Tests\Support;

/**
 * Each test takes a valid release, changes one thing the way a damaged
 * build or a tamperer might, rewrites the archive validly around the
 * change, and expects the inspector to name it.
 */
final class InspectorTest extends TestCase
{
    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    /**
     * Unpacks a release into memory, lets $change alter the manifest's JSON
     * and the files, and writes a fresh archive of the result.
     *
     * @param  callable(string, array<string, array{Entry, string}>): array{string, array<string, array<int, mixed>>}  $change
     */
    private function rewrite(callable $change): string
    {
        $release = PackagerTest::package(Support::releaseTree());
        $streams = [];
        $sink = function (Entry $entry) use (&$streams) {
            return $streams[$entry->path] = fopen('php://memory', 'w+b') ?: null;
        };
        $entries = [];

        foreach ((new TarReader($release->archive))->entries($sink) as $entry) {
            $contents = '';

            if (isset($streams[$entry->path])) {
                rewind($streams[$entry->path]);
                $contents = (string) stream_get_contents($streams[$entry->path]);
            }

            $entries[$entry->path] = [$entry, $contents];
        }

        $manifest = $entries[Manifest::FILE][1];
        unset($entries[Manifest::FILE]);
        [$manifest, $entries] = $change($manifest, $entries);

        $file = Support::tempDir().'/changed.tar.gz';
        $writer = new TarWriter($file, 1_797_000_000);
        $writer->addContents(Manifest::FILE, $manifest);

        foreach ($entries as [$entry, $contents]) {
            $this->assertInstanceOf(Entry::class, $entry);
            $this->assertIsString($contents);
            $entry->isDir() ? $writer->addDirectory($entry->path) : $writer->addContents($entry->path, $contents, $entry->mode);
        }

        $writer->close();

        return $file;
    }

    /** @return list<string> */
    private function problems(string $archive, ?string $sha256 = null): array
    {
        return (new Inspector)->inspect($archive, $sha256)->problems;
    }

    private function assertProblem(string $expected, string $archive): void
    {
        $problems = $this->problems($archive);
        $this->assertNotEmpty(array_filter($problems, fn (string $problem) => str_contains($problem, $expected)), "Expected a problem containing \"{$expected}\"; got:\n".implode("\n", $problems));
    }

    public function test_an_unchanged_rewrite_passes(): void
    {
        $this->assertSame([], $this->problems($this->rewrite(fn ($m, $e) => [$m, $e])));
    }

    public function test_a_wrong_expected_digest_is_named(): void
    {
        $release = PackagerTest::package(Support::releaseTree());

        $this->assertStringContainsString('not the one expected', $this->problems($release->archive, str_repeat('0', 64))[0]);
        $this->assertSame([], $this->problems($release->archive, strtoupper($release->sha256)));
    }

    public function test_a_changed_file_is_named(): void
    {
        $archive = $this->rewrite(function ($manifest, $entries) {
            $entries['routes/web.php'][1] = "<?php // changed\n";

            return [$manifest, $entries];
        });

        $this->assertProblem('routes/web.php differs from its manifest entry', $archive);
    }

    public function test_an_added_file_is_named_even_when_listed_in_the_manifest(): void
    {
        $archive = $this->rewrite(function ($manifest, $entries) {
            $entry = Entry::file('.env', 0644, 6, hash('sha256', 'secret'));
            $entries = ['.env' => [$entry, 'secret'], ...$entries];
            $data = json_decode($manifest, true);
            $data['entries'][] = $entry->toArray();
            $data['totals']['files']++;
            $data['totals']['bytes'] += 6;

            return [(string) json_encode($data), $entries];
        });

        $this->assertProblem('.env is outside what a release holds', $archive);
    }

    public function test_an_unlisted_file_is_named(): void
    {
        $archive = $this->rewrite(function ($manifest, $entries) {
            $entries['app/Backdoor.php'] = [Entry::file('app/Backdoor.php', 0644, 6, hash('sha256', '<?php ')), '<?php '];

            return [$manifest, $entries];
        });

        $this->assertProblem('app/Backdoor.php is in the archive but not in its manifest', $archive);
    }

    public function test_a_removed_file_is_named(): void
    {
        $archive = $this->rewrite(function ($manifest, $entries) {
            unset($entries['public/index.php']);

            return [$manifest, $entries];
        });

        $this->assertProblem('public/index.php is in the manifest but not in the archive', $archive);
        $this->assertProblem('public/index.php is missing', $archive);
    }

    public function test_a_migration_the_manifest_does_not_record_is_named(): void
    {
        $archive = $this->rewrite(function ($manifest, $entries) {
            $data = json_decode($manifest, true);
            array_pop($data['migrations']);

            return [(string) json_encode($data), $entries];
        });

        $this->assertProblem('list of migrations does not match', $archive);
    }

    public function test_development_packages_are_named(): void
    {
        $archive = $this->rewrite(function ($manifest, $entries) {
            $installed = '{"packages":[],"dev":true,"dev-package-names":["phpunit/phpunit"]}';
            $entries['vendor/composer/installed.json'][1] = $installed;
            $data = json_decode($manifest, true);

            foreach ($data['entries'] as &$entry) {
                if ($entry['path'] === 'vendor/composer/installed.json') {
                    $data['totals']['bytes'] += strlen($installed) - $entry['size'];
                    $entry['size'] = strlen($installed);
                    $entry['sha256'] = hash('sha256', $installed);
                }
            }

            return [(string) json_encode($data), $entries];
        });

        $this->assertProblem('built with --no-dev', $archive);
    }

    public function test_an_archive_not_starting_with_its_manifest_is_refused(): void
    {
        $archive = Support::rawArchive([Support::header('artisan', '0', 0755, 2), Support::body('ok')]);

        $this->assertProblem('does not begin with its manifest', $archive);
    }

    public function test_a_damaged_manifest_is_refused(): void
    {
        $this->assertProblem('not valid JSON', $this->rewrite(fn ($m, $e) => ['{"format":', $e]));
    }

    public function test_a_missing_file_is_named(): void
    {
        $this->assertProblem('is not a file', Support::tempDir().'/none.tar.gz');
    }
}
