<?php

namespace App\Actions\Fortify;

use App\Actions\People\RevokeAccess;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Support\Facades\DB;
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
 * straight through.
 */
final class DisableTwoFactorAuthentication extends FortifyDisableTwoFactorAuthentication
{
    public const ONLY_FACTOR = 'Add a passkey before you turn off the authenticator app. You need one or the other to sign in.';

    public function __construct(private readonly RevokeAccess $revokeAccess) {}

    /**
     * @param  mixed  $user
     */
    public function __invoke($user)
    {
        if (! $user instanceof User || ! $user->hasAuthenticatorApp()) {
            parent::__invoke($user);

            return;
        }

        DB::transaction(function () use ($user): void {
            // One change to a person's second factors at a time, so two
            // requests cannot each remove one of the last two.
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if (! $user->passkeys()->exists()) {
                throw ValidationException::withMessages(['two_factor' => [self::ONLY_FACTOR]]);
            }

            parent::__invoke($user);

            ($this->revokeAccess)($user, RevocationReason::TwoFactorTurnedOff, CurrentSession::id());

            ActivityRecorder::record(ActivityAction::TwoFactorDisabled, $user, $user->name, $user);
        });
    }
}
