<?php

namespace App\Actions\Fortify;

use App\Actions\People\RevokeAccess;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Support\ActivityRecorder;
use App\Support\ReadCommittedTransaction;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication as FortifyDisableTwoFactorAuthentication;

/**
 * Turning off the authenticator app (DELETE /user/two-factor-authentication,
 * after fresh authentication). Bound in place of Fortify's action.
 *
 * - Refused if it is her only second factor: she must add a passkey first
 *   (D-065: two-factor is required).
 * - Then her other sessions end and every trusted device is forgotten
 *   (RevokeAccess), and it is logged.
 *
 * Fortify also calls this to clear a set-up that was never confirmed with a
 * code (InteractsWithTwoFactorState). That removes no factor, so it is passed
 * straight through; whether that is the case is decided from the row read
 * under the lock, never from the request's copy (security review A5).
 */
final class DisableTwoFactorAuthentication extends FortifyDisableTwoFactorAuthentication
{
    public const ONLY_FACTOR = 'The app is your only second step, so it cannot be turned off. First add a passkey.';

    public function __construct(private readonly RevokeAccess $revokeAccess) {}

    /**
     * @param  mixed  $user
     */
    public function __invoke($user)
    {
        if (! $user instanceof User) {
            parent::__invoke($user);

            return;
        }

        // One change to a person's second factors at a time, so two requests
        // cannot each remove one of the last two. What there is to turn off
        // is read under the lock, and the change is made to that fresh row:
        // the request's copy may predate a confirmation made meanwhile in
        // another tab, and clearing it would clear that app.
        $fresh = ReadCommittedTransaction::run(function () use ($user): User {
            $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if (! $fresh->hasAuthenticatorApp()) {
                parent::__invoke($fresh);

                return $fresh;
            }

            if (! $fresh->passkeys()->exists()) {
                throw ValidationException::withMessages(['two_factor' => [self::ONLY_FACTOR]]);
            }

            parent::__invoke($fresh);

            ($this->revokeAccess)($fresh, RevocationReason::TwoFactorTurnedOff, CurrentSession::id(), $fresh);

            ActivityRecorder::record(ActivityAction::TwoFactorDisabled, $fresh, $fresh->name, $fresh);

            return $fresh;
        });

        $user->setRawAttributes($fresh->getAttributes(), true);
    }
}
