<?php

namespace Tests\Feature\Photos;

use App\Enums\ActivityAction;
use App\Enums\PhotoState;
use App\Enums\SizesState;
use App\Http\Middleware\StartSession;
use App\Models\ActivityLogEntry;
use App\Models\Artwork;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\Conversion\ConversionOptions;
use App\Photos\Conversion\ConversionResult;
use App\Photos\Conversion\PhotoConverter;
use App\Photos\Upload\UploadTickets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\Support\ReadsStoredSessions;
use Tests\TestCase;

/**
 * Uploading a photograph (plan section 6, "Uploads"; project status,
 * "Required of the photograph upload"): the ticket in her session, the file
 * outside it.
 */
class PhotoUploadTest extends TestCase
{
    use ReadsStoredSessions;
    use RefreshDatabase;
    use WorksWithPhotos;

    private User $editor;

    private Artwork $draft;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
        $this->draft = Artwork::factory()->create();
    }

    public function test_a_jpeg_is_kept_byte_for_byte_recorded_and_its_sizes_made(): void
    {
        $path = $this->samples->jpegWithMetadata(600, 400, 6);
        $ticket = $this->ticketFor($this->editor, $this->draft);

        $response = $this->sendFile($ticket['ticket'], $path, 'IMG_2041.JPG')
            ->assertCreated()
            ->assertJsonPath('outcome', 'stored')
            ->assertJsonPath('replayed', false)
            ->assertJsonPath('upload_id', $ticket['upload_id'])
            ->assertJsonPath('checksum_sha256', hash_file('sha256', $path))
            ->assertJsonPath('byte_size', filesize($path))
            ->assertJsonPath('duplicates', [])
            ->assertJsonPath('photo.standing', 'live');

        $photo = Photograph::query()->findOrFail($response->json('photo.id'));
        $this->assertSame($this->draft->id, $photo->artwork_id);
        $this->assertSame(PhotoState::Live, $photo->state);
        $this->assertSame('IMG_2041.JPG', $photo->original_name);
        $this->assertSame('image/jpeg', $photo->mime_type);
        $this->assertSame(filesize($path), $photo->byte_size);
        $this->assertSame(hash_file('sha256', $path), $photo->checksum_sha256);
        // Upright size: the sample is stored on its side with flag 6.
        $this->assertSame([600, 400], [$photo->width, $photo->height]);
        $this->assertSame($this->editor->id, $photo->uploaded_by);

        // Byte for byte, metadata and all.
        $this->assertSame(file_get_contents($path), $this->originals()->get($photo->source_path));

        // The sizes were made (the test queue runs at once), with their true sizes.
        $this->assertSame(SizesState::Ready, $photo->sizes_state);
        $this->assertSame(['width' => 480, 'height' => 320], array_intersect_key($photo->sizes['thumbnail'] ?? [], ['width' => 0, 'height' => 0]));
        $this->assertSame(['width' => 600, 'height' => 400], array_intersect_key($photo->sizes['full'] ?? [], ['width' => 0, 'height' => 0]));
        $this->assertTrue($this->derivativesDisk()->exists("{$photo->id}/full.webp"));

        // A draft's photograph is not public.
        $this->assertSame([], $this->publicFiles());

        $entry = ActivityLogEntry::query()->latest('id')->firstOrFail();
        $this->assertSame(ActivityAction::PhotoAdded, $entry->action);
        $this->assertSame('Artwork', $entry->subject_type);
        $this->assertSame($this->editor->id, $entry->user_id);
    }

    public function test_png_and_webp_are_accepted_and_positions_follow_on(): void
    {
        $first = $this->upload($this->editor, $this->draft, $this->samples->pngWithAlpha());
        $second = $this->upload($this->editor, $this->draft, $this->samples->webp());

        $this->assertSame('image/png', $first->mime_type);
        $this->assertSame('image/webp', $second->mime_type);
        $this->assertSame([0, 1], [$first->position, $second->position]);
        $this->assertSame(SizesState::Ready, $second->sizes_state);
    }

    public function test_a_photograph_added_to_a_piece_on_the_site_is_staged_and_private(): void
    {
        $published = Artwork::factory()->published()->create();

        $photo = $this->upload($this->editor, $published);

        $this->assertSame(PhotoState::Staged, $photo->state);
        $this->assertSame(SizesState::Ready, $photo->sizes_state);
        $this->assertSame([], $this->publicFiles());
    }

    public function test_a_page_takes_pictures_the_same_way(): void
    {
        $page = Page::factory()->create();

        $photo = $this->upload($this->editor, $page);

        $this->assertSame($page->id, $photo->page_id);
        $this->assertNull($photo->artwork_id);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusedKinds(): array
    {
        return [
            'HEIC' => ['heic', 'heic'],
            'AVIF' => ['avif', 'avif'],
            'MP4 video' => ['mp4', 'video'],
            'QuickTime video' => ['mov', 'video'],
            'WebM video' => ['webm', 'video'],
            'TIFF' => ['tiff', 'tiff'],
            'Nikon RAW' => ['nef', 'raw'],
            'Canon RAW' => ['cr2', 'raw'],
            'Photoshop' => ['psd', 'psd'],
            'PDF' => ['pdf', 'pdf'],
            'SVG' => ['svg', 'svg'],
            'SVG named .jpg' => ['svg-bare', 'svg'],
            'GIF' => ['gif', 'gif'],
            'text named .jpg' => ['text', 'unknown'],
        ];
    }

    #[DataProvider('refusedKinds')]
    public function test_other_kinds_are_refused_with_advice_and_nothing_is_kept(string $sample, string $reason): void
    {
        $ticket = $this->ticketFor($this->editor, $this->draft);

        $this->sendFile($ticket['ticket'], $this->samples->refusedKind($sample))
            ->assertStatus(422)
            ->assertJsonPath('outcome', 'refused')
            ->assertJsonPath('reason', $reason)
            ->assertJsonPath('message', __('photos.refused.'.$reason));

        $this->assertSame(0, Photograph::withTrashed()->count());
        $this->assertSame([], $this->originals()->allFiles());
    }

    public function test_the_heic_advice_is_the_plans(): void
    {
        $this->assertStringContainsString("share it as 'Most compatible' or as a JPEG", __('photos.refused.heic'));
    }

    public function test_a_file_over_the_byte_limit_is_refused(): void
    {
        $path = $this->samples->jpeg(800, 600);
        config(['photos.upload.max_bytes' => filesize($path) - 1]);
        $ticket = $this->ticketFor($this->editor, $this->draft);

        $this->sendFile($ticket['ticket'], $path)
            ->assertStatus(422)
            ->assertJsonPath('reason', 'too_large');

        $this->assertSame([], $this->originals()->allFiles());
    }

    public function test_the_ticket_already_refuses_a_file_said_to_be_too_large(): void
    {
        $this->actingAs($this->editor)
            ->postJson($this->ownerPrefix($this->draft).'/tickets', ['upload_id' => (string) Str::uuid(), 'file_name' => 'big.jpg', 'byte_size' => 26 * 1024 * 1024])
            ->assertStatus(422)
            ->assertJsonPath('reason', 'too_large');
    }

    public function test_too_many_pixels_is_refused_from_the_header_before_anything_decodes_it(): void
    {
        // A converter that fails the test if anything asks it to decode.
        $this->app->bind(PhotoConverter::class, fn () => new PhotoConverterSpy(ConversionOptions::fromConfig()));
        PhotoConverterSpy::$decodes = 0;

        foreach ([$this->samples->jpegClaiming(9000, 9000), $this->samples->pngClaiming(9000, 9000)] as $path) {
            $ticket = $this->ticketFor($this->editor, $this->draft);

            $this->sendFile($ticket['ticket'], $path)
                ->assertStatus(422)
                ->assertJsonPath('reason', 'too_many_pixels')
                ->assertJsonPath('message', __('photos.refused.too_many_pixels', ['pixels' => '81', 'limit' => '60']));
        }

        $this->assertSame(0, PhotoConverterSpy::$decodes, 'Something decoded a file beyond the pixel limit.');
        $this->assertSame([], $this->originals()->allFiles());
    }

    public function test_a_side_longer_than_the_limit_is_refused(): void
    {
        config(['photos.upload.max_side' => 1000]);
        $ticket = $this->ticketFor($this->editor, $this->draft);

        $this->sendFile($ticket['ticket'], $this->samples->jpeg(1200, 300))
            ->assertStatus(422)
            ->assertJsonPath('reason', 'too_long');
    }

    public function test_a_file_that_does_not_decode_is_refused(): void
    {
        $cases = [
            'cut-short JPEG' => $this->samples->truncated($this->samples->jpeg(800, 600), 0.6),
            'JPEG of noise' => $this->samples->corruptJpeg(),
            'cut-short PNG' => $this->samples->truncated($this->samples->png(800, 600), 0.6),
            'cut-short WebP' => $this->samples->truncated($this->samples->webp(800, 600), 0.6),
        ];

        foreach ($cases as $label => $path) {
            $ticket = $this->ticketFor($this->editor, $this->draft);

            $this->sendFile($ticket['ticket'], $path)
                ->assertStatus(422, $label)
                ->assertJsonPath('reason', 'unreadable');
        }

        $this->assertSame(0, Photograph::withTrashed()->count());
        $this->assertSame([], $this->originals()->allFiles());
    }

    public function test_an_empty_or_missing_file_is_refused(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->draft);
        $empty = tempnam(sys_get_temp_dir(), 'empty');
        $this->assertIsString($empty);

        $this->sendFile($ticket['ticket'], $empty, 'empty.jpg')->assertStatus(422);
        $this->withHeaders([UploadTickets::HEADER => $ticket['ticket'], 'Accept' => 'application/json'])
            ->post('/uploads/photos', [])
            ->assertStatus(422)
            ->assertJsonPath('reason', 'not_sent');

        @unlink($empty);
        $this->assertSame(0, Photograph::withTrashed()->count());
    }

    public function test_a_polyglot_is_kept_as_the_image_it_is_and_its_tail_goes_nowhere_public(): void
    {
        $path = $this->samples->polyglot();
        $polyglot = $this->upload($this->editor, $this->draft, $path, 'innocent.jpg');

        // Kept byte for byte, tail included: the source is never rewritten.
        $this->assertSame(file_get_contents($path), $this->originals()->get($polyglot->source_path));
        $this->assertSame('image/jpeg', $polyglot->mime_type);

        // Its sizes are re-encoded pixels only.
        foreach (['thumbnail', 'gallery', 'full'] as $name) {
            $this->assertStringNotContainsString('<?php', (string) $this->derivativesDisk()->get("{$polyglot->id}/{$name}.webp"));
        }
    }

    public function test_the_same_file_twice_on_one_piece_is_kept_and_reported_as_a_question(): void
    {
        $path = $this->samples->jpeg();
        $first = $this->upload($this->editor, $this->draft, $path);
        $ticket = $this->ticketFor($this->editor, $this->draft);

        $this->sendFile($ticket['ticket'], $path)
            ->assertCreated()
            ->assertJsonPath('duplicates.0.id', $first->id)
            ->assertJsonPath('duplicate_question', __('photos.duplicate'));

        $this->assertSame(2, Photograph::query()->count());

        // On another piece the same file is no duplicate: a group photograph.
        $other = Artwork::factory()->create();
        $ticket = $this->ticketFor($this->editor, $other);
        $this->sendFile($ticket['ticket'], $path)->assertCreated()->assertJsonPath('duplicates', []);
    }

    public function test_sending_the_same_upload_again_makes_no_second_photograph(): void
    {
        $path = $this->samples->jpeg();
        $ticket = $this->ticketFor($this->editor, $this->draft);

        $first = $this->sendFile($ticket['ticket'], $path)->assertCreated();
        $again = $this->sendFile($ticket['ticket'], $path)
            ->assertOk()
            ->assertJsonPath('outcome', 'stored')
            ->assertJsonPath('replayed', true);

        $this->assertSame($first->json('photo.id'), $again->json('photo.id'));
        $this->assertSame(1, Photograph::withTrashed()->count());
        $this->assertCount(1, $this->originals()->allFiles());
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::PhotoAdded)->count());
    }

    public function test_a_used_upload_id_is_not_answered_with_another_pieces_photograph(): void
    {
        $path = $this->samples->jpeg();
        $first = $this->ticketFor($this->editor, $this->draft);
        $this->sendFile($first['ticket'], $path)->assertCreated();

        // The same id and the same file, but a ticket for another piece.
        $other = Artwork::factory()->create();
        $ticket = $this->ticketFor($this->editor, $other, $first['upload_id']);

        $this->sendFile($ticket['ticket'], $path)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'ticket_used')
            ->assertJsonMissingPath('photo');

        $this->assertSame(0, Photograph::withTrashed()->where('artwork_id', $other->id)->count());
        $this->assertSame(1, Photograph::withTrashed()->count());
    }

    public function test_a_second_sending_of_an_upload_still_being_received_stores_nothing(): void
    {
        config(['photos.upload.lock_wait_seconds' => 0]);
        Sleep::fake();
        $ticket = $this->ticketFor($this->editor, $this->draft);

        // The first sending holds the upload's lock while it stores the file.
        $first = Cache::lock('photo-upload:'.$ticket['upload_id'], 60);
        $this->assertTrue($first->get());

        $this->sendFile($ticket['ticket'], $this->samples->jpeg())
            ->assertStatus(409)
            ->assertJsonPath('reason', 'not_sent');

        $this->assertSame([], $this->originals()->allFiles(), 'A second source was stored beside the first sending.');
        $this->assertSame(0, Photograph::withTrashed()->count());

        // Once the first is done, sending again is answered as usual.
        $first->release();
        $this->sendFile($ticket['ticket'], $this->samples->jpeg())->assertCreated();
        $this->assertCount(1, $this->originals()->allFiles());
    }

    public function test_the_uploaded_name_is_kept_without_controls_or_invisible_characters(): void
    {
        $name = "Hare\u{0085}\u{009B}31m front\u{202E}gpj.exe\u{200B}\u{2028}\u{2066}.jpg";
        $photo = $this->upload($this->editor, $this->draft, null, $name);

        $this->assertSame('Hare31m frontgpj.exe.jpg', $photo->original_name);
    }

    public function test_a_different_file_under_a_used_upload_id_is_refused(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->draft);
        $this->sendFile($ticket['ticket'], $this->samples->jpeg(600, 400))->assertCreated();

        $this->sendFile($ticket['ticket'], $this->samples->jpeg(400, 600))
            ->assertStatus(409)
            ->assertJsonPath('reason', 'ticket_used');

        $this->assertSame(1, Photograph::withTrashed()->count());
    }

    public function test_the_status_of_an_upload_can_be_asked_before_sending_it_again(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->draft);
        $headers = [UploadTickets::HEADER => $ticket['ticket'], 'Accept' => 'application/json'];

        $this->withHeaders($headers)->get('/uploads/photos')->assertNotFound()->assertJsonPath('outcome', 'not_received');

        $stored = $this->sendFile($ticket['ticket'], $this->samples->jpeg())->assertCreated();

        $this->withHeaders($headers)->get('/uploads/photos')
            ->assertOk()
            ->assertJsonPath('outcome', 'stored')
            ->assertJsonPath('photo.id', $stored->json('photo.id'))
            ->assertJsonPath('checksum_sha256', $stored->json('checksum_sha256'));
    }

    public function test_the_upload_route_runs_without_the_session(): void
    {
        $route = Route::getRoutes()->getByName('photo-uploads.store');
        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();

        $this->assertNotContains('web', $middleware);
        $this->assertNotContains(StartSession::class, app('router')->gatherRouteMiddleware($route));

        $ticket = $this->ticketFor($this->editor, $this->draft);
        $response = $this->sendFile($ticket['ticket'], $this->samples->jpeg())->assertCreated();

        $this->assertSame([], $response->headers->getCookies(), 'The upload set a cookie.');
    }

    /**
     * The reviewed requirement: sending a file must not wait for, or hold,
     * her session's turn. Another request of hers holds the session lock
     * for the whole of this upload; the upload goes through at once, and a
     * request that does use the session is shown to be held up by it.
     */
    public function test_an_upload_goes_through_while_her_session_is_locked(): void
    {
        $this->storeSessionsInDatabase();
        $this->actingAs($this->editor);
        $sessionId = $this->get('/studio')->assertOk()->getCookie((string) config('session.cookie'))?->getValue();
        $this->assertIsString($sessionId);

        $ticket = $this->ticketFor($this->editor, $this->draft);

        $lock = Cache::lock('session:'.$sessionId, 60);
        $this->assertTrue($lock->get(), 'Another request of hers holds the session.');
        Sleep::fake(syncWithCarbon: true);

        try {
            $this->withCredentials()
                ->withCookie((string) config('session.cookie'), $sessionId)
                ->withHeaders([UploadTickets::HEADER => $ticket['ticket'], 'Accept' => 'application/json'])
                ->post('/uploads/photos', ['file' => new UploadedFile($this->samples->jpeg(), 'a.jpg', null, null, true)])
                ->assertCreated();

            Sleep::assertNeverSlept();

            // The control: a request that takes the session waits, then is told to try again.
            $this->withCredentials()
                ->withCookie((string) config('session.cookie'), $sessionId)
                ->getJson('/studio/session')
                ->assertStatus(503);
        } finally {
            $lock->release();
        }

        $this->assertSame(1, Photograph::query()->count());
    }

    public function test_an_upload_still_goes_through_after_her_session_id_changed(): void
    {
        $this->storeSessionsInDatabase();
        $ticket = $this->ticketFor($this->editor, $this->draft);

        // She signs in again in another tab, or the session is regenerated:
        // the session the ticket came from no longer exists.
        $this->app['session']->driver()->regenerate(true);
        DB::table('sessions')->delete();
        $this->app['auth']->forgetGuards();

        $this->sendFile($ticket['ticket'], $this->samples->jpeg())->assertCreated();
    }

    public function test_a_request_from_another_site_is_refused(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->draft);

        $this->withHeaders(['Origin' => 'https://elsewhere.example'])
            ->sendFile($ticket['ticket'], $this->samples->jpeg())
            ->assertForbidden();

        $this->withHeaders(['Origin' => rtrim((string) config('app.url'), '/')])
            ->sendFile($ticket['ticket'], $this->samples->jpeg())
            ->assertCreated();
    }

    public function test_uploads_are_rate_limited(): void
    {
        config(['photos.upload.uploads_per_minute' => 2]);

        for ($i = 0; $i < 2; $i++) {
            $this->withHeaders(['Accept' => 'application/json'])->post('/uploads/photos')->assertForbidden();
        }

        $this->withHeaders(['Accept' => 'application/json'])->post('/uploads/photos')->assertStatus(429);
    }

    public function test_tickets_are_rate_limited(): void
    {
        config(['photos.upload.tickets_per_minute' => 2]);

        $this->ticketFor($this->editor, $this->draft);
        $this->ticketFor($this->editor, $this->draft);

        $this->actingAs($this->editor)
            ->postJson($this->ownerPrefix($this->draft).'/tickets', ['upload_id' => (string) Str::uuid()])
            ->assertStatus(429);
    }
}

/**
 * Counts decoding; any decode in the pixel-limit test is a failure.
 */
final class PhotoConverterSpy extends PhotoConverter
{
    public static int $decodes = 0;

    public function assertDecodes(string $sourcePath, string $kind): void
    {
        self::$decodes++;
        parent::assertDecodes($sourcePath, $kind);
    }

    public function convert(string $sourcePath, string $kind, string $directory): ConversionResult
    {
        self::$decodes++;

        return parent::convert($sourcePath, $kind, $directory);
    }
}
