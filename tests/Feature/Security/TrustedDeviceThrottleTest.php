<?php

namespace Tests\Feature\Security;

use App\Models\TrustedDevice;
use App\Models\User;
use App\Security\SignInLimits;
use App\Security\TrustedDevices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * Follow-up security review: the trusted-device exemption from the
 * account-wide pause on wrong passwords (SignInLimits,
 * RedirectIfTwoFactorAuthenticatable::handle lines 81-88).
 *
 * The owner asked that possession of a trusted-device token "cannot
 * independently authenticate a user or undermine brute-force protections".
 */
class TrustedDeviceThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const PAUSED = 'Too many wrong passwords for this account, so signing in with a password is paused.';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    /**
     * Security review A1, found failing and fixed (SignInLimits,
     * DEVICE_FAILURES_WHILE_PAUSED). While the account is paused, a
     * browser holding a valid trusted-device cookie of the account gets its
     * password checked on every request; a wrong one is answered "wrong
     * password", not "paused". The only limit left is the route's five a
     * minute per address and IP, so whoever has copied the cookie (but not
     * the password) guesses without the twenty-an-hour cap, from as many
     * IPs as they have. With the right guess, the cookie then skips the code.
     */
    public function test_a_trusted_cookie_does_not_reopen_password_guessing_while_paused(): void
    {
        $user = User::factory()->editor()->create();
        $token = TrustedDevices::newToken();
        TrustedDevice::factory()->for($user)->withToken($token)->create();

        $this->pause($user);

        $checked = 0;
        for ($i = 1; $i <= 30; $i++) {
            $this->flushSession();
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->withCookie(TrustedDevices::cookieName(), $token)
                ->post(route('login.store'), ['email' => $user->email, 'password' => "guess-{$i}"])
                ->assertSessionHasErrors('email');

            if ($this->firstEmailError() === __('auth.failed')) {
                $checked++;
            }
        }

        // A fix may reasonably allow the trusted browser a few tries of its
        // own; it must not leave the password open to guessing.
        $this->assertLessThanOrEqual(
            5,
            $checked,
            "While sign-in by password was paused, the password was checked {$checked} times out of 30 for a browser holding the trusted cookie (30 IPs).",
        );
    }

    /**
     * Control: the exemption needs an unexpired device of
     * this very account. Pins the account binding of the exemption, which
     * no existing test covers (a mutation that exempts any browser that
     * merely sends a cookie of the right name survives the existing suite).
     */
    public function test_only_this_accounts_unexpired_device_lifts_the_pause(): void
    {
        $user = User::factory()->editor()->create();
        $other = User::factory()->editor()->create();
        $othersToken = TrustedDevices::newToken();
        TrustedDevice::factory()->for($other)->withToken($othersToken)->create();
        $expiredToken = TrustedDevices::newToken();
        TrustedDevice::factory()->for($user)->withToken($expiredToken)->expired()->create();

        $this->pause($user);

        $cookies = [
            'another account\'s device' => $othersToken,
            'her own expired device' => $expiredToken,
            'a well-formed forgery' => TrustedDevices::newToken(),
            'garbage' => 'not-a-token',
        ];

        $i = 0;
        foreach ($cookies as $label => $value) {
            $i++;
            $this->flushSession();
            $this->withServerVariables(['REMOTE_ADDR' => "192.0.2.{$i}"])
                ->withCookie(TrustedDevices::cookieName(), $value)
                ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
                ->assertSessionHasErrors('email');

            $this->assertStringStartsWith(self::PAUSED, $this->firstEmailError(), "{$label}: lifted the pause.");
            $this->assertGuest();
        }
    }

    private function firstEmailError(): string
    {
        $errors = session('errors');

        if ($errors instanceof ViewErrorBag) {
            return (string) $errors->first('email');
        }

        // Flashed but not yet turned into a bag (array session in tests).
        return is_array($errors) ? (string) (data_get($errors, 'default.email.0') ?? data_get($errors, 'email.0') ?? '') : '';
    }

    private function pause(User $user): void
    {
        for ($i = 1; $i <= SignInLimits::PASSWORD_FAILURES; $i++) {
            $this->flushSession();
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
                ->post(route('login.store'), ['email' => $user->email, 'password' => "wrong-{$i}"]);
        }

        $this->assertTrue(SignInLimits::passwordPaused($user, $user->email), 'The account was not paused by the set-up.');
    }
}
