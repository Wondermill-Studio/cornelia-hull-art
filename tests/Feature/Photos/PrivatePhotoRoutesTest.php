<?php

namespace Tests\Feature\Photos;

use App\Models\Artwork;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * The private ways to a photograph: her source download and the studio's
 * own view of the sizes. Signed-in, permitted people only; the exact file
 * of that photograph of that piece; served so a browser can only ever
 * treat it as the image it is.
 */
class PrivatePhotoRoutesTest extends TestCase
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

    public function test_the_source_downloads_byte_for_byte_with_its_own_name(): void
    {
        $path = $this->samples->jpegWithMetadata();
        $photo = $this->upload($this->editor, $this->piece, $path, 'Hare, front "final".JPG');

        $response = $this->actingAs($this->editor)->get("/studio/artwork/{$this->piece->id}/photos/{$photo->id}/source");

        $response->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Content-Length', (string) filesize($path))
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString("filename*=utf-8''Hare%2C%20front%20%22final%22.JPG", (string) $response->headers->get('Content-Disposition'));
        $this->assertSame(file_get_contents($path), $response->streamedContent());
    }

    public function test_the_download_says_the_length_of_the_file_it_sends(): void
    {
        $path = $this->samples->jpeg();
        $photo = $this->upload($this->editor, $this->piece, $path);
        // Were the record ever to disagree with the file (photos:verify reports it).
        Photograph::query()->whereKey($photo->id)->update(['byte_size' => 12]);

        $response = $this->actingAs($this->editor)->get("/studio/artwork/{$this->piece->id}/photos/{$photo->id}/source");

        $response->assertOk()->assertHeader('Content-Length', (string) filesize($path));
        $this->assertSame(file_get_contents($path), $response->streamedContent());
    }

    public function test_each_size_is_served_as_webp_and_nothing_else(): void
    {
        $photo = $this->upload($this->editor, $this->piece);

        foreach (['thumbnail', 'gallery', 'full'] as $size) {
            $response = $this->actingAs($this->editor)->get("/studio/artwork/{$this->piece->id}/photos/{$photo->id}/sizes/{$size}");

            $response->assertOk()
                ->assertHeader('Content-Type', 'image/webp')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
            $this->assertSame($this->derivativesDisk()->get("{$photo->id}/{$size}.webp"), $response->streamedContent());
        }
    }

    public function test_no_name_in_the_address_reaches_another_file(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $base = "/studio/artwork/{$this->piece->id}/photos/{$photo->id}/sizes/";

        foreach (['huge', 'full.webp', '..%2F..%2Fphoto-originals', '..%2Ffull', '%2E%2E', 'full%00', 'FULL'] as $size) {
            $status = $this->actingAs($this->editor)->get($base.$size)->status();
            $this->assertContains($status, [404], "{$size} gave {$status}.");
        }

        foreach (['../../source', '..%2F..%2F'.$photo->id.'%2Fsource', '1%2F..%2F'.$photo->id] as $photoPart) {
            $status = $this->actingAs($this->editor)->get("/studio/artwork/{$this->piece->id}/photos/{$photoPart}/source")->status();
            $this->assertContains($status, [404], "{$photoPart} gave {$status}.");
        }
    }

    public function test_a_photograph_of_another_piece_is_not_served_through_this_one(): void
    {
        $other = Artwork::factory()->create();
        $theirs = $this->upload($this->editor, $other);
        $page = Page::factory()->create();

        $this->actingAs($this->editor)->get("/studio/artwork/{$this->piece->id}/photos/{$theirs->id}/source")->assertNotFound();
        $this->actingAs($this->editor)->get("/studio/artwork/{$this->piece->id}/photos/{$theirs->id}/sizes/full")->assertNotFound();
        $this->actingAs($this->editor)->get("/studio/pages/{$page->id}/photos/{$theirs->id}/source")->assertNotFound();
        $this->actingAs($this->editor)->get("/studio/artwork/{$other->id}/photos/{$theirs->id}/source")->assertOk();
    }

    public function test_a_removed_photograph_can_still_be_downloaded_but_not_through_a_trashed_piece(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $photo->delete();

        $this->actingAs($this->editor)->get("/studio/artwork/{$this->piece->id}/photos/{$photo->id}/source")->assertOk();

        $this->piece->delete();
        $this->actingAs($this->editor)->get("/studio/artwork/{$this->piece->id}/photos/{$photo->id}/source")->assertNotFound();
    }

    public function test_a_size_not_made_yet_is_not_found(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $this->derivativesDisk()->deleteDirectory((string) $photo->id);

        $this->actingAs($this->editor)->get("/studio/artwork/{$this->piece->id}/photos/{$photo->id}/sizes/full")->assertNotFound();
    }

    public function test_signed_out_and_unpermitted_people_get_nothing(): void
    {
        $photo = $this->upload($this->editor, $this->piece);
        $urls = [
            "/studio/artwork/{$this->piece->id}/photos",
            "/studio/artwork/{$this->piece->id}/photos/{$photo->id}",
            "/studio/artwork/{$this->piece->id}/photos/{$photo->id}/source",
            "/studio/artwork/{$this->piece->id}/photos/{$photo->id}/sizes/full",
        ];

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->flushHeaders();

        foreach ($urls as $url) {
            $this->get($url)->assertRedirect();
            $this->getJson($url)->assertUnauthorized();
        }

        $nobody = User::factory()->create();
        $disabled = User::factory()->editor()->disabled()->create();

        foreach ($urls as $url) {
            $this->actingAs($nobody)->getJson($url)->assertForbidden();
            $this->assertContains($this->actingAs($disabled)->getJson($url)->status(), [401, 403, 302]);
        }

        foreach ([User::factory()->owner()->create(), User::factory()->administrator()->create(), $this->editor] as $allowed) {
            foreach ($urls as $url) {
                $this->actingAs($allowed)->get($url)->assertOk();
            }
        }
    }

    public function test_photo_json_is_never_cached_and_never_sniffed(): void
    {
        $photo = $this->upload($this->editor, $this->piece);

        $response = $this->actingAs($this->editor)->getJson("/studio/artwork/{$this->piece->id}/photos/{$photo->id}");

        $response->assertOk()->assertJsonPath('photo.id', $photo->id);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(
            route('studio.artwork.photos.source', ['artwork' => $this->piece->id, 'photo' => $photo->id]),
            $response->json('photo.source_url'),
        );
        $this->assertStringNotContainsString((string) $photo->source_path, (string) $response->getContent());
        $this->assertStringNotContainsString((string) $photo->public_token, (string) $response->getContent());
    }
}
