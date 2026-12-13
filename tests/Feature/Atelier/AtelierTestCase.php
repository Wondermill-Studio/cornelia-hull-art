<?php

namespace Tests\Feature\Atelier;

use App\Atelier\CatalogImport;
use App\Models\Artwork;
use App\Models\Subject;
use App\Support\DeploymentTarget;
use Database\Seeders\CategorySeeder;
use Database\Seeders\SubjectSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * For the Atelier commands' tests: the photo disks and the private
 * storage faked, the collections and subjects seeded, and the shared
 * example packages (tests/Fixtures/atelier-examples, copied unchanged from
 * the Atelier Catalog repository; all made up). Every photo is really
 * checked, stored and converted.
 */
abstract class AtelierTestCase extends TestCase
{
    use RefreshDatabase;

    protected const FIRST = 'f25c05dec15f5fbf91f6f5c59e66f999';

    protected const LATER = '07daccc9d77b763a640bfa2dad908b72';

    /** The hidden IDs of the examples' pieces, by number. */
    protected const PIECES = [
        'ART-0001' => 'cf1c0e',
        'ART-0002' => 'ed8716',
        'ART-0003' => '11496e',
        'ART-0005' => '83108b',
        'ART-0006' => '0c7893',
    ];

    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['originals', 'derivatives', 'public', 'temp'] as $disk) {
            Storage::fake((string) config("photos.disks.{$disk}"));
        }

        Storage::fake('local');
        $this->seed([CategorySeeder::class, SubjectSeeder::class]);

        $this->scratch = sys_get_temp_dir().'/atelier-test-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->scratch);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->scratch));
    }

    protected static function example(string $folder): string
    {
        return base_path('tests/Fixtures/atelier-examples/'.$folder);
    }

    /**
     * A copy of an example that a test may change.
     */
    protected function copyOf(string $folder): string
    {
        $copy = $this->scratch.'/'.bin2hex(random_bytes(6));
        File::copyDirectory(self::example($folder), $copy);

        return $copy;
    }

    /**
     * A copy of an example with its catalog changed, and the package id
     * renewed unless the change keeps it.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    protected function changed(string $folder, callable $change, bool $newId = true): string
    {
        $copy = $this->copyOf($folder);
        /** @var array<string, mixed> $catalog */
        $catalog = json_decode((string) file_get_contents($copy.'/catalog.json'), true);

        if ($newId) {
            $catalog['package'] = bin2hex(random_bytes(16));
        }

        file_put_contents($copy.'/catalog.json', json_encode($change($catalog), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $copy;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: int, 1: string}
     */
    protected function import(string $folder, array $options = []): array
    {
        $output = new BufferedOutput;
        $code = Artisan::call('atelier:import', ['folder' => $folder, '--no-interaction' => true, ...$options], $output);

        return [$code, $output->fetch()];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: int, 1: string}
     */
    protected function publish(array $options = ['--site' => 'development']): array
    {
        $output = new BufferedOutput;
        $code = Artisan::call('atelier:publish', ['--no-interaction' => true, ...$options], $output);

        return [$code, $output->fetch()];
    }

    protected function piece(string $number): ?Artwork
    {
        return Artwork::withTrashed()->where('source_ref', 'like', CatalogImport::MARK.self::PIECES[$number].'%')->first();
    }

    /**
     * @return array<string, mixed>
     */
    protected function kept(string $packageId): array
    {
        /** @var array<string, mixed> $result */
        $result = json_decode((string) Storage::disk('local')->get("atelier/packages/{$packageId}/result.json"), true);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    protected function recorded(string $packageId, string $number): array
    {
        foreach ($this->kept($packageId)['pieces'] as $entry) {
            if ($entry['number'] === $number) {
                return $entry;
            }
        }

        $this->fail("{$number} is not in the result of {$packageId}.");
    }

    protected function becomeSite(string $target, bool $marked = true): void
    {
        config(['site.target' => $target]);

        if ($marked) {
            DB::table('settings')->updateOrInsert(['key' => DeploymentTarget::MARKER_KEY], ['value' => json_encode($target)]);
        }
    }

    /** As a save in the studio's editor leaves a piece. */
    protected function saveInStudio(Artwork $piece): void
    {
        Artwork::withTrashed()->whereKey($piece->id)->update(['last_save_id' => (string) str()->uuid()]);
    }

    protected function addSubject(string $name, string $slug): void
    {
        (new Subject)->forceFill(['name' => $name, 'slug' => $slug, 'sort_order' => 9])->save();
    }

    /**
     * What a table holds, to show that nothing was written.
     *
     * @return array<string, int>
     */
    protected function counts(): array
    {
        return [
            'artworks' => DB::table('artworks')->count(),
            'photographs' => DB::table('photographs')->count(),
            'activity' => DB::table('activity_log')->count(),
            'originals' => count(Storage::disk((string) config('photos.disks.originals'))->allFiles()),
            'kept' => count(Storage::disk('local')->allFiles('atelier/packages')),
        ];
    }
}
