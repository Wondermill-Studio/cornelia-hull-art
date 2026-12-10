<?php

namespace Tests\Feature\Studio;

use App\Enums\PhotoState;
use App\Models\Artwork;
use App\Models\User;
use App\Support\Studio\ViewOnSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * "View on site" in the editor: the piece's public address when visitors can
 * see it (PublicCatalog's rule), and otherwise no address and the reason.
 * There is no preview of a piece that is not public, so nothing unpublished
 * is reachable through it.
 */
class ViewOnSiteTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
    }

    private function pieceWithPhoto(string $title = 'Sleeping fox'): Artwork
    {
        $piece = Artwork::factory()->create(['title' => $title]);
        $this->upload($this->editor, $piece)->forceFill(['alt_text' => 'A fox asleep on a stone'])->save();

        return $piece->refresh();
    }

    public function test_a_piece_visitors_can_see_has_its_public_address(): void
    {
        $piece = $this->pieceWithPhoto()->publish();

        $this->assertSame(['url' => url('/artwork/'.$piece->slug), 'reason' => null], ViewOnSite::of($piece));
        $this->actingAs($this->editor)->get("/studio/artwork/{$piece->id}/edit")->assertInertia(fn (Assert $page) => $page
            ->where('piece.site.url', url('/artwork/'.$piece->slug))
            ->where('piece.site.reason', null));

        // And that address is the page visitors get.
        auth()->logout();
        $this->get('/artwork/'.$piece->slug)->assertOk();
    }

    public function test_a_draft_a_hidden_piece_and_one_in_the_trash_have_no_address_and_say_why(): void
    {
        $draft = $this->pieceWithPhoto('Draft');
        // Taken off the site: it has an address, which is not given out.
        $unpublished = $this->pieceWithPhoto('Taken off');
        $unpublished->publish()->unpublish();
        $hidden = $this->pieceWithPhoto('Hidden');
        $hidden->publish()->archive();
        $trashed = $this->pieceWithPhoto('Trashed');
        $trashed->publish();
        $trashed->delete();

        $this->assertSame(['url' => null, 'reason' => 'Not on your site yet.'], ViewOnSite::of($draft));
        $this->assertSame(['url' => null, 'reason' => 'Not on your site yet.'], ViewOnSite::of($unpublished->refresh()));
        $this->assertSame(['url' => null, 'reason' => 'Hidden from your site.'], ViewOnSite::of($hidden->refresh()));
        $this->assertSame(['url' => null, 'reason' => 'In the trash, so not on your site.'], ViewOnSite::of($trashed->refresh()));

        $this->actingAs($this->editor)->get("/studio/artwork/{$hidden->id}/edit")->assertInertia(fn (Assert $page) => $page
            ->where('piece.site', ['url' => null, 'reason' => 'Hidden from your site.']));
        $this->get("/studio/artwork/{$draft->id}/add?step=review")->assertInertia(fn (Assert $page) => $page
            ->where('piece.site.url', null));

        // None of them is a public page, signed in or not.
        foreach ([$unpublished, $hidden, $trashed] as $piece) {
            $this->get('/artwork/'.$piece->slug)->assertNotFound();
        }
    }

    public function test_a_piece_on_the_site_without_a_photo_visitors_can_see_has_no_address(): void
    {
        // On the site with no photograph at all.
        $bare = Artwork::factory()->published()->create();
        // On the site, its only photograph still waiting for Save (staged).
        $staged = Artwork::factory()->published()->create();
        $this->upload($this->editor, $staged);

        $this->assertSame(PhotoState::Staged, $staged->photographs()->sole()->state);

        foreach ([$bare, $staged] as $piece) {
            $this->assertSame(
                ['url' => null, 'reason' => 'Visitors cannot see it yet: it needs a photo that is ready.'],
                ViewOnSite::of($piece->refresh()),
            );
            $this->get('/artwork/'.$piece->slug)->assertNotFound();
        }
    }

    public function test_every_save_answers_with_where_the_piece_now_is(): void
    {
        $piece = $this->pieceWithPhoto();

        $this->actingAs($this->editor)
            ->postJson("/studio/artwork/{$piece->id}/publish", ['lock_version' => $piece->lock_version])
            ->assertOk()
            ->assertJsonPath('record.site.url', url('/artwork/'.$piece->refresh()->slug));

        $this->postJson("/studio/artwork/{$piece->id}/archive", ['lock_version' => $piece->lock_version])
            ->assertOk()
            ->assertJsonPath('record.site', ['url' => null, 'reason' => 'Hidden from your site.']);
    }
}
