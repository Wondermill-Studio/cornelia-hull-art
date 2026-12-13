<?php

namespace App\Actions\Passkeys;

use App\Actions\Fortify\CurrentSession;
use App\Actions\People\RevokeAccess;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Support\ActivityRecorder;
use App\Support\ReadCommittedTransaction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\DeletePasskey as BaseDeletePasskey;
use Laravel\Passkeys\Passkey;

/**
 * Removing a passkey (DELETE /user/passkeys/{passkey}, after fresh
 * authentication; the package's controller has already checked that it is
 * hers). Bound in place of the package's action.
 *
 * - Refused if it is her last second factor: no authenticator app and no
 *   other passkey (D-065). Decided from her row read under the lock, and
 *   acted on with that row, never the request's copy.
 * - Then her other sessions end and her trusted devices are forgotten
 *   (RevokeAccess), and it is logged.
 */
final class DeletePasskey extends BaseDeletePasskey
{
    public const LAST_FACTOR = 'This passkey is your only second step, so it cannot be removed. First add another passkey or set up an authenticator app.';

    public function __construct(private readonly RevokeAccess $revokeAccess) {}

    public function __invoke(Authenticatable $user, Passkey $passkey): void
    {
        if (! $user instanceof User) {
            parent::__invoke($user, $passkey);

            return;
        }

        ReadCommittedTransaction::run(function () use ($user, $passkey): void {
            $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if (! $fresh->hasAuthenticatorApp() && $fresh->passkeys()->count() <= 1) {
                throw ValidationException::withMessages(['passkey' => [self::LAST_FACTOR]]);
            }

            parent::__invoke($fresh, $passkey);

            ($this->revokeAccess)($fresh, RevocationReason::PasskeyRemoved, CurrentSession::id(), $fresh);

            ActivityRecorder::record(ActivityAction::PasskeyRemoved, $fresh, sprintf('%s: %s', $fresh->name, $passkey->name), $fresh);

            $user->setRawAttributes($fresh->getAttributes(), true);
        });
    }
}
