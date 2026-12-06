<?php

namespace App\Security;

use App\Actions\People\RevokeAccess;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Support\ReadCommittedTransaction;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;

/**
 * Adding a second factor (confirming the authenticator app, adding a
 * passkey). When it is the account's first, every session opened before it
 * was opened with the password alone: a new person's, one after an owner's
 * reset, or someone else's who knew the password. They would become full
 * studio sessions the moment the factor exists. So the first factor runs
 * RevokeAccess (keeping only the session that added it) and that session
 * gets a new id.
 *
 * Everything is decided inside one transaction, with the person's row
 * locked, from the row as it is now, never from the copy the request loaded
 * when it started:
 *
 * - The account must not be turned off, and the session making the change
 *   must still be one of hers: with database sessions, its row (this id,
 *   this person) is read with a lock. An owner's reset, turning the account
 *   off or a new password ends every session (RevokeAccess, which takes the
 *   same person's row lock before it deletes sessions), so an enrolment that
 *   was waiting for the lock while that happened finds its session gone. It
 *   is then refused as signed out, and nothing changes (security review A4).
 * - The change is given the locked row, so the app's code is checked
 *   against the secret stored now, not the one the request loaded.
 * - Whether the account had a factor before is read there too, so two
 *   enrolments at once cannot both see "not the first".
 * - The session's new id is written to the sessions table inside the same
 *   transaction. Otherwise it would first be stored when the request ends,
 *   as an insert, and a revocation committed in between would miss it: an
 *   ended session would come back under a new id. Written now, a later
 *   revocation deletes it like any other, and the request's own save at the
 *   end then only updates a row that no longer exists.
 *
 * The request's copy of the person is brought up to date afterwards.
 */
final class FactorEnrolment
{
    public const SIGNED_OUT = 'You have been signed out.';

    public function __construct(private readonly RevokeAccess $revokeAccess) {}

    /**
     * @template T
     *
     * @param  Closure(User): T  $change  Given the person's locked, freshly read row.
     * @return T
     *
     * @throws AuthenticationException if the account was turned off or this session ended meanwhile
     */
    public function add(User $user, Closure $change): mixed
    {
        $session = request()->hasSession() ? request()->session() : null;

        [$result, $locked] = ReadCommittedTransaction::run(function () use ($user, $change, $session): array {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isDisabled() || ! $this->sessionStillOpen($session, $locked)) {
                throw new AuthenticationException(self::SIGNED_OUT);
            }

            $hadFactor = $locked->hasSecondFactor();

            $result = $change($locked);

            if (! $hadFactor) {
                ($this->revokeAccess)($locked, RevocationReason::FirstFactorAdded, $session?->getId(), $locked);

                if ($session !== null) {
                    $session->regenerate(true);
                    $this->storeNewId($session);
                }
            }

            return [$result, $locked];
        });

        $user->setRawAttributes($locked->getAttributes(), true);

        return $result;
    }

    /**
     * With database sessions: whether this session's row is still there, as
     * this person's. Read with a lock, so it is the latest committed state.
     * Other drivers keep nothing that RevokeAccess can end, and are refused
     * outside local development and the tests (App\Support\SecurityConfiguration).
     */
    private function sessionStillOpen(?Session $session, User $locked): bool
    {
        if ($session === null || config('session.driver') !== 'database') {
            return true;
        }

        /** @var string|null $connection */
        $connection = config('session.connection');

        return DB::connection($connection)
            ->table((string) config('session.table', 'sessions'))
            ->where('id', $session->getId())
            ->where('user_id', $locked->getKey())
            ->lockForUpdate()
            ->value('id') !== null;
    }

    /**
     * Writes the session's row under its new id now, as this person's, with
     * nothing in it yet; the request fills it in when it ends.
     */
    private function storeNewId(Session $session): void
    {
        if (! $session instanceof Store) {
            return;
        }

        $handler = $session->getHandler();

        if ($handler instanceof DatabaseSessionHandler) {
            $handler->write($session->getId(), '');
        }
    }
}
