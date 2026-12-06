<?php

namespace Tests\Feature\Photos;

use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\PhotoDisks;
use App\Photos\SourceStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * photos:reconcile, photos:verify, photos:regenerate and photos:clean-temp:
 * safe to repeat, and never a hand on a source.
 */
class PhotoCommandsTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private User $editor;

    private Artwork $piece;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
        $this->piece = Artwork::factory()->create();
    }

    public function test_reconcile_removes_what_should_not_be_public_and_restores_what_is_missing(): void
    {
        $public = $this->upload($this->editor, $this->piece);
        $private = $this->upload($this->editor, Artwork::factory()->create());
        $this->piece->publish();
        $token = $public->refresh()->public_token;

        // Strays: a folder nobody owns, a loose file, a copy of a draft's
        // photograph under its own token, and one public size gone missing.
        $this->publicDisk()->put('photos/0123456789abcdef0123456789abcdef/full.webp', 'stray');
        $this->publicDisk()->put('photos/loose.webp', 'stray');
        $this->publicDisk()->put("photos/{$private->public_token}/full.webp", 'leaked');
        $this->publicDisk()->delete("photos/{$token}/gallery.webp");
        // Something of someone else's outside our folder is left alone.
        $this->publicDisk()->put('other/keep.txt', 'not ours');

        $this->artisan('photos:reconcile')->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            ["photos/{$token}/thumbnail.webp", "photos/{$token}/gallery.webp", "photos/{$token}/full.webp"],
            $this->publicFiles(),
        );
        $this->assertTrue($this->publicDisk()->exists('other/keep.txt'));

        // Again: nothing to do, same result.
        $this->artisan('photos:reconcile')->assertSuccessful();
        $this->assertCount(3, $this->publicFiles());
    }

    public function test_reconcile_reports_a_missing_source_and_an_unexplained_one_and_deletes_neither(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $this->originals()->put('2026/12/someone-elses.jpg', 'unexplained');
        // A missing source can only happen outside the application.
        Storage::disk('originals')->move($photo->source_path, 'moved-away/'.basename($photo->source_path));

        $this->artisan('photos:reconcile')
            ->expectsOutputToContain("Photograph {$photo->id}")
            ->expectsOutputToContain('2026/12/someone-elses.jpg')
            ->assertFailed();

        $this->assertTrue($this->originals()->exists('2026/12/someone-elses.jpg'));
        $this->assertTrue($this->originals()->exists('moved-away/'.basename($photo->source_path)));
    }

    public function test_reconcile_asks_again_for_sizes_that_went_missing(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $this->derivativesDisk()->delete("{$photo->id}/gallery.webp");

        $this->artisan('photos:reconcile')->assertSuccessful();

        $this->assertTrue($this->derivativesDisk()->exists("{$photo->id}/gallery.webp"));
        $this->assertSame(SizesState::Ready, $photo->refresh()->sizes_state);
    }

    public function test_verify_compares_every_source_with_its_checksum(): void
    {
        $kept = $this->upload($this->editor, $this->piece);
        $this->artisan('photos:verify')->expectsOutputToContain('all as uploaded')->assertSuccessful();

        $altered = $this->upload($this->editor, $this->piece, $this->samples->png());
        $missing = $this->upload($this->editor, $this->piece, $this->samples->webp());
        // Changes from outside the application, which verify must notice.
        file_put_contents($this->originals()->path($altered->source_path), 'changed', FILE_APPEND);
        Storage::disk('originals')->move($missing->source_path, 'elsewhere.webp');

        $this->artisan('photos:verify')
            ->expectsOutputToContain("Photograph {$altered->id}")
            ->expectsOutputToContain("Photograph {$missing->id}")
            ->expectsOutputToContain('2 missing or changed')
            ->assertFailed();

        $this->artisan('photos:verify', ['--photo' => [$kept->id]])->assertSuccessful();
    }

    public function test_regenerate_rebuilds_one_piece_or_everything_and_can_be_repeated(): void
    {
        $a = $this->upload($this->editor, $this->piece);
        $b = $this->upload($this->editor, Artwork::factory()->create());
        $this->piece->publish();
        $tokenBefore = $a->refresh()->public_token;
        $this->derivativesDisk()->delete("{$a->id}/thumbnail.webp");

        $this->artisan('photos:regenerate', ['--artwork' => $this->piece->id, '--now' => true])
            ->expectsOutputToContain('Made the sizes of 1 photographs')
            ->assertSuccessful();

        $this->assertTrue($this->derivativesDisk()->exists("{$a->id}/thumbnail.webp"));
        // A public photograph keeps its address; its copies are replaced in place.
        $this->assertSame($tokenBefore, $a->refresh()->public_token);
        $this->assertCount(3, $this->publicFilesOf($a));

        $sizes = $a->sizes;
        $this->artisan('photos:regenerate', ['--all' => true])->assertSuccessful();
        $this->artisan('photos:regenerate', ['--all' => true])->assertSuccessful();

        $this->assertSame($sizes, $a->refresh()->sizes);
        $this->assertSame($tokenBefore, $a->public_token, 'photos:regenerate --all changed a public address.');
        $this->assertSame(SizesState::Ready, $b->refresh()->sizes_state);
        $this->assertCount(3, $this->publicFiles());
    }

    public function test_regenerate_needs_to_be_told_which(): void
    {
        $this->artisan('photos:regenerate')->assertExitCode(2);
    }

    public function test_clean_temp_removes_old_scratch_and_stray_sizes_but_never_an_original(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $temp = Storage::disk('photo-temp');
        $temp->put('conversions/old/full.webp', 'old');
        $temp->put('conversions/new/full.webp', 'new');
        touch($temp->path('conversions/old/full.webp'), now()->subHours(25)->getTimestamp());
        $this->derivativesDisk()->put('999999/full.webp', 'no such photograph');
        $this->derivativesDisk()->put("{$photo->id}/huge.webp", 'a size no longer configured');
        $this->derivativesDisk()->put("{$photo->id}/full.webp.partial-abc", 'half written');
        touch($this->derivativesDisk()->path("{$photo->id}/full.webp.partial-abc"), now()->subHours(25)->getTimestamp());

        // Old, unexplained files on the originals disk, which it must not touch.
        $this->originals()->put('stray/old.jpg', 'unexplained');
        touch($this->originals()->path('stray/old.jpg'), now()->subYear()->getTimestamp());
        touch($this->originals()->path($photo->source_path), now()->subYear()->getTimestamp());
        $originalsBefore = collect($this->originals()->allFiles())->mapWithKeys(fn (string $f) => [$f => hash('sha256', (string) $this->originals()->get($f))])->all();

        $this->artisan('photos:clean-temp')->expectsOutputToContain('The originals disk was not touched')->assertSuccessful();

        $this->assertFalse($temp->exists('conversions/old/full.webp'));
        $this->assertTrue($temp->exists('conversions/new/full.webp'));
        $this->assertFalse($this->derivativesDisk()->exists('999999/full.webp'));
        $this->assertFalse($this->derivativesDisk()->exists("{$photo->id}/huge.webp"));
        $this->assertFalse($this->derivativesDisk()->exists("{$photo->id}/full.webp.partial-abc"));
        $this->assertTrue($this->derivativesDisk()->exists("{$photo->id}/full.webp"));

        $originalsAfter = collect($this->originals()->allFiles())->mapWithKeys(fn (string $f) => [$f => hash('sha256', (string) $this->originals()->get($f))])->all();
        $this->assertSame($originalsBefore, $originalsAfter);
    }

    public function test_clean_temp_refuses_to_run_if_a_disk_it_cleans_overlaps_the_originals(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        touch($this->originals()->path($photo->source_path), now()->subYear()->getTimestamp());
        config(['filesystems.disks.photo-temp.root' => $this->originals()->path('')]);
        Storage::forgetDisk('photo-temp');

        try {
            $this->artisan('photos:clean-temp')->run();
            $this->fail('It ran with the temp disk on the originals disk.');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('The originals disk (photos.disks.originals) and the temp disk (photos.disks.temp) overlap', $refused->getMessage());
        }

        $this->assertTrue($this->originals()->exists($photo->source_path));
    }

    /**
     * With the originals root inside the public photo folder (one wrong
     * PHOTOS_ORIGINALS_ROOT), photos:reconcile must not delete sources
     * (independent review of 6a83d6a). It refuses to run.
     */
    public function test_reconcile_never_deletes_a_source_whatever_the_disk_roots(): void
    {
        config(['filesystems.disks.originals.root' => $this->publicDisk()->path('photos')]);
        Storage::forgetDisk('originals');

        $photo = $this->upload($this->editor, Artwork::factory()->create());
        $this->assertTrue($this->originals()->exists($photo->source_path));

        try {
            $this->artisan('photos:reconcile')->run();
            $this->fail('photos:reconcile ran with the originals inside the public photo folder.');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('the public photo folder (photos.public_directory) overlap', $refused->getMessage());
        }

        $this->assertTrue($this->originals()->exists($photo->source_path), 'photos:reconcile deleted a source photograph.');
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function overlappingDisks(): array
    {
        return [
            'derivatives are the originals' => ['filesystems.disks.derivatives.root', 'originals', ''],
            'temp inside the originals' => ['filesystems.disks.photo-temp.root', 'originals', 'scratch'],
            'originals inside the public disk' => ['filesystems.disks.originals.root', 'public', 'kept'],
            'public disk inside the derivatives' => ['filesystems.disks.public.root', 'derivatives', 'web'],
            'originals contain the public disk' => ['filesystems.disks.originals.root', 'public', '..'],
        ];
    }

    #[DataProvider('overlappingDisks')]
    public function test_every_deleter_refuses_when_two_disks_overlap(string $setting, string $other, string $below): void
    {
        $roots = ['originals' => $this->originals(), 'public' => $this->publicDisk(), 'derivatives' => $this->derivativesDisk()];
        $base = rtrim($roots[$other]->path(''), '/');
        $root = $below === '..' ? dirname($base) : ($below === '' ? $base : $base.'/'.$below);
        @mkdir($root, 0777, true);
        config([$setting => $root]);
        // Only the disk moved: the others stay the test run's own.
        Storage::forgetDisk(explode('.', $setting)[2]);

        $this->assertNotSame([], PhotoDisks::problems());

        foreach (['photos:reconcile', 'photos:clean-temp'] as $command) {
            try {
                $this->artisan($command)->run();
                $this->fail("{$command} ran with overlapping disks.");
            } catch (\RuntimeException $refused) {
                $this->assertStringContainsString('not kept apart', $refused->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unsafePhotoFolders(): array
    {
        return ['empty' => [''], 'only a slash' => ['/'], 'dot' => ['.'], 'dot dot' => ['..'], 'absolute' => ['/var/www'], 'climbing' => ['photos/../..'], 'a dot part' => ['a/./b'], 'not text' => [null]];
    }

    #[DataProvider('unsafePhotoFolders')]
    public function test_an_unsafe_public_photo_folder_is_refused_and_nothing_on_the_public_disk_is_swept(mixed $directory): void
    {
        $this->publicDisk()->put('other/keep.txt', 'not ours');
        $this->publicDisk()->put('index.html', 'not ours either');
        config(['photos.public_directory' => $directory]);

        try {
            $this->artisan('photos:reconcile')->run();
            $this->fail('photos:reconcile ran with an unsafe public photo folder.');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('photos.public_directory must be a folder name', $refused->getMessage());
        }

        $this->assertTrue($this->publicDisk()->exists('other/keep.txt'));
        $this->assertTrue($this->publicDisk()->exists('index.html'));
    }

    public function test_reconcile_spares_a_folder_published_while_it_ran(): void
    {
        // Comes first in reconcile's pass, while its piece is a draft.
        $draft = Artwork::factory()->create();
        $late = $this->upload($this->editor, $draft);
        $photo = $this->upload($this->editor, $this->piece);
        $this->piece->publish();

        // Her piece goes on the site while reconcile works on the next
        // photograph: as it takes that one's row lock.
        $published = false;
        DB::listen(function (QueryExecuted $query) use (&$published, $photo, $draft): void {
            if (! $published && str_contains($query->sql, 'for update') && str_contains($query->sql, '`photographs`') && $query->bindings === [$photo->id]) {
                $published = true;
                $draft->refresh()->publish();
            }
        });

        $this->artisan('photos:reconcile')->assertSuccessful();

        $this->assertTrue($published);
        $this->assertCount(3, $this->publicFilesOf($late), 'Reconcile deleted the folder of a photograph published while it ran.');
        $this->assertCount(3, $this->publicFilesOf($photo));
    }

    /**
     * photos:verify and photos:reconcile print original_name, which the
     * uploader chose: a name holding console formatter tags is printed as
     * it is, not interpreted (independent review of 6a83d6a).
     */
    public function test_the_commands_print_the_uploaded_name_as_it_is(): void
    {
        $name = '<fg=black;bg=black>IMG_0001.jpg';
        $photo = $this->upload($this->editor, Artwork::factory()->create(), null, $name);
        $this->assertSame($name, $photo->original_name);
        Storage::disk('originals')->move($photo->source_path, 'moved/'.basename($photo->source_path));

        $this->artisan('photos:verify')
            ->expectsOutputToContain($name)
            ->assertFailed();

        $this->artisan('photos:reconcile')
            ->expectsOutputToContain($name)
            ->assertFailed();
    }

    public function test_the_commands_are_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->map(fn ($event) => (string) $event->command);

        foreach (['photos:reconcile', 'photos:verify', 'photos:clean-temp'] as $command) {
            $this->assertTrue($events->contains(fn (string $line) => str_contains($line, $command)), "{$command} is not scheduled.");
        }
    }

    public function test_no_code_outside_the_source_store_names_the_originals_disk(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());
            $relative = str_replace(base_path().'/', '', $file->getPathname());

            if (str_contains($code, 'photos.disks.originals') && $relative !== 'app/Photos/SourceStore.php') {
                $offenders[] = $relative;
            }
        }

        $this->assertSame([], $offenders, 'Only SourceStore opens the originals disk (and PhotoDisks, only to check it stays apart).');

        $store = new \ReflectionClass(SourceStore::class);
        $methods = array_map(fn (\ReflectionMethod $m) => $m->getName(), $store->getMethods(\ReflectionMethod::IS_PUBLIC));
        $this->assertSame([], array_values(array_filter($methods, fn (string $name) => (bool) preg_match('/delete|remove|move|put|overwrite|replace|copy/i', $name))));
        $this->assertNotNull(Photograph::class);
    }
}
