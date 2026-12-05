<?php

namespace App\Actions\People;

use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Security\TrustedDevices;
use App\Support\ActivityRecorder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ends every way a person is currently signed in and forgets every device
 * they trusted. The one place that does so (plan section 9, "Accounts"); each
 * rule calls it with its reason:
 *
 * | Rule                                  | Caller                                         | Keeps the session that made the change |
 * | ------------------------------------- | ---------------------------------------------- | -------------------------------------- |
 * | Account disabled                      | App\Actions\People\DisablePerson               | no                                     |
 * | Password changed in My account        | App\Http\Controllers\Settings\SecurityController::update | yes                          |
 * | Password reset by email               | App\Actions\Fortify\ResetUserPassword          | no (nobody is signed in)               |
 * | Authenticator app turned off          | App\Actions\Fortify\DisableTwoFactorAuthentication | yes                                |
 * | New recovery codes made               | App\Actions\Fortify\GenerateNewRecoveryCodes   | yes                                    |
 * | Passkey removed                       | App\Actions\Passkeys\DeletePasskey             | yes                                    |
 * | Two-factor reset by an owner          | App\Actions\Account\ResetTwoFactor             | no (it is someone else's account)      |
 * | First second factor added             | App\Security\FactorEnrolment (app confirmed, passkey added) | yes, under a new id      |
 * | Email address changed                 | App\Actions\Account\EmailChange::confirm       | yes                                    |
 *
 * - Database sessions: their rows are deleted. Sessions are stored in the
 *   database (config/session.php); with any other driver they cannot be
 *   listed, and SignOutDisabledAccounts is what ends a disabled person's.
 * - "Remember me": the remember token is replaced, so an old cookie no
 *   longer matches, on every device including this one. (The studio no
 *   longer issues remember-me cookies, but any made before still die here.)
 *   The token is also in every waiting sign-in's fingerprint
 *   (App\Security\PendingSignIn), so a sign-in waiting for its code is
 *   refused after any of these rules fires.
 * - Trusted devices: all of the person's rows are deleted, so every token
 *   they were given stops counting at once. Logged with the reason.
 */
final class RevokeAccess
{
    public function __construct(private readonly TrustedDevices $trustedDevices) {}

    /**
     * @param  Authenticatable|null  $actor  Who caused it, for the log; the signed-in person by default.
     */
    public function __invoke(
        User $user,
        RevocationReason $reason,
        ?string $exceptSessionId = null,
        ?Authenticatable $actor = null,
    ): void {
        $this->endSessions($user, $exceptSessionId);

        $user->setRememberToken(Str::random(60));
        $user->save();

        $revoked = $this->trustedDevices->revokeAll($user);

        if ($revoked > 0) {
            ActivityRecorder::record(
                ActivityAction::DeviceRevoked,
                $user,
                sprintf(
                    '%s: %s, because %s',
                    $user->name,
                    $revoked === 1 ? 'its one trusted device' : "all {$revoked} trusted devices",
                    $reason->label(),
                ),
                $actor,
            );
        }
    }

    private function endSessions(User $user, ?string $exceptSessionId): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        /** @var string|null $connection */
        $connection = config('session.connection');

        DB::connection($connection)
            ->table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
            ->delete();
    }
}
