<?php

namespace App\Actions\People;

use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\SetUpLink;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Disables a person: checked by UserPolicy::disable under the people lock,
 * ends every way they are signed in and forgets their trusted devices
 * (RevokeAccess), deletes any set-up link they were sent (SetUpLinks) and
 * is logged. From then
 * on they cannot sign in by password or passkey, and any session that
 * survives is signed out by SignOutDisabledAccounts on its next request.
 */
final class DisablePerson
{
    public function __construct(private readonly RevokeAccess $revokeAccess) {}

    /**
     * @throws AuthorizationException
     */
    public function __invoke(User $actor, User $target): User
    {
        return PeopleLock::run(function () use ($actor, $target): User {
            $target = PeopleLock::fresh($target);
            $actor = $actor->is($target) ? $target : PeopleLock::fresh($actor);

            Gate::forUser($actor)->authorize('disable', $target);

            if ($target->isDisabled()) {
                return $target;
            }

            $target->forceFill(['disabled_at' => now()])->save();

            ($this->revokeAccess)($target, RevocationReason::AccountDisabled, actor: $actor);

            // And their set-up link, if they had one: it would otherwise work
            // again once they are turned back on. Here, not in RevokeAccess,
            // which a password reset also runs: a reset in the middle of
            // setting up must not take away the link she is using.
            SetUpLink::query()->where('user_id', $target->getKey())->delete();

            ActivityRecorder::record(ActivityAction::PersonDisabled, $target, $target->name, $actor);

            return $target;
        });
    }
}
