<?php

namespace App\Providers;

use App\Actions\Fortify\ConfirmPasswordOnSignIn;
use App\Actions\Fortify\ConfirmTwoFactorAuthentication;
use App\Actions\Fortify\DisableTwoFactorAuthentication;
use App\Actions\Fortify\EnableTwoFactorAuthentication;
use App\Actions\Fortify\GenerateNewRecoveryCodes;
use App\Actions\Fortify\RedirectIfTwoFactorAuthenticatable;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Passkeys\DeletePasskey;
use App\Actions\Passkeys\StorePasskey;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasskeyLoginController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RecoveryCodeController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Auth\TwoFactorQrCodeController;
use App\Http\Controllers\Auth\TwoFactorSecretKeyController;
use App\Http\Responses\PasswordResetFailure;
use App\Http\Responses\VerificationLinkSent;
use App\Models\User;
use App\Security\SignInLimits;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\CanonicalizeUsername;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication as FortifyDisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication as FortifyEnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnsureLoginIsNotThrottled;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes as FortifyGenerateNewRecoveryCodes;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Contracts\EmailVerificationNotificationSentResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;
use Laravel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\NewPasswordController as FortifyNewPasswordController;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController as FortifyRecoveryCodeController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\TwoFactorQrCodeController as FortifyTwoFactorQrCodeController;
use Laravel\Fortify\Http\Controllers\TwoFactorSecretKeyController as FortifyTwoFactorSecretKeyController;
use Laravel\Passkeys\Actions\DeletePasskey as PackageDeletePasskey;
use Laravel\Passkeys\Actions\StorePasskey as PackageStorePasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Http\Controllers\PasskeyLoginController as PackagePasskeyLoginController;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    public const PASSKEYS_PER_IP_PER_MINUTE = 60;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->replaceSecuritySteps();

        // A refused password reset goes back to the reset page explicitly
        // (its address is kept out of the session).
        $this->app->bind(FailedPasswordResetResponse::class, PasswordResetFailure::class);
        $this->app->bind(EmailVerificationNotificationSentResponse::class, VerificationLinkSent::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureSignIn();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->refuseDisabledAccounts();
        $this->throttlePasswordConfirmation();
    }

    /**
     * Fortify's and the passkey package's routes stay as they are; the steps
     * behind them that decide or change how a person signs in are replaced
     * with this application's (work package 12). Controllers and actions are
     * resolved from the container, so binding a subclass in place of each is
     * enough; tests prove each one is in use.
     *
     * | Route                                      | Replaced by                                  | Adds                                                   |
     * | ------------------------------------------ | -------------------------------------------- | ------------------------------------------------------ |
     * | POST /two-factor-challenge                 | Auth\TwoFactorChallengeController            | refuse disabled or stale waits; code cap; trust; fresh auth; no remember-me |
     * | POST /passkeys/login                       | Auth\PasskeyLoginController                  | fresh auth; no remember-me                             |
     * | GET /user/two-factor-recovery-codes        | Auth\RecoveryCodeController                  | shown once                                             |
     * | GET /user/two-factor-secret-key            | Auth\TwoFactorSecretKeyController            | only while setting up                                  |
     * | GET /user/two-factor-qr-code               | Auth\TwoFactorQrCodeController               | only while setting up                                  |
     * | POST /forgot-password                      | Auth\PasswordResetLinkController             | same answer always; limits; sent after the response    |
     * | POST /reset-password                       | Auth\NewPasswordController                   | limits per network address and per email address       |
     * | POST /user/two-factor-authentication       | Fortify\EnableTwoFactorAuthentication        | never replaces a confirmed app                         |
     * | POST /user/confirmed-two-factor-authentication | Fortify\ConfirmTwoFactorAuthentication   | first factor: RevokeAccess; log; codes shown once      |
     * | DELETE /user/two-factor-authentication     | Fortify\DisableTwoFactorAuthentication       | not the last factor; RevokeAccess; log                 |
     * | POST /user/two-factor-recovery-codes       | Fortify\GenerateNewRecoveryCodes             | RevokeAccess; log; codes shown once                    |
     * | POST /user/passkeys                        | Passkeys\StorePasskey                        | first factor: RevokeAccess; log                        |
     * | DELETE /user/passkeys/{passkey}            | Passkeys\DeletePasskey                       | not the last factor; RevokeAccess; log                 |
     */
    private function replaceSecuritySteps(): void
    {
        $this->app->bind(TwoFactorAuthenticatedSessionController::class, TwoFactorChallengeController::class);
        $this->app->bind(PackagePasskeyLoginController::class, PasskeyLoginController::class);
        $this->app->bind(FortifyRecoveryCodeController::class, RecoveryCodeController::class);
        $this->app->bind(FortifyTwoFactorSecretKeyController::class, TwoFactorSecretKeyController::class);
        $this->app->bind(FortifyTwoFactorQrCodeController::class, TwoFactorQrCodeController::class);
        $this->app->bind(FortifyPasswordResetLinkController::class, PasswordResetLinkController::class);
        $this->app->bind(FortifyNewPasswordController::class, NewPasswordController::class);
        $this->app->bind(FortifyEnableTwoFactorAuthentication::class, EnableTwoFactorAuthentication::class);
        $this->app->bind(FortifyConfirmTwoFactorAuthentication::class, ConfirmTwoFactorAuthentication::class);
        $this->app->bind(FortifyDisableTwoFactorAuthentication::class, DisableTwoFactorAuthentication::class);
        $this->app->bind(FortifyGenerateNewRecoveryCodes::class, GenerateNewRecoveryCodes::class);
        $this->app->bind(PackageStorePasskey::class, StorePasskey::class);
        $this->app->bind(PackageDeletePasskey::class, DeletePasskey::class);
    }

    /**
     * Password sign-in, step by step: Fortify's pipeline with this
     * application's two-factor step (App\Actions\Fortify\RedirectIfTwoFactorAuthenticatable,
     * the only reader of the trusted-device cookie) and a last step that
     * records the sign-in as fresh authentication. The route's own throttle
     * (the "login" limiter below) runs before any of it.
     */
    private function configureSignIn(): void
    {
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        Fortify::authenticateThrough(fn (Request $request): array => array_values(array_filter([
            config('fortify.limiters.login') ? null : EnsureLoginIsNotThrottled::class,
            config('fortify.lowercase_usernames') ? CanonicalizeUsername::class : null,
            RedirectsIfTwoFactorAuthenticatable::class,
            AttemptToAuthenticate::class,
            PrepareAuthenticatedSession::class,
            ConfirmPasswordOnSignIn::class,
        ])));
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        // Five a minute per address and IP, the address taken as the
        // database would match it (SignInLimits::addressKey), so respelling
        // it with invisible characters does not buy more tries. Twenty wrong
        // passwords an hour per account are counted in the sign-in step
        // (RedirectIfTwoFactorAuthenticatable, SignInLimits).
        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)->by(SignInLimits::addressKey($request->input(Fortify::username())).'|'.$request->ip());
        });

        // Opening an emailed link (an invitation or a set-up link), and
        // accepting an invitation, per network address. The tokens cannot be
        // guessed (LinkToken: about 381 bits), so these only keep anyone from
        // hammering the routes; sixty a minute is far above what a person
        // opening her email does, and lets the browser tests, all from one
        // address, run in parallel.
        RateLimiter::for('emailed-links', fn (Request $request) => Limit::perMinute(60)->by('emailed-links|'.$request->ip()));
        RateLimiter::for('accept-invitation', fn (Request $request) => Limit::perMinute(10)->by('accept-invitation|'.$request->ip()));

        // Ten a minute per credential (or session) and IP, as the package
        // suggests; the credential id is chosen by the browser, so also
        // sixty a minute per IP whatever it sends (the browser tests, all
        // from one address, stay well under it).
        RateLimiter::for('passkeys', function (Request $request) {
            return [
                Limit::perMinute(10)->by(
                    ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
                ),
                Limit::perMinute(self::PASSKEYS_PER_IP_PER_MINUTE)->by('passkeys-ip|'.$request->ip()),
            ];
        });
    }

    /**
     * A disabled person cannot sign in, by password or by passkey.
     *
     * Password: Fortify's login pipeline (RedirectIfTwoFactorAuthenticatable
     * and AttemptToAuthenticate) asks this callback for the user. It checks
     * the password exactly as Fortify would, then refuses a disabled account
     * with the same "credentials do not match" error, counted by the same
     * rate limiter, so the answer reveals nothing about the account.
     *
     * Passkey: Laravel\Passkeys\Http\Controllers\PasskeyLoginController
     * (the route Fortify registers) asks Passkeys::allowsLogin() after the
     * passkey is verified and before it signs anyone in.
     *
     * Any session that survives is ended by SignOutDisabledAccounts.
     */
    private function refuseDisabledAccounts(): void
    {
        Fortify::authenticateUsing(function (Request $request): ?User {
            $provider = Auth::createUserProvider(config('auth.guards.web.provider'));

            if (! $provider instanceof EloquentUserProvider) {
                return null;
            }

            // Only printable ASCII addresses are looked up (SignInLimits).
            if (! SignInLimits::isAcceptableAddress($request->input(Fortify::username()))) {
                return null;
            }

            $credentials = ['password' => (string) $request->input('password')];
            $user = $provider->retrieveByCredentials([Fortify::username() => $request->input(Fortify::username())]);

            if (! $user instanceof User || ! $provider->validateCredentials($user, $credentials)) {
                return null;
            }

            if ($user->isDisabled()) {
                return null;
            }

            if (config('hashing.rehash_on_login', true)) {
                $provider->rehashPasswordIfRequired($user, $credentials);
            }

            return $user;
        });

        Passkeys::authorizeLoginUsing(
            fn (Request $request, PasskeyUser $user): bool => $user instanceof User && ! $user->isDisabled(),
        );
    }

    /**
     * "Confirm your password" (fresh authentication) is not limited by
     * Fortify. Here wrong passwords count against the person: after five in a
     * minute, it refuses until the minute is up, so a session left open
     * cannot be used to guess the password.
     */
    private function throttlePasswordConfirmation(): void
    {
        Fortify::confirmPasswordsUsing(function (User $user, ?string $password): bool {
            $key = 'confirm-password:'.$user->getKey();

            if (RateLimiter::tooManyAttempts($key, 5)) {
                throw ValidationException::withMessages([
                    'password' => [__('Too many tries. Please wait :seconds seconds, then try again.', ['seconds' => RateLimiter::availableIn($key)])],
                ]);
            }

            $provider = Auth::createUserProvider(config('auth.guards.web.provider'));
            $confirmed = $provider !== null && $password !== null && $password !== ''
                && $provider->validateCredentials($user, ['password' => $password]);

            if ($confirmed) {
                RateLimiter::clear($key);
            } else {
                RateLimiter::hit($key, 60);
            }

            return $confirmed;
        });
    }
}
