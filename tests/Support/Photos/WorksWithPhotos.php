<?php

namespace Tests\Support\Photos;

use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\PhotoPublisher;
use App\Photos\Upload\UploadTickets;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * For photo tests: the four photo disks faked (isolated folders of the
 * test run, never the real storage), synthetic sample photographs, and
 * uploads through the real two steps (ticket in the session, file outside
 * it).
 *
 * @mixin TestCase
 */
trait WorksWithPhotos
{
    protected SyntheticPhotos $samples;

    protected function setUpPhotos(): void
    {
        foreach (['originals', 'derivatives', 'public', 'temp'] as $disk) {
            Storage::fake((string) config("photos.disks.{$disk}"));
        }

        $this->samples = new SyntheticPhotos;
        $this->beforeApplicationDestroyed(fn () => $this->samples->cleanUp());
    }

    protected function originals(): Filesystem
    {
        return Storage::disk((string) config('photos.disks.originals'));
    }

    protected function derivativesDisk(): Filesystem
    {
        return Storage::disk((string) config('photos.disks.derivatives'));
    }

    protected function publicDisk(): Filesystem
    {
        return Storage::disk((string) config('photos.disks.public'));
    }

    protected function ownerPrefix(Model&HasPhotographs $owner): string
    {
        return match ($owner->photoOwnerKind()) {
            'artwork' => "/studio/artwork/{$owner->getKey()}/photos",
            'series' => "/studio/made-to-order/{$owner->getKey()}/photos",
            default => "/studio/pages/{$owner->getKey()}/photos",
        };
    }

    /**
     * Step one, in her session: a ticket for one upload.
     *
     * @return array{ticket: string, upload_id: string}
     */
    protected function ticketFor(User $user, Model&HasPhotographs $owner, ?string $uploadId = null): array
    {
        $uploadId ??= (string) Str::uuid();
        $response = $this->actingAs($user)
            ->postJson($this->ownerPrefix($owner).'/tickets', ['upload_id' => $uploadId, 'file_name' => 'x.jpg', 'byte_size' => 1000])
            ->assertOk();

        return ['ticket' => (string) $response->json('ticket'), 'upload_id' => $uploadId];
    }

    /**
     * Step two, outside the session: the file with the ticket.
     */
    protected function sendFile(string $ticket, string $path, ?string $name = null): TestResponse
    {
        // A request with no session cookie at all, as the browser's fetch
        // to this route would carry nothing it needs.
        $this->app['auth']->forgetGuards();

        return $this->withHeaders([UploadTickets::HEADER => $ticket, 'Accept' => 'application/json'])
            ->post('/uploads/photos', ['file' => new UploadedFile($path, $name ?? basename($path), null, null, true)]);
    }

    /**
     * Both steps; asserts the photograph was stored and returns it.
     */
    protected function upload(User $user, Model&HasPhotographs $owner, ?string $path = null, ?string $name = null): Photograph
    {
        $ticket = $this->ticketFor($user, $owner);
        $response = $this->sendFile($ticket['ticket'], $path ?? $this->samples->jpeg(), $name);
        $response->assertCreated()->assertJsonPath('outcome', 'stored');

        return Photograph::withTrashed()->findOrFail((int) $response->json('photo.id'));
    }

    /**
     * Every file on the public disk under the photo folder.
     *
     * @return list<string>
     */
    protected function publicFiles(): array
    {
        return array_values($this->publicDisk()->allFiles(PhotoPublisher::directory()));
    }

    /**
     * @return list<string>
     */
    protected function publicFilesOf(Photograph $photo): array
    {
        return array_values($this->publicDisk()->allFiles(PhotoPublisher::directory().'/'.$photo->refresh()->public_token));
    }

    protected function sourceChecksum(Photograph $photo): ?string
    {
        $disk = $this->originals();

        return $disk->exists($photo->source_path) ? hash('sha256', (string) $disk->get($photo->source_path)) : null;
    }
}
