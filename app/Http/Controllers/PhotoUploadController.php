<?php

namespace App\Http\Controllers;

use App\Actions\Photos\ReceivePhoto;
use App\Models\Photograph;
use App\Photos\PhotoPresenter;
use App\Photos\Upload\TicketRefused;
use App\Photos\Upload\UploadRefused;
use App\Photos\Upload\UploadTickets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * Receives photograph files outside the session (routes/uploads.php).
 *
 * No session is started for these routes, so a file being sent never holds
 * her session's turn (D-111) and nothing here depends on her session id:
 * the upload ticket in the X-Upload-Ticket header is the whole of the
 * authority, checked afresh on arrival (UploadTickets::verify). No cookie
 * is read, so a request forged from another site carries no authority, and
 * a custom header cannot be sent cross-site without the browser asking this
 * site first, which it never agrees to. A request that names an Origin must
 * name this site's.
 *
 * | Status | outcome        | Meaning                                                                     |
 * | ------ | -------------- | --------------------------------------------------------------------------- |
 * | 201    | stored         | This file is now a photograph of the piece. `photo`, `checksum_sha256`,       |
 * |        |                | `byte_size`, `upload_id` confirm which; `duplicates` lists the same file      |
 * |        |                | already on the piece, for the studio to ask about                            |
 * | 200    | stored         | The same, for a retry of an upload already received (`replayed: true`)       |
 * | 422    | refused        | Not accepted; `reason` and `message` in her words. Nothing stored            |
 * | 409    | refused        | This upload id was already used for another file                            |
 * | 403    | ticket_refused | The ticket is wrong, expired, or she may no longer do this: get a new one   |
 * | 413    |                | Larger than the server takes at all (PHP's post_max_size)                    |
 * | 429    |                | Too many uploads at once; wait and try again                                 |
 */
class PhotoUploadController extends Controller
{
    public function store(Request $request, UploadTickets $tickets, ReceivePhoto $receive): JsonResponse
    {
        if ($refused = $this->foreignOrigin($request)) {
            return $refused;
        }

        try {
            $claims = $tickets->verify($request->header(UploadTickets::HEADER));
        } catch (TicketRefused $refused) {
            return $this->ticketRefused($refused);
        }

        $file = $request->file('file');

        try {
            $received = $receive($claims, $file instanceof UploadedFile ? $file : null);
        } catch (UploadRefused $refused) {
            return $this->json([
                'outcome' => 'refused',
                'reason' => $refused->reason,
                'message' => $refused->getMessage(),
                'upload_id' => $claims->uploadId,
            ], $refused->status);
        }

        $photo = $received->photo;

        return $this->json([
            'outcome' => 'stored',
            'replayed' => $received->replayed,
            'upload_id' => $photo->upload_id,
            'checksum_sha256' => $photo->checksum_sha256,
            'byte_size' => $photo->byte_size,
            'photo' => PhotoPresenter::present($claims->owner, $photo),
            'duplicates' => $received->duplicates->map(fn (Photograph $duplicate) => [
                'id' => $duplicate->id,
                'standing' => $duplicate->standing(),
                'label' => $duplicate->label,
            ])->values()->all(),
            'duplicate_question' => $received->duplicates->isNotEmpty() ? (string) __('photos.duplicate') : null,
        ], $received->replayed ? 200 : 201);
    }

    /**
     * Whether the upload of a ticket has arrived: for a retry after a lost
     * answer, before sending the whole file again.
     */
    public function status(Request $request, UploadTickets $tickets): JsonResponse
    {
        if ($refused = $this->foreignOrigin($request)) {
            return $refused;
        }

        try {
            $claims = $tickets->verify($request->header(UploadTickets::HEADER));
        } catch (TicketRefused $refused) {
            return $this->ticketRefused($refused);
        }

        $photo = Photograph::withTrashed()->of($claims->owner)->where('upload_id', $claims->uploadId)->first();

        if ($photo === null) {
            return $this->json(['outcome' => 'not_received', 'upload_id' => $claims->uploadId], 404);
        }

        return $this->json([
            'outcome' => 'stored',
            'replayed' => true,
            'upload_id' => $photo->upload_id,
            'checksum_sha256' => $photo->checksum_sha256,
            'byte_size' => $photo->byte_size,
            'photo' => PhotoPresenter::present($claims->owner, $photo),
            'duplicates' => [],
            'duplicate_question' => null,
        ]);
    }

    private function foreignOrigin(Request $request): ?JsonResponse
    {
        $origin = $request->headers->get('Origin');

        if ($origin === null || $origin === '') {
            return null;
        }

        $site = parse_url((string) config('app.url'));
        $expected = ($site['scheme'] ?? '').'://'.($site['host'] ?? '').(isset($site['port']) ? ':'.$site['port'] : '');

        if (strcasecmp(rtrim($origin, '/'), $expected) === 0) {
            return null;
        }

        return $this->json(['outcome' => 'ticket_refused', 'reason' => 'ticket', 'message' => (string) __('photos.refused.ticket')], 403);
    }

    private function ticketRefused(TicketRefused $refused): JsonResponse
    {
        return $this->json([
            'outcome' => 'ticket_refused',
            'reason' => $refused->reason,
            'message' => (string) __('photos.refused.'.$refused->reason),
        ], $refused->reason === 'owner_gone' ? 422 : 403);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
