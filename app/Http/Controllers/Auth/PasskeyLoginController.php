<?php

namespace App\Http\Controllers\Auth;

use App\Security\PendingSignIn;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse;
use Laravel\Passkeys\Http\Controllers\PasskeyLoginController as BasePasskeyLoginController;
use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;

/**
 * Passkey sign-in (POST /passkeys/login): the package's controller, bound in
 * its place (FortifyServiceProvider), with two additions.
 *
 * What the package does, read from laravel/passkeys 0.3: the browser's
 * assertion is checked by VerifyPasskey against options made by
 * GenerateVerificationOptions, which require user verification; the WebAuthn
 * library's request ceremony then refuses any assertion whose authenticator
 * data lacks the "user verified" flag (Webauthn\CeremonyStep\CheckUserVerification),
 * as well as a wrong origin, challenge, signature or counter. So the passkey
 * proves the device and that its owner unlocked it with a fingerprint, face
 * or PIN: two factors in one step. Passkeys::allowsLogin() then refuses a
 * disabled account (FortifyServiceProvider), and the person is signed in. No
 * password, no code, and no trusted-device cookie is looked at.
 *
 * Added here:
 * - Anything an unfinished password sign-in left in the session is
 *   forgotten first.
 * - The sign-in counts as fresh authentication (D-088): a passkey confirmed.
 * - No "remember me", whatever the request says.
 */
final class PasskeyLoginController extends BasePasskeyLoginController
{
    public function store(PasskeyVerificationRequest $request, VerifyPasskey $verify): PasskeyLoginResponse
    {
        PendingSignIn::forget($request);
        $request->merge(['remember' => false]);

        $response = parent::store($request, $verify);

        $request->session()->passwordConfirmed();

        return $response;
    }
}
