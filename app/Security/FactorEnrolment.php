<?php

namespace App\Security;

use App\Actions\Fortify\CurrentSession;
use App\Actions\People\RevokeAccess;
use App\Enums\RevocationReason;
use App\Models\User;
use Closure;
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
 * Whether the account had a factor before is decided inside the same
 * transaction as the change, with the person's row locked, so two
 * enrolments at once cannot both see "not the first".
 */
final class FactorEnrolment
{
    public function __construct(private readonly RevokeAccess $revokeAccess) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public function add(User $user, Closure $change): mixed
    {
        [$result, $first] = DB::transaction(function () use ($user, $change): array {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $hadFactor = $locked->hasSecondFactor();

            $result = $change();

            if (! $hadFactor) {
                ($this->revokeAccess)($user, RevocationReason::FirstFactorAdded, CurrentSession::id(), $user);
            }

            return [$result, ! $hadFactor];
        });

        if ($first && request()->hasSession()) {
            request()->session()->regenerate(true);
        }

        return $result;
    }
}
