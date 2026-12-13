<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Http\Controllers\TwoFactorQrCodeController as FortifyTwoFactorQrCodeController;

/**
 * The authenticator app's square code (GET /user/two-factor-qr-code), shown
 * only while the app is being set up: it holds the same key as
 * TwoFactorSecretKeyController. Bound in place of Fortify's controller.
 */
final class TwoFactorQrCodeController extends FortifyTwoFactorQrCodeController
{
    /**
     * @return JsonResponse|array<string, string>
     */
    public function show(Request $request)
    {
        $user = $request->user();

        if ($user instanceof User && $user->hasAuthenticatorApp()) {
            return new JsonResponse(['message' => __(TwoFactorSecretKeyController::SET_UP_ONLY)], 403);
        }

        return parent::show($request);
    }
}
