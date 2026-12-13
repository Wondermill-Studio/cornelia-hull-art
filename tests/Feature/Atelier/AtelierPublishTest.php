<?php

namespace Tests\Feature\Atelier;

use App\Atelier\CatalogPublication;
use App\Enums\ActivityAction;
use App\Enums\ListingStatus;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Photograph;
use App\Photos\PhotoPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * `php artisan atelier:publish`: which drafts it lists as ready, that it
 * publishes exactly those once the site's name is given, and that the
 * public photo copies are made, checked, and completed by the next run
 * if one stopped in between.
 */
class AtelierPublishTest extends AtelierTestCase
{
    public function test_it_publishes_the_complete_drafts_with_their_public_copies(): void
    {
        $this->import(self::example('good/first'));

        [$code, $output] = $this->publish();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('This site is: development', $output);
        $this->assertStringContainsString('To be published: 4', $output);
        $this->assertStringContainsString('ART-0001, ART-0002, ART-0003, ART-0005', $output);
        $this->assertStringContainsString('Published: 4.', $output);

        $stone = $this->piece('ART-0001');
        $this->assertSame(ListingStatus::Published, $stone?->status);
        $this->assertSame('example-stone', $stone->slug);
        $this->assertNotNull($stone->published_at);
        $this->assertNull($stone->last_save_id);

        foreach (Photograph::query()->get() as $photo) {
            foreach (array_keys((array) $photo->sizes) as $size) {
                $this->assertTrue(Storage::disk('public')->exists(app(PhotoPublisher::class)->publicPath($photo->public_token, $size)));
            }
        }

        $log = ActivityLogEntry::query()->where('action', ActivityAction::Published)->pluck('summary')->all();
        $this->assertCount(4, $log);
        $this->assertContains('ART-0005, from Atelier Catalog', $log);

        // A second run finds nothing left, and checks the four on the site.
        [$code, $output] = $this->publish();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('already on the site: 4', $output);
        $this->assertStringContainsString('Nothing to publish.', $output);
    }

