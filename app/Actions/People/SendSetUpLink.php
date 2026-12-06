<?php

namespace App\Actions\People;

use App\Enums\ActivityAction;
use App\Models\User;
use App\Notifications\SetUpYourSignIn;
use App\Security\MailAllowance;
use App\Security\SetUpLinks;
use App\Support\ActivityRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * "Send a new set-up link" in People: for a person with no second factor
 * whose link has expired or been lost. Checked by UserPolicy::sendSetUpLink
 * (owner only) under the people lock; any earlier link stops working; logged
 * without the link; she is emailed.
 */
final class SendSetUpLink
{
    /**
     * @throws AuthorizationException
     */
    public function __invoke(User $actor, User $target): User
    {
        [$target, $link] = PeopleLock::run(function () use ($actor, $target): array {
            $target = PeopleLock::fresh($target);
            $actor = $actor->is($target) ? $target : PeopleLock::fresh($actor);

            Gate::forUser($actor)->authorize('sendSetUpLink', $target);

            $link = SetUpLinks::issue($target);

            ActivityRecorder::record(ActivityAction::SetUpLinkSent, $target, sprintf('%s: a new set-up link was emailed', $target->name), $actor);

            return [$target, $link];
        });

        MailAllowance::sentByStudio();
        $target->notify(new SetUpYourSignIn($link, now()->addHours(SetUpLinks::HOURS)));

        return $target;
    }
}
