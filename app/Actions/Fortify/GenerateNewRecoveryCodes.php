<?php

namespace App\Actions\Fortify;

use App\Actions\People\RevokeAccess;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Support\Facades\DB;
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
        if (! $user instanceof User || ! $user->hasAuthenticatorApp()) {
            throw ValidationException::withMessages([
                'recovery_codes' => [__('Recovery codes come with the authenticator app. Set that up first.')],
            ]);
        }

        DB::transaction(function () use ($user): void {
            parent::__invoke($user);

            ($this->revokeAccess)($user, RevocationReason::RecoveryCodesRegenerated, CurrentSession::id());

            ActivityRecorder::record(ActivityAction::RecoveryCodesRegenerated, $user, $user->name, $user);
        });

        RecoveryCodes::allowShowingOnce();
    }
}
