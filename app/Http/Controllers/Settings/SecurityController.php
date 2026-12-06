<?php

namespace App\Http\Controllers\Settings;

use App\Actions\People\RevokeAccess;
use App\Enums\ActivityAction;
use App\Enums\RevocationReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use App\Security\SignInLimits;
use App\Support\ActivityRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

/**
 * The sign-in parts of My account, one screen each: Password, Two-factor
 * sign-in and Passkeys. Each screen needs fresh authentication
 * (routes/studio.php). The changes themselves go to Fortify's and the passkey
 * package's routes, whose actions are replaced by this application's
 * (App\Actions\Fortify, App\Actions\Passkeys; FortifyServiceProvider).
 */
class SecurityController extends Controller
{
    /**
     * Change the password.
     */
    public function editPassword(): Response
    {
        return Inertia::render('studio/account/password', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    /**
     * Turn two-factor sign-in on or off, and see the recovery codes.
     */
    public function editTwoFactor(TwoFactorAuthenticationRequest $request): Response
    {
        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
            $props['hasPasskey'] = $request->user()->passkeys()->exists();
        }

        return Inertia::render('studio/account/two-factor', $props);
    }

    /**
     * Add and remove passkeys.
     */
    public function editPasskeys(Request $request): Response
    {
        return Inertia::render('studio/account/passkeys', [
            'canManagePasskeys' => Features::canManagePasskeys(),
            'hasAuthenticatorApp' => $request->user()->hasAuthenticatorApp(),
            'passkeys' => Features::canManagePasskeys()
                ? $request->user()
                    ->passkeys()
                    ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey) => [
                        'id' => $passkey->id,
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
        ]);
    }

    /**
     * Change the password (the current one is asked for: fresh
     * authentication). Every other session of hers ends and every trusted
     * device is forgotten (RevokeAccess); this one carries on.
     */
    public function update(PasswordUpdateRequest $request, RevokeAccess $revokeAccess): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $user->forceFill(['password' => $request->password])->save();

        $revokeAccess($user, RevocationReason::PasswordChanged, $request->session()->getId());
        SignInLimits::clearAfterNewPassword($user);

        ActivityRecorder::record(ActivityAction::PasswordChanged, $user, $user->name, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password changed. You have been signed out on every other computer and phone.')]);

        return back();
    }
}
