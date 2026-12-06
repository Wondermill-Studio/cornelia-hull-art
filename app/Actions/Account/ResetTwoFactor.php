<?php

namespace App\Actions\Account;

use App\Actions\People\PeopleLock;
use App\Actions\People\RevokeAccess;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Notifications\TwoFactorWasReset;
use App\Security\MailAllowance;
use App\Security\SetUpLinks;
use App\Security\SignInLimits;
use App\Support\ActivityRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * An owner resets someone's two-factor sign-in, for a person who is locked
 * out (plan section 9, "Accounts"). "Reset two-factor" on the People screen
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
 * - a new set-up link replaces any earlier one (SetUpLinks);
 * - it is logged, and she is emailed the link.
 *
 * Her password is unchanged, but the password alone no longer gets her in:
 * she opens the emailed link, then signs in with her password, and is taken
 * straight to set up two-factor again (EnsureSecondFactor). Someone who knows
 * her password but cannot read her email gets nowhere (security review
 * finding M-5).
 */
final class ResetTwoFactor
{
    public function __construct(private readonly RevokeAccess $revokeAccess) {}

    /**
     * @throws AuthorizationException
     */
    public function __invoke(User $actor, User $target): User
    {
        [$target, $link] = PeopleLock::run(function () use ($actor, $target): array {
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

            $link = SetUpLinks::issue($target);

            ActivityRecorder::record(
                ActivityAction::TwoFactorReset,
                $target,
                sprintf(
                    '%s: authenticator app, recovery codes and %s removed; a set-up link was emailed',
                    $target->name,
                    $passkeys === 1 ? '1 passkey' : "{$passkeys} passkeys",
                ),
                $actor,
            );

            return [$target, $link];
        });

        // Codes may be tried again (SignInLimits): the reset is the owner's
        // way to undo the pause on wrong codes.
        SignInLimits::clearCodes($target);

        // After the transaction has committed, so no email is sent for a
        // reset that did not happen.
        MailAllowance::sentByStudio();
        $target->notify(new TwoFactorWasReset($link, now()->addHours(SetUpLinks::HOURS)));

        return $target;
    }
}
