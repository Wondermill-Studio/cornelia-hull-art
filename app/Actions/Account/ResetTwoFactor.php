<?php

namespace App\Actions\Account;

use App\Actions\People\PeopleLock;
use App\Actions\People\RevokeAccess;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Notifications\TwoFactorWasReset;
use App\Security\SignInLimits;
use App\Support\ActivityRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * An owner resets someone's two-factor sign-in, for a person who is locked
 * out (plan section 9, "Accounts"). The People screen (work package 11)
 * calls this; it is the only way anyone changes another person's sign-in.
 *
 * Checked by UserPolicy::resetTwoFactor (owner only, never one's own) under
 * the people lock. Then, for the person:
 *
 * - the authenticator app's secret, its confirmation and the recovery codes
 *   are cleared;
 * - every passkey is removed. A reset is for someone who has lost the means
 *   to sign in, and a lost laptop or phone may hold a passkey: leaving any
 *   old factor in place would leave whoever has that device able to sign in.
 *   It would also block her: an account with a passkey and no app does not
 *   sign in with a password alone;
 * - every session ends and every trusted device is forgotten (RevokeAccess);
 * - it is logged, and she is emailed.
 *
 * Her password is unchanged. She signs in with it and is taken straight to
 * set up two-factor again (EnsureSecondFactor). Until she does, the password
 * alone opens that set-up screen and nothing else: the owner should reset
 * only after speaking to her.
 */
final class ResetTwoFactor
{
    public function __construct(private readonly RevokeAccess $revokeAccess) {}

    /**
     * @throws AuthorizationException
     */
    public function __invoke(User $actor, User $target): User
    {
        $target = PeopleLock::run(function () use ($actor, $target): User {
            $target = PeopleLock::fresh($target);
            $actor = PeopleLock::fresh($actor);

            Gate::forUser($actor)->authorize('resetTwoFactor', $target);

            $target->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();

            $passkeys = $target->passkeys()->delete();

            ($this->revokeAccess)($target, RevocationReason::TwoFactorReset, actor: $actor);

            ActivityRecorder::record(
                ActivityAction::TwoFactorReset,
                $target,
                sprintf('%s: authenticator app, recovery codes and %s removed', $target->name, $passkeys === 1 ? '1 passkey' : "{$passkeys} passkeys"),
                $actor,
            );

            return $target;
        });

        // Codes may be tried again (SignInLimits): the reset is the owner's
        // way to undo the pause on wrong codes.
        SignInLimits::clearCodes($target);

        // After the transaction has committed, so no email is sent for a
        // reset that did not happen.
        $target->notify(new TwoFactorWasReset);

        return $target;
    }
}
