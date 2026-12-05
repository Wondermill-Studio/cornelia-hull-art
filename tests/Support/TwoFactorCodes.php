<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

/**
 * Real codes from a person's authenticator app, for tests that sign in
 * through the real forms (UserFactory gives everyone a secret of their own).
 *
 * Fortify refuses a code that has been used once (replay protection keyed by
 * the code), and accepts the codes of the 30-second steps either side of now.
 * So a test that signs in twice uses step 0 and then step 1.
 */
trait TwoFactorCodes
{
    protected function codeFor(User $user, int $step = 0): string
    {
        $engine = new Google2FA;
        $secret = (string) Fortify::currentEncrypter()->decrypt((string) $user->fresh()?->two_factor_secret);

        return $engine->oathTotp($secret, $engine->getTimestamp() + $step);
    }

    /**
     * @return list<string>
     */
    protected function recoveryCodesOf(User $user): array
    {
        /** @var list<string> */
        return $user->fresh()?->recoveryCodes() ?? [];
    }

    /**
     * The password, then the code: the whole two-factor sign-in.
     *
     * @param  array<string, mixed>  $challenge  More fields for the challenge, such as trust_device.
     */
    protected function signInWithCode(User $user, int $step = 0, array $challenge = [], string $password = 'password'): TestResponse
    {
        $this->post(route('login.store'), ['email' => $user->email, 'password' => $password])
            ->assertRedirect(route('two-factor.login'));

        return $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user, $step), ...$challenge]);
    }
}
