<?php

namespace App\Http\Controllers\Studio;

use App\Enums\SizesState;
use App\Http\Controllers\Controller;
use App\Jobs\GeneratePhotoSizes;
use App\Jobs\GenerateThumbnail;
use App\Models\Artwork;
use App\Models\ArtworkThumbnail;
use App\Models\Contracts\HasPhotographs;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\Series;
use App\Models\User;
use App\Photos\DerivativeStore;
use App\Photos\PhotoPresenter;
use App\Photos\SourceStore;
use App\Photos\Upload\UploadTickets;
use App\Saving\ArtworkForm;
use App\Saving\RecordSaver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The studio's photo routes for a piece (/studio/artwork/{artwork}/photos…)
 * a made-to-order series (/studio/made-to-order/{series}/photos…) and a
 * page (/studio/pages/{page}/photos…), work package 6. Signed-in
 * staff only, through the studio group, each route naming the permission
 * for its kind of record (routes/studio.php).
 *
 * Every answer is JSON except the two file routes:
 * - source(): the source photograph as uploaded, as a download;
 * - size(): one generated size, for the studio's own tiles.
 * Neither is ever a public address; both send `nosniff` and their own
 * content type, decided at upload from the file's bytes.
 *
 * Nothing here arranges, describes, removes, restores or replaces a
 * photograph: every such change travels in the piece's or page's own save
 * (App\Saving\ArtworkForm, App\Saving\PageForm), so one on the site changes
 * only at Save (D-129, D-133). The only writes are the upload ticket,
 * tryAgain(), which makes the sizes again, and thumbnailTryAgain(), which
 * makes a piece's authored thumbnail again; neither changes anything she
 * arranged.
 *
 * Uploading is two steps: ticket() here, in her session, then the file to
 * App\Http\Controllers\PhotoUploadController, outside it.
 */
class PhotoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->json(PhotoPresenter::all($this->owner($request)));
    }

    public function show(Request $request): JsonResponse
    {
        $owner = $this->owner($request);

        return $this->json(['photo' => PhotoPresenter::present($owner, $this->photo($request, $owner))]);
    }

    /**
     * A ticket for sending one file (UploadTickets). The browser chooses the
     * upload id and keeps it for every retry of that file.
     */
    public function ticket(Request $request, UploadTickets $tickets): JsonResponse
    {
        if ($someoneElse = $this->forSomeoneElse($request)) {
            return $someoneElse;
        }

        $owner = $this->owner($request);
        $validator = Validator::make($request->all(), [
            'upload_id' => ['required', 'string', 'uuid'],
            'file_name' => ['nullable', 'string', 'max:255'],
            'byte_size' => ['nullable', 'integer', 'min:0'],
        ]);

        if ($validator->fails()) {
            return $this->json(['outcome' => 'invalid', 'message' => 'The upload could not be prepared.', 'errors' => $validator->errors()->toArray()], 422);
        }

        $maxBytes = (int) config('photos.upload.max_bytes');

        // Said at once, before she waits for a file that would be refused.
        if ($request->integer('byte_size') > $maxBytes) {
            return $this->json([
                'outcome' => 'refused',
                'reason' => 'too_large',
                'message' => (string) __('photos.refused.too_large', [
                    'size' => Number::fileSize($request->integer('byte_size'), precision: 1),
                    'limit' => Number::fileSize($maxBytes),
                ]),
            ], 422);
        }

        /** @var User $user */
        $user = $request->user();
        $issued = $tickets->issue($user, $owner, Str::lower($request->string('upload_id')->toString()));

        return $this->json([
            'ticket' => $issued['ticket'],
            'header' => UploadTickets::HEADER,
            'upload_url' => route('photo-uploads.store'),
            'status_url' => route('photo-uploads.status'),
            'expires_at' => $issued['expires_at']->toIso8601String(),
            'max_bytes' => $maxBytes,
        ]);
    }

    /**
     * "Try again" after the sizes could not be made, or after new sizes
     * could not be made and the earlier ones were kept. Changes nothing she
     * arranged, so it needs no version.
     */
    public function tryAgain(Request $request): JsonResponse
    {
        if ($someoneElse = $this->forSomeoneElse($request)) {
            return $someoneElse;
        }

        $owner = $this->owner($request);
        $photo = $this->photo($request, $owner);

        if ($photo->sizes_state !== SizesState::Failed && $photo->sizes_error === null) {
            return $this->json(['outcome' => 'invalid', 'message' => (string) __('photos.refusals.not_failed'), 'errors' => []], 422);
        }

        GeneratePhotoSizes::queueFor($photo);

        return $this->json(['outcome' => 'saved', 'photo' => PhotoPresenter::present($owner, $photo->refresh())]);
    }

    /**
     * How a piece's authored thumbnail stands (ArtworkForm::thumbnailState()),
     * for the thumbnail field while its files are being made.
     */
    public function thumbnail(Request $request): JsonResponse
    {
        return $this->json(['thumbnail_state' => ArtworkForm::thumbnailState($this->piece($request))]);
    }

    /**
     * "Try again" after a thumbnail's files could not be made. Changes
     * nothing she chose, so it needs no version.
     */
    public function thumbnailTryAgain(Request $request): JsonResponse
    {
        if ($someoneElse = $this->forSomeoneElse($request)) {
            return $someoneElse;
        }

        $piece = $this->piece($request);
        $thumbnail = ArtworkThumbnail::query()->where('artwork_id', $piece->id)->first();

        if ($thumbnail === null || $thumbnail->render_error === null) {
            return $this->json(['outcome' => 'invalid', 'message' => (string) __('photos.thumbnail.not_failed'), 'errors' => []], 422);
        }

        GenerateThumbnail::queueFor($thumbnail);

        return $this->json(['outcome' => 'saved', 'thumbnail_state' => ArtworkForm::thumbnailState($piece)]);
    }

    private function piece(Request $request): Artwork
    {
        $id = $request->route('artwork');

        return Artwork::query()->whereKey(is_string($id) ? (int) $id : 0)->firstOrFail();
    }

    /**
     * The source photograph exactly as uploaded, as a download.
     */
    public function source(Request $request, SourceStore $sources): StreamedResponse|JsonResponse
    {
        $photo = $this->photo($request, $this->owner($request));
        $stream = $sources->readStream($photo);

        if ($stream === null) {
            return $this->json(['message' => 'The source photograph is missing.'], 404);
        }

        // The length of the file being sent, not the one recorded at upload:
        // were they ever to differ, a wrong length would cut the download
        // short or leave it hanging. (photos:verify reports the difference.)
        $stat = fstat($stream);
        $length = is_array($stat) ? (int) $stat['size'] : $sources->disk()->size($photo->source_path);

        return $this->file($stream, $photo->mime_type, $length, HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $photo->original_name,
            Str::ascii($photo->original_name) !== '' ? (string) preg_replace('/[^\x20-\x7E]|[\/\\\\%"]/', '_', Str::ascii($photo->original_name)) : 'photo.'.$photo->sourceExtension(),
        ), 'private, no-store');
    }

    /**
     * One generated size, private to the studio.
     */
    public function size(Request $request, DerivativeStore $derivatives): StreamedResponse|JsonResponse
    {
        $photo = $this->photo($request, $this->owner($request));
        $name = (string) $request->route('size');

        if (! in_array($name, DerivativeStore::names(), true) || ! $derivatives->exists($photo, $name)) {
            return $this->json(['message' => (string) __('photos.refusals.missing_size')], 404);
        }

        $path = $derivatives->path($photo, $name);
        $stream = $derivatives->disk()->readStream($path);

        if (! is_resource($stream)) {
            return $this->json(['message' => (string) __('photos.refusals.missing_size')], 404);
        }

        return $this->file($stream, 'image/webp', $derivatives->disk()->size($path), HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_INLINE,
            $name.'.webp',
        ), 'private, max-age=600');
    }

    /**
     * The piece, series or page in the address. One in the trash is not found:
     * restore it first.
     */
    private function owner(Request $request): Model&HasPhotographs
    {
        $route = $request->route();
        $artwork = $route?->parameter('artwork');

        if (is_string($artwork)) {
            return Artwork::query()->whereKey((int) $artwork)->firstOrFail();
        }

        $series = $route?->parameter('series');

        if (is_string($series)) {
            return Series::query()->whereKey((int) $series)->firstOrFail();
        }

        $page = $route?->parameter('page');

        return Page::query()->whereKey(is_string($page) ? (int) $page : 0)->firstOrFail();
    }

    /**
     * The photograph in the address, which must belong to that piece or page,
     * removed or not.
     */
    private function photo(Request $request, Model&HasPhotographs $owner): Photograph
    {
        $id = $request->route('photo');

        return Photograph::withTrashed()->of($owner)->whereKey(is_string($id) ? (int) $id : 0)->firstOrFail();
    }

    /**
     * @param  resource  $stream
     */
    private function file($stream, string $contentType, int $length, string $disposition, string $cacheControl): StreamedResponse
    {
        return new StreamedResponse(function () use ($stream): void {
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) $length,
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => $cacheControl,
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    private function forSomeoneElse(Request $request): ?JsonResponse
    {
        $for = $request->header(RecordSaver::USER_HEADER);

        if ($for === null || $for === (string) $request->user()?->getAuthIdentifier()) {
            return null;
        }

        return $this->json(['outcome' => 'other_user', 'message' => 'Someone else is signed in now.'], 403);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
