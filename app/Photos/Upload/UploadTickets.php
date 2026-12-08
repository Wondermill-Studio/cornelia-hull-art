<?php

namespace App\Photos\Upload;

use App\Models\Artwork;
use App\Models\Contracts\HasPhotographs;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Upload tickets: how a photograph is sent without holding her session
 * (D-111; project status, "Required of the photograph upload").
 *
 * An ordinary studio request (signed in, permission checked, form token
 * checked, in her session's turn) issues a ticket for one upload: one
 * person, one piece or page, one upload id chosen by the browser, valid
 * for a short time. The file is then sent to a route outside the session
 * with the ticket in a header. That route takes no session lock, reads no
 * session and needs no cookie, so it neither waits for nor blocks her other
 * requests, and it works the same after her session id has changed.
 *
 * A ticket is `base64url(claims).base64url(HMAC-SHA256)`, signed with a key
 * derived from APP_KEY for this purpose only. Nothing about it is stored;
 * the upload id makes its use idempotent instead (the photograph records
 * it, uniquely). The claims bind:
 *
 * - `p`  the purpose, so no other signed value can pass for a ticket;
 * - `u`  the person, re-read on use: still there, not turned off, still
 *        allowed to change that piece or page, with a second step;
 * - `k`, `o` the kind and id of the piece or page;
 * - `id` the upload id;
 * - `x`  the expiry, a Unix time;
 * - `s`  a stamp of the person's password and remember token, both of which
 *        change when her access is revoked (a new password, an owner's
 *        reset, turning the account off: App\Actions\People\RevokeAccess),
 *        so a ticket dies with the sessions it was issued from.
 *
 * Room for sending a file in pieces later: a piece would carry the same
 * ticket and upload id plus its index; nothing here would change.
 */
final class UploadTickets
{
    public const PURPOSE = 'photo-upload';

    public const HEADER = 'X-Upload-Ticket';

    /**
     * @return array{ticket: string, expires_at: Carbon}
     */
    public function issue(User $user, Model&HasPhotographs $owner, string $uploadId): array
    {
        $expires = now()->addSeconds(max(30, (int) config('photos.upload.ticket_seconds', 900)));
        $claims = [
            'p' => self::PURPOSE,
            'u' => $user->id,
            'k' => $owner->photoOwnerKind(),
            'o' => $owner->getKey(),
            'id' => strtolower($uploadId),
            'x' => $expires->getTimestamp(),
            's' => $this->stamp($user),
        ];

        $payload = self::encode((string) json_encode($claims, JSON_THROW_ON_ERROR));

        return [
            'ticket' => $payload.'.'.self::encode($this->sign($payload)),
            'expires_at' => Carbon::createFromTimestamp($expires->getTimestamp()),
        ];
    }

    /**
     * Checks the signature, purpose and expiry, and that the person may
     * still do this; returns what the ticket is for.
     *
     * @throws TicketRefused
     */
    public function verify(?string $ticket): TicketClaims
    {
        if (! is_string($ticket) || strlen($ticket) > 2048 || substr_count($ticket, '.') !== 1) {
            throw new TicketRefused('ticket');
        }

        [$payload, $signature] = explode('.', $ticket);

        if (! hash_equals(self::encode($this->sign($payload)), $signature)) {
            throw new TicketRefused('ticket');
        }

        $claims = json_decode((string) self::decode($payload), true);

        if (! is_array($claims)
            || ($claims['p'] ?? null) !== self::PURPOSE
            || ! is_int($claims['u'] ?? null)
            || ! in_array($claims['k'] ?? null, ['artwork', 'page', 'series'], true)
            || ! is_int($claims['o'] ?? null)
            || ! is_string($claims['id'] ?? null) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $claims['id'])
            || ! is_int($claims['x'] ?? null)
            || ! is_string($claims['s'] ?? null)) {
            throw new TicketRefused('ticket');
        }

        if ($claims['x'] < now()->getTimestamp()) {
            throw new TicketRefused('ticket');
        }

        $user = User::query()->find($claims['u']);

        if (! $user instanceof User || ! hash_equals($this->stamp($user), $claims['s'])) {
            throw new TicketRefused('not_allowed');
        }

        $owner = match ($claims['k']) {
            'artwork' => Artwork::withTrashed()->find($claims['o']),
            'series' => Series::withTrashed()->find($claims['o']),
            default => Page::withTrashed()->find($claims['o']),
        };

        if (! $owner instanceof HasPhotographs) {
            throw new TicketRefused('ticket');
        }

        if (! $this->mayStillChange($user, $owner)) {
            throw new TicketRefused('not_allowed');
        }

        if ($owner->trashed()) {
            throw new TicketRefused('owner_gone');
        }

        return new TicketClaims($user, $owner, $claims['id']);
    }

    /**
     * What the studio group checks on every request, checked again now:
     * not turned off, email verified, a second step set up, and the
     * permission for this kind of record.
     */
    public function mayStillChange(User $user, Model&HasPhotographs $owner): bool
    {
        return ! $user->isDisabled()
            && $user->hasVerifiedEmail()
            && $user->hasSecondFactor()
            && $user->holds($owner->photoPermission());
    }

    private function stamp(User $user): string
    {
        return substr(hash_hmac('sha256', $user->getAuthPassword().'|'.(string) $user->getRememberToken(), $this->key()), 0, 32);
    }

    private function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->key(), true);
    }

    private function key(): string
    {
        return hash_hmac('sha256', self::PURPOSE, (string) config('app.key'), true);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string|false
    {
        return base64_decode(strtr($text, '-_', '+/'), true);
    }
}
