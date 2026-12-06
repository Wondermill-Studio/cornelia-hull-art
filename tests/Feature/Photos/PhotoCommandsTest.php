<?php

namespace Tests\Feature\Photos;

use App\Enums\SizesState;
use App\Models\Artwork;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\SourceStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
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
        // A public photograph gets a new address for its new files.
        $this->assertNotSame($tokenBefore, $a->refresh()->public_token);
        $this->assertCount(3, $this->publicFilesOf($a));

        $sizes = $a->sizes;
        $this->artisan('photos:regenerate', ['--all' => true])->assertSuccessful();
        $this->artisan('photos:regenerate', ['--all' => true])->assertSuccessful();

        $this->assertSame($sizes, $a->refresh()->sizes);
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
            $this->assertStringContainsString('overlaps the originals disk', $refused->getMessage());
        }

        $this->assertTrue($this->originals()->exists($photo->source_path));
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

            if (str_contains($code, 'photos.disks.originals') && ! in_array($relative, ['app/Photos/SourceStore.php', 'app/Console/Commands/CleanPhotoTemp.php'], true)) {
                $offenders[] = $relative;
            }
        }

        $this->assertSame([], $offenders, 'Only SourceStore opens the originals disk (and the clean-up, only to check it stays away).');

        $store = new \ReflectionClass(SourceStore::class);
        $methods = array_map(fn (\ReflectionMethod $m) => $m->getName(), $store->getMethods(\ReflectionMethod::IS_PUBLIC));
        $this->assertSame([], array_values(array_filter($methods, fn (string $name) => (bool) preg_match('/delete|remove|move|put|overwrite|replace|copy/i', $name))));
        $this->assertNotNull(Photograph::class);
    }
}
