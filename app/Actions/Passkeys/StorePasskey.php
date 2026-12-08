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
 * WebAuthn registration and requires user verification for it. The whole of
 * it runs inside FactorEnrolment, for the person's locked row: when it is
 * the account's first second factor, every other session is ended.
 *
 * Not final for one reason: the tests replace only the package's WebAuthn
 * steps (getResponse() and validate(), which need a real authenticator) in a
 * subclass, so that this __invoke() runs as it is and is proven to go
 * through FactorEnrolment (tests/Support/FakesPasskeyRegistration.php).
 */
class StorePasskey extends BaseStorePasskey
{
    public function __invoke(
        Authenticatable $user,
        string $name,
        PublicKeyCredential $credential,
        PublicKeyCredentialCreationOptions $options,
    ): Passkey {
        if (! $user instanceof User) {
            return parent::__invoke($user, $name, $credential, $options);
        }

        $passkey = app(FactorEnrolment::class)->add(
            $user,
            fn (User $locked): Passkey => parent::__invoke($locked, $name, $credential, $options),
        );

        ActivityRecorder::record(ActivityAction::PasskeyAdded, $user, sprintf('%s: %s', $user->name, $passkey->name), $user);

        return $passkey;
    }
}
