<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Http\Controllers\TwoFactorSecretKeyController as FortifyTwoFactorSecretKeyController;

/**
 * The authenticator app's key (GET /user/two-factor-secret-key), shown only
 * while the app is being set up. Once it is confirmed the key is never read
 * back: whoever has it can make her codes forever. Bound in place of
 * Fortify's controller (FortifyServiceProvider).
 */
final class TwoFactorSecretKeyController extends FortifyTwoFactorSecretKeyController
{
    public const SET_UP_ONLY = 'The key is only shown while the app is being set up.';

    public function show(Request $request)
    {
        $user = $request->user();

        if ($user instanceof User && $user->hasAuthenticatorApp()) {
            return new JsonResponse(['message' => __(self::SET_UP_ONLY)], 403);
        }

        return parent::show($request);
    }
}
