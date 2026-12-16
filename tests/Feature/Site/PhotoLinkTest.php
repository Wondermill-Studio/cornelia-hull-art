<?php

namespace Tests\Feature\Site;

use App\Enums\PhotoFace;
use App\Models\Artwork;
use App\Models\Photograph;
use App\Models\User;
use App\Site\PhotoLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * A link to one photograph of a piece (D-305): "Turn it over" uses it for
 * each side, and the piece's page opens at that view.
 */
class PhotoLinkTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private Artwork $piece;

    /** @var list<Photograph> */
    private array $photos;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $user = User::factory()->administrator()->create();
        $this->piece = Artwork::factory()->create(['title' => 'Two sides']);

        foreach ([1, 2, 3] as $at) {
            $this->photos[] = tap($this->upload($user, $this->piece), fn (Photograph $photo) => $photo->forceFill(['alt_text' => "Side {$at}", 'position' => $at])->save());
        }

        $this->photos[1]->forceFill(['face' => PhotoFace::Reverse])->save();
        $this->photos[2]->forceFill(['face' => PhotoFace::Front])->save();
        $this->piece->refresh()->publish();
    }

    private function opensAt(string $address, ?int $at): void
    {
        $this->get($address)->assertOk()->assertInertia(fn (Assert $page) => $page->component('site/artwork')->where('openAt', $at)->etc());
    }

    public function test_each_side_links_to_its_own_photograph(): void
    {
        $sides = $this->get('/')->assertOk()->inertiaProps('turnItOver');

        $this->assertSame(PhotoLink::href($this->piece, $this->photos[2]), $sides['front']['href']);
        $this->opensAt($sides['front']['href'], 2);
        $this->opensAt($sides['reverse']['href'], 1);
        // The piece's own link is as it was.
        $this->opensAt($sides['href'], null);
    }

    public function test_the_link_follows_the_photograph_and_not_its_place(): void
    {
        $link = PhotoLink::href($this->piece, $this->photos[2]);

        $this->photos[2]->forceFill(['position' => 0])->save();
        $this->opensAt($link, null);
        $this->photos[2]->forceFill(['position' => 2])->save();
        $this->photos[1]->forceFill(['position' => 3])->save();
        $this->opensAt($link, 1);

        // Off the site and back: its files have other addresses, the link holds.
        $token = $this->photos[2]->refresh()->public_token;
        $this->piece->refresh()->unpublish();
        $this->get($link)->assertNotFound();
        $this->piece->refresh()->publish();
        $this->assertNotSame($token, $this->photos[2]->refresh()->public_token);
        $this->opensAt($link, 1);
    }

    public function test_a_link_that_names_no_view_opens_the_usual_one(): void
    {
        $address = '/artwork/'.$this->piece->slug;
        $link = PhotoLink::href($this->piece, $this->photos[2]);

        foreach (['?photo=', '?photo=nothing', '?photo[]=a', '?photo=3'] as $query) {
            $this->opensAt($address.$query, null);
        }

        $this->photos[2]->delete();
        $this->opensAt($link, null);
        // Search engines are told of the one address.
        $this->get($link)->assertSee('rel="canonical" href="'.url($address).'"', false);
    }
}
