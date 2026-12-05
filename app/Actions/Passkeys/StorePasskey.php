<?php

namespace App\Actions\Passkeys;

use App\Enums\ActivityAction;
use App\Models\User;
use App\Security\FactorEnrolment;
use App\Support\ActivityRecorder;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passkeys\Actions\StorePasskey as BaseStorePasskey;
use Laravel\Passkeys\Passkey;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * Adding a passkey (POST /user/passkeys, after fresh authentication): the
 * package's action, bound in its place, and logged. The package checks the
 * WebAuthn registration and requires user verification for it. When it is
 * the account's first second factor, every other session is ended
 * (FactorEnrolment).
 */
final class StorePasskey extends BaseStorePasskey
{
    public function __invoke(
        Authenticatable $user,
        string $name,
        PublicKeyCredential $credential,
        PublicKeyCredentialCreationOptions $options,
    ): Passkey {
        $passkey = $user instanceof User
            ? app(FactorEnrolment::class)->add($user, fn (): Passkey => parent::__invoke($user, $name, $credential, $options))
            : parent::__invoke($user, $name, $credential, $options);

        if ($user instanceof User) {
            ActivityRecorder::record(ActivityAction::PasskeyAdded, $user, sprintf('%s: %s', $user->name, $passkey->name), $user);
        }

        return $passkey;
    }
}
