<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

/**
 * The screen a person without a second factor is held on (EnsureSecondFactor):
 * choose a passkey or an authenticator app, and set it up, one step at a time.
 * Once she has one, the screen sends her to the studio.
 */
class SecureAccountController extends Controller
{
    public function __invoke(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasSecondFactor()) {
            return to_route('studio.home');
        }

        return Inertia::render('studio/secure-account', [
            'canUseAuthenticatorApp' => Features::canManageTwoFactorAuthentication(),
            'canUsePasskey' => Features::canManagePasskeys(),
        ]);
    }
}
