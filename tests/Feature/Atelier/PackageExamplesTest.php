<?php

namespace Tests\Feature\Atelier;

use App\Atelier\PackageReader;
use App\Atelier\PackageRefused;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The shared example packages, unchanged, each with the answer
 * `examples.json` expects of it: both sides of the sync test against the
 * same files. And the cases the examples cannot hold, because git does
 * not keep a link the same on every system.
 */
class PackageExamplesTest extends AtelierTestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function examples(): array
    {
        /** @var list<array{folder: string, expected: string}> $list */
        $list = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/atelier-examples/examples.json'), true);
        $cases = [];

        foreach ($list as $example) {
            $cases[$example['folder']] = [$example['folder'], $example['expected']];
        }

        return $cases;
    }

    public function test_every_example_folder_is_in_the_list(): void
    {
        $folders = [];

        foreach (['good', 'bad'] as $kind) {
            foreach (File::directories(self::example($kind)) as $folder) {
                $folders[] = $kind.'/'.basename($folder);
            }
        }

        sort($folders);
        $listed = array_keys(self::examples());
        sort($listed);

        $this->assertSame($listed, $folders);
        $this->assertCount(37, $listed);
    }

    #[DataProvider('examples')]
    public function test_an_example_gets_the_answer_it_expects(string $folder, string $expected): void
    {
        $before = $this->counts();

        if ($expected === 'refuse') {
            try {
                app(PackageReader::class)->read(self::example($folder));
                $this->fail("{$folder} was read without a refusal.");
            } catch (PackageRefused $refused) {
                $this->assertNotEmpty($refused->problems);
            }

            [$code, $output] = $this->import(self::example($folder));

            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString('Nothing was written', $output);
            $this->assertSame($before, $this->counts());

            return;
        }

        // Sound in itself: the reader takes it.
        $package = app(PackageReader::class)->read(self::example($folder));
        $this->assertNotEmpty($package->pieces);

        if ($expected === 'refuse-later') {
            if ($folder === 'bad/package-id-used-before') {
                $this->assertSame(0, $this->import(self::example('good/first'))[0]);
                $before = $this->counts();
            }

            [$code, $output] = $this->import(self::example($folder));

            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString('Nothing was written', $output);
            $this->assertSame($before, $this->counts());

            return;
        }

        $this->assertSame('accept', $expected);

        if ($folder === 'good/later') {
            $this->assertSame(0, $this->import(self::example('good/first'))[0]);
        }

        [$code, $output] = $this->import(self::example($folder));

        $this->assertSame(0, $code, $output);
    }

    public function test_one_fault_names_what_is_wrong(): void
    {
        $said = function (string $folder): string {
            try {
                app(PackageReader::class)->read(self::example($folder));
            } catch (PackageRefused $refused) {
                return implode("\n", $refused->problems);
            }

            $this->fail("{$folder} was not refused.");
        };

        $this->assertStringContainsString('unknown key, `price`', $said('bad/unknown-key'));
        $this->assertStringContainsString('`summary` is missing', $said('bad/missing-key'));
        $this->assertStringContainsString('empty text', $said('bad/empty-text'));
        $this->assertStringContainsString('longer than 160', $said('bad/title-too-long'));
        $this->assertStringContainsString('line break', $said('bad/title-of-two-lines'));
        $this->assertStringContainsString('control character', $said('bad/windows-line-break'));
        $this->assertStringContainsString('control character', $said('bad/control-character'));
        $this->assertStringContainsString('byte-order mark', $said('bad/byte-order-mark'));
        $this->assertStringContainsString('not UTF-8', $said('bad/not-utf-8'));
        $this->assertStringContainsString('not JSON', $said('bad/not-json'));
        $this->assertStringContainsString('no catalog.json', $said('bad/no-catalog'));
        $this->assertStringContainsString('does not belong', $said('bad/extra-file'));
        $this->assertStringContainsString('not listed', $said('bad/extra-photo'));
        $this->assertStringContainsString('not in the package', $said('bad/missing-photo'));
        $this->assertStringContainsString('fingerprint', $said('bad/changed-photo'));
        $this->assertStringContainsString('listed as png', $said('bad/wrong-type'));
        $this->assertStringContainsString('`sha256`', $said('bad/path-in-fingerprint'));
        $this->assertStringContainsString('another type or size', $said('bad/file-with-two-sizes'));
        $this->assertStringContainsString('same file is on this piece twice', $said('bad/same-file-twice'));
        $this->assertStringContainsString('`made_at`', $said('bad/time-that-does-not-exist'));
        $this->assertStringContainsString('`version`', $said('bad/newer-version'));
    }

    public function test_a_photo_that_is_a_link_is_refused(): void
    {
        $copy = $this->copyOf('good/first');
        $photo = File::files($copy.'/photos')[0]->getPathname();
        $elsewhere = dirname($copy).'/elsewhere-'.basename($photo);
        File::move($photo, $elsewhere);
        symlink($elsewhere, $photo);

        $this->assertRefused($copy, 'its file is a link');
    }

    public function test_a_catalog_that_is_a_link_is_refused(): void
    {
        $copy = $this->copyOf('good/first');
        $elsewhere = dirname($copy).'/elsewhere-catalog.json';
        File::move($copy.'/catalog.json', $elsewhere);
        symlink($elsewhere, $copy.'/catalog.json');

        $this->assertRefused($copy, 'catalog.json is a link');
    }

    public function test_a_photos_folder_that_is_a_link_is_refused(): void
    {
        $copy = $this->copyOf('good/first');
        $elsewhere = dirname($copy).'/elsewhere-photos';
        File::moveDirectory($copy.'/photos', $elsewhere);
        symlink($elsewhere, $copy.'/photos');

        $this->assertRefused($copy, 'photos folder is a link');
    }

    public function test_a_package_folder_that_is_a_link_is_refused(): void
    {
        $copy = $this->copyOf('good/first');
        symlink($copy, $copy.'-link');

        try {
            $this->assertRefused($copy.'-link', 'is a link');
        } finally {
            unlink($copy.'-link');
        }
    }

    public function test_a_folder_inside_photos_is_refused(): void
    {
        $copy = $this->copyOf('good/first');
        File::makeDirectory($copy.'/photos/more');

        $this->assertRefused($copy, 'not listed');
    }

    private function assertRefused(string $folder, string $saying): void
    {
        $before = $this->counts();
        [$code, $output] = $this->import($folder);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString($saying, $output);
        $this->assertSame($before, $this->counts());
    }
}
