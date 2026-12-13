<?php

namespace App\Actions\People;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\ReadCommittedTransaction;
use App\Support\StudioRoles;
use Closure;
use Spatie\Permission\Models\Role;

/**
 * Runs a change to people in one transaction that first locks a single row,
 * the owner role's, so every change to roles and disabled state happens one
 * at a time. A second, simultaneous request waits, then re-reads the people
 * involved and is checked against what the first one left behind: two
 * owners cannot each demote or disable the other and leave none.
 *
 * Proportionate to a site with two or three people: one lock, no deadlocks.
 *
 * At READ COMMITTED (App\Support\ReadCommittedTransaction), so the sessions
 * it ends can be deleted however often their owner's requests save them.
 */
final class PeopleLock
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function run(Closure $callback): mixed
    {
        StudioRoles::ensure();

        return ReadCommittedTransaction::run(function () use ($callback) {
            Role::query()
                ->where('name', UserRole::Owner->value)
                ->where('guard_name', StudioRoles::GUARD)
                ->lockForUpdate()
                ->firstOrFail();

            return $callback();
        });
    }

    /**
     * The person as stored now, read under a lock, with their roles loaded
     * afresh. Never trust a model the caller has held on to.
     */
    public static function fresh(User $user): User
    {
        $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
        $fresh->load('roles');

        return $fresh;
    }
}
