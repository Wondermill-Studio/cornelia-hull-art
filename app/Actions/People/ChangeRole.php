<?php

namespace App\Actions\People;

use App\Enums\ActivityAction;
use App\Enums\UserRole;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Gives a person a role (their only one). Checked by UserPolicy::changeRole
 * under the people lock; logged. The new role applies from the person's next
 * request, since permissions are read from the database on every request.
 */
final class ChangeRole
{
    /**
     * @throws AuthorizationException
     */
    public function __invoke(User $actor, User $target, UserRole $role): User
    {
        return PeopleLock::run(function () use ($actor, $target, $role): User {
            $target = PeopleLock::fresh($target);
            $actor = $actor->is($target) ? $target : PeopleLock::fresh($actor);

            Gate::forUser($actor)->authorize('changeRole', [$target, $role]);

            $from = $target->studioRole();

            if ($from === $role && $target->roles->count() === 1) {
                return $target;
            }

            $target->syncRoles([$role->value]);

            ActivityRecorder::record(
                ActivityAction::RoleChanged,
                $target,
                sprintf('%s: %s to %s', $target->name, $from?->label() ?? 'no role', $role->label()),
                $actor,
            );

            return $target;
        });
    }
}
