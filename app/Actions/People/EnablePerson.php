<?php

namespace App\Actions\People;

use App\Enums\ActivityAction;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Re-enables a disabled person: checked by UserPolicy::enable under the
 * people lock; logged. They sign in again from scratch: nothing that was
 * revoked when they were disabled comes back.
 */
final class EnablePerson
{
    /**
     * @throws AuthorizationException
     */
    public function __invoke(User $actor, User $target): User
    {
        return PeopleLock::run(function () use ($actor, $target): User {
            $target = PeopleLock::fresh($target);
            $actor = $actor->is($target) ? $target : PeopleLock::fresh($actor);

            Gate::forUser($actor)->authorize('enable', $target);

            if (! $target->isDisabled()) {
                return $target;
            }

            $target->forceFill(['disabled_at' => null])->save();

            ActivityRecorder::record(ActivityAction::PersonEnabled, $target, $target->name, $actor);

            return $target;
        });
    }
}