    public function test_nothing_is_published_until_the_sites_name_is_given(): void
    {
        $this->import(self::example('good/first'));

        [$code, $output] = $this->publish([]);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('To be published: 4', $output);
        $this->assertStringContainsString('Nothing was published', $output);

        [$code] = $this->publish(['--site' => 'production']);
        $this->assertSame(1, $code);

        $this->assertSame(0, Artwork::query()->published()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_name_is_typed_in_when_someone_is_there(): void
    {
        $this->import(self::example('good/first'));

        $this->artisan('atelier:publish')
            ->expectsQuestion("Type this site's name to publish these 4 pieces", 'staging')
            ->assertExitCode(1);
        $this->assertSame(0, Artwork::query()->published()->count());

        $this->artisan('atelier:publish')
            ->expectsQuestion("Type this site's name to publish these 4 pieces", 'development')
            ->assertExitCode(0);
        $this->assertSame(4, Artwork::query()->published()->count());
    }

    public function test_pieces_named_with_except_are_left_out(): void
    {
        $this->import(self::example('good/first'));

        [$code, $output] = $this->publish(['--site' => 'development', '--except' => 'ART-0002, ART-0005']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('ART-0002: left out with --except', $output);
        $this->assertStringContainsString('Published: 2.', $output);
        $this->assertSame(ListingStatus::Draft, $this->piece('ART-0002')?->status);
        $this->assertSame(ListingStatus::Draft, $this->piece('ART-0005')?->status);
        $this->assertSame(ListingStatus::Published, $this->piece('ART-0003')?->status);

        // A number that is not waiting, or not a number, publishes nothing.
        [$code, $output] = $this->publish(['--site' => 'development', '--except' => 'ART-0099']);
        $this->assertSame(1, $code, $output);
        $this->assertSame(ListingStatus::Draft, $this->piece('ART-0002')?->status);

        [$code] = $this->publish(['--site' => 'development', '--except' => 'the stone']);
        $this->assertSame(2, $code);
    }

    public function test_drafts_that_are_not_ready_are_listed_with_the_reason(): void
    {
        $this->import(self::example('good/first'));

        // No record: a piece that carries Atelier's mark but that no package made here.
        $unknown = Artwork::factory()->create(['title' => 'From nowhere']);
        $unknown->forceFill(['source_ref' => 'atelier:'.str_repeat('9', 32)])->save();

        // A photo whose sizes are waiting.
        $waiting = $this->piece('ART-0002')?->photographs()->sole();
        DB::table('photographs')->where('id', $waiting?->id)->update(['sizes_state' => 'pending']);

        // The studio's rules: every photo needs its description.
        $silent = $this->piece('ART-0003')?->photographs()->sole();
        DB::table('photographs')->where('id', $silent?->id)->update(['alt_text' => null]);

        // In the trash: not listed at all.
        $this->piece('ART-0005')?->delete();

        [$code, $output] = $this->publish();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('no package recorded making it', $output);
        $this->assertStringContainsString('ART-0002: a photo is not prepared yet', $output);
        $this->assertStringContainsString("ART-0003: the studio's publishing rules ask for more (photos)", $output);
        $this->assertStringNotContainsString('ART-0005', $output);
        $this->assertStringContainsString('Published: 1.', $output);
        $this->assertSame(['ART-0001'], [$this->piece('ART-0001')?->isOnSite() ? 'ART-0001' : null]);
        $this->assertSame(1, Artwork::query()->published()->count());
    }

    public function test_a_complete_draft_improved_in_the_studio_is_published_too(): void
    {
        $this->import(self::example('good/first'));
        $stone = $this->piece('ART-0001');
        $stone->forceFill(['title' => 'Her title for it'])->save();
        $this->saveInStudio($stone);

        // A later package leaves it alone, and its record of being complete stands.
        $this->import(self::example('good/later'));

        [$code, $output] = $this->publish();

        $this->assertSame(0, $code, $output);
        $stone = $this->piece('ART-0001');
        $this->assertSame(ListingStatus::Published, $stone?->status);
        $this->assertSame('her-title-for-it', $stone->slug);
        $this->assertSame(2, $stone->photographs()->count());
    }

    public function test_a_piece_that_changed_since_it_was_listed_is_skipped(): void
    {
        $this->import(self::example('good/first'));
        $publication = app(CatalogPublication::class);
        $listed = collect($publication->candidates())->keyBy('number');

        // Saved in the studio after the list was shown.
        $this->piece('ART-0001')?->forceFill(['title' => 'Changed meanwhile'])->save();

        $this->assertSame('changed', $publication->publish($listed['ART-0001']));
        $this->assertSame(ListingStatus::Draft, $this->piece('ART-0001')?->status);
        $this->assertNull($this->piece('ART-0001')?->slug);

        $this->assertSame('published', $publication->publish($listed['ART-0002']));

        // Asked twice: the second time it is no longer as listed.
        $this->assertSame('changed', $publication->publish($listed['ART-0002']));
    }

    public function test_a_run_that_stopped_before_the_photo_copies_is_completed_by_the_next(): void
    {
        $this->import(self::example('good/first'));
        $this->publish();

        // As if it had stopped between publishing and copying.
        Storage::disk('public')->deleteDirectory(PhotoPublisher::directory());
        $this->assertSame([], Storage::disk('public')->allFiles());

        [$code, $output] = $this->publish();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('already on the site: 4', $output);

        foreach (Photograph::query()->get() as $photo) {
            $this->assertNotEmpty($photo->sizes);

            foreach (array_keys((array) $photo->sizes) as $size) {
                $this->assertTrue(Storage::disk('public')->exists(app(PhotoPublisher::class)->publicPath($photo->public_token, $size)));
            }
        }
    }

    public function test_the_wrong_site_publishes_nothing(): void
    {
        $this->import(self::example('good/first'));
        $this->becomeSite('production');
        config(['site.target' => 'staging']);

        [$code, $output] = $this->publish(['--site' => 'staging']);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('marked as "production"', $output);
        $this->assertSame(0, Artwork::query()->published()->count());
    }
}
