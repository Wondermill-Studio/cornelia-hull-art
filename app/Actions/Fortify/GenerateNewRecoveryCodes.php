<?php

namespace App\Actions\Fortify;

use App\Actions\People\RevokeAccess;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Support\ActivityRecorder;
use App\Support\ReadCommittedTransaction;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes as FortifyGenerateNewRecoveryCodes;

/**
 * Making new recovery codes (POST /user/two-factor-recovery-codes, after
 * fresh authentication). Bound in place of Fortify's action.
 *
 * - Only with an authenticator app set up: the codes stand in for it.
 * - The old codes stop working; the new ones may be shown once.
 * - Her other sessions end and her trusted devices are forgotten
 *   (RevokeAccess), as for every change that replaces or removes a way to
 *   sign in: one rule, easy to state and to check. She makes new codes when
 *   the old ones may have been seen, which is when starting clean is wanted;
 *   the cost is one code on each of her devices at its next sign-in.
 */
final class GenerateNewRecoveryCodes extends FortifyGenerateNewRecoveryCodes
{
    public function __construct(private readonly RevokeAccess $revokeAccess) {}

    /**
     * @param  mixed  $user
     */
    public function __invoke($user)
    {
        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'recovery_codes' => [__('Recovery codes come with the authenticator app. Set that up first.')],
            ]);
        }

        // Decided and done on her row as it is now, under the lock every
        // change to her second steps takes: the request's copy may predate
        // the app being turned off in another tab.
        $fresh = ReadCommittedTransaction::run(function () use ($user): User {
            $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if (! $fresh->hasAuthenticatorApp()) {
                throw ValidationException::withMessages([
                    'recovery_codes' => [__('Recovery codes come with the authenticator app. Set that up first.')],
                ]);
            }

            parent::__invoke($fresh);

            ($this->revokeAccess)($fresh, RevocationReason::RecoveryCodesRegenerated, CurrentSession::id(), $fresh);

            ActivityRecorder::record(ActivityAction::RecoveryCodesRegenerated, $fresh, $fresh->name, $fresh);

            return $fresh;
        });

        $user->setRawAttributes($fresh->getAttributes(), true);

        RecoveryCodes::allowShowingOnce();
    }
}
