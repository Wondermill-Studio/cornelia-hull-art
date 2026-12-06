<?php

namespace Tests\Feature\Security;

use App\Actions\Account\ResetTwoFactor;
use App\Actions\Fortify\ResetUserPassword;
use App\Enums\ActivityAction;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Models\ActivityLogEntry;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\SignInPaused;
use App\Security\SignInLimits;
use App\Security\TrustedDevices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Tests\Support\FakesPasskeyVerification;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * Security review M-2 (R-3) and M-3: limits on guessing passwords and codes
 * per account (App\Security\SignInLimits), on top of the routes' per-minute
 * limits.
 */
class SignInLimitsTest extends TestCase
{
    use FakesPasskeyVerification, RefreshDatabase, TwoFactorCodes;

    private const PAUSED_PASSWORD = 'Too many wrong passwords for this account, so signing in with a password is paused.';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    // Addresses (M-2 a).

    /**
     * R-3, as the reviewer wrote it.
     */
    public function test_the_sign_in_limit_cannot_be_dodged_by_respelling_the_address(): void
    {
        $user = User::factory()->editor()->create(['email' => 'cornelia@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.store'), ['email' => 'cornelia@example.com', 'password' => 'wrong-'.$i]);
        }

        // Control: the sixth try with the same spelling is refused.
        $this->post(route('login.store'), ['email' => 'cornelia@example.com', 'password' => 'password'])
            ->assertTooManyRequests();

        // Same account, same IP, a zero-width space inside the address.
        $respelled = "corn\u{200B}elia@example.com";
        $response = $this->post(route('login.store'), ['email' => $respelled, 'password' => 'password']);

        $this->assertNotSame($user->id, session('login.id'), 'A sixth try within the minute, respelled, reached the password check and the code challenge for '.$user->email);
        $response->assertTooManyRequests();
    }

    public function test_an_address_outside_printable_ascii_is_refused_like_a_wrong_password(): void
    {
        $user = User::factory()->editor()->create(['email' => 'cornelia@example.com']);

        // (A NUL or space at either end is trimmed by Fortify before this, so
        // it is the real address, not a respelling.)
        foreach (["corn\u{200B}elia@example.com", "cornelia\u{200D}@example.com", 'cornélia@example.com', "corn\u{0000}elia@example.com", "cornelia\u{00AD}@example.com"] as $address) {
            RateLimiter::clear(md5('login'.SignInLimits::addressKey($address).'|127.0.0.1'));

            // The right password: refused all the same, with the usual words.
            $this->post(route('login.store'), ['email' => $address, 'password' => 'password'])
                ->assertSessionHasErrors(['email' => __('auth.failed')])
                ->assertSessionMissing('login.id');
            $this->assertGuest();
        }

        // Each of those counted against the account's own address and IP.
        RateLimiter::clear(md5('login'.SignInLimits::addressKey('cornelia@example.com').'|127.0.0.1'));
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.store'), ['email' => "c\u{200B}ornelia@example.com", 'password' => 'password']);
        }
        $this->post(route('login.store'), ['email' => 'cornelia@example.com', 'password' => 'password'])
            ->assertTooManyRequests();
        $this->assertNotNull($user);
    }

    // Twenty wrong passwords an hour per account (M-2 b).

    public function test_twenty_wrong_passwords_from_anywhere_pause_the_password_for_the_hour(): void
    {
        $user = User::factory()->editor()->create(['email' => 'cornelia@example.com']);

        $this->wrongPasswords($user, SignInLimits::PASSWORD_FAILURES);

        // The right password, from yet another IP and spelling: paused.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.250'])
            ->post(route('login.store'), ['email' => 'CORNELIA@example.com', 'password' => 'password'])
            ->assertSessionHasErrors('email')
            ->assertSessionMissing('login.id');
        $this->assertStringStartsWith(self::PAUSED_PASSWORD, (string) session('errors')?->first('email'));
        $this->assertGuest();

        // She hears of it once, and the activity log says so once.
        Notification::assertSentToTimes($user, SignInPaused::class, 1);
        Notification::assertSentTo($user, SignInPaused::class, fn (SignInPaused $n) => $n->kind === 'password');
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::SignInPaused)->count());

        // An hour after the first wrong one, the password works again.
        $this->travel(SignInLimits::PASSWORD_WINDOW_SECONDS + 1)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.251'])
            ->post(route('login.store'), ['email' => 'cornelia@example.com', 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
    }

    public function test_while_paused_a_trusted_device_and_a_passkey_still_sign_her_in(): void
    {
        $user = User::factory()->editor()->create();
        $token = TrustedDevices::newToken();
        TrustedDevice::factory()->for($user)->withToken($token)->create();
        $this->wrongPasswords($user, SignInLimits::PASSWORD_FAILURES);

        // Her own trusted laptop, with the right password.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.250'])
            ->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($user);

        // A passkey.
        Auth::logout();
        $this->flushSession();
        $this->passkeyVerifiesAs($user);
        $this->postJson(route('passkey.login'), $this->passkeyAssertion())->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_unknown_address_is_paused_the_same_way(): void
    {
        $this->wrongPasswordsFor('nobody@example.com', SignInLimits::PASSWORD_FAILURES);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.250'])
            ->post(route('login.store'), ['email' => 'nobody@example.com', 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertStringStartsWith(self::PAUSED_PASSWORD, (string) session('errors')?->first('email'));
        Notification::assertNothingSent();
    }

    public function test_a_new_password_by_email_ends_the_pause(): void
    {
        $user = User::factory()->editor()->create();
        $this->wrongPasswords($user, SignInLimits::PASSWORD_FAILURES);

        app(ResetUserPassword::class)->reset($user, ['password' => 'a-brand-new-password-1', 'password_confirmation' => 'a-brand-new-password-1']);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.250'])
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'a-brand-new-password-1'])
            ->assertRedirect(route('two-factor.login'));
    }

    // Twenty wrong codes a day per account (M-3).

    public function test_wrong_codes_are_logged_once_per_burst_and_never_the_code(): void
    {
        $user = User::factory()->editor()->create();

        $this->waitForCode($user);
        $this->post(route('two-factor.login.store'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post(route('two-factor.login.store'), ['recovery_code' => 'not-a-real-code'])->assertSessionHasErrors('recovery_code');
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::WrongSignInCode)->count());

        $this->travel(16)->minutes();
        $this->waitForCode($user);
        $this->post(route('two-factor.login.store'), ['code' => '111111'])->assertSessionHasErrors('code');

        $entries = ActivityLogEntry::query()->where('action', ActivityAction::WrongSignInCode)->get();
        $this->assertCount(2, $entries);
        $summaries = $entries->pluck('summary')->implode(' ');
        $this->assertStringNotContainsString('000000', $summaries);
        $this->assertStringNotContainsString('111111', $summaries);
        $this->assertStringNotContainsString('not-a-real-code', $summaries);
        // Both kinds of wrong code counted.
        $this->assertSame(3, RateLimiter::attempts('sign-in-code:account:'.$user->id));
    }

    public function test_the_twentieth_wrong_code_pauses_codes_for_the_day_and_tells_her_once(): void
    {
        $user = User::factory()->editor()->create();
        $recoveryCode = $this->recoveryCodesOf($user)[0];
        RateLimiter::increment('sign-in-code:account:'.$user->id, SignInLimits::CODE_WINDOW_SECONDS, SignInLimits::CODE_FAILURES - 1);

        $this->waitForCode($user);
        $this->post(route('two-factor.login.store'), ['code' => '000000'])->assertSessionHasErrors('code');

        Notification::assertSentToTimes($user, SignInPaused::class, 1);
        Notification::assertSentTo($user, SignInPaused::class, fn (SignInPaused $n) => $n->kind === 'code');
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::SignInPaused)->count());

        // The right code, and a recovery code: refused, in plain words.
        $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])
            ->assertRedirect(route('two-factor.login'))
            ->assertSessionHasErrors('code');
        $this->assertStringStartsWith('Too many wrong codes have been typed for this account', (string) session('errors')?->first('code'));
        $this->post(route('two-factor.login.store'), ['recovery_code' => $recoveryCode])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
        $this->assertContains($recoveryCode, $this->recoveryCodesOf($user), 'A refused recovery code is not used up.');
        Notification::assertSentToTimes($user, SignInPaused::class, 1);

        // A passkey still signs in.
        $this->passkeyVerifiesAs($user);
        $this->postJson(route('passkey.login'), $this->passkeyAssertion())->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_codes_work_again_after_the_day_or_an_owners_reset(): void
    {
        $user = User::factory()->editor()->create();
        RateLimiter::increment('sign-in-code:account:'.$user->id, SignInLimits::CODE_WINDOW_SECONDS, SignInLimits::CODE_FAILURES);

        $this->waitForCode($user);
        $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])->assertSessionHasErrors('code');

        $this->travel(SignInLimits::CODE_WINDOW_SECONDS + 1)->seconds();
        $this->waitForCode($user);
        $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($user);

        // Paused again; this time an owner resets her two-factor.
        $other = User::factory()->editor()->create();
        RateLimiter::increment('sign-in-code:account:'.$other->id, SignInLimits::CODE_WINDOW_SECONDS, SignInLimits::CODE_FAILURES);
        app(ResetTwoFactor::class)(User::factory()->owner()->create(), $other);
        $this->assertFalse(SignInLimits::codesPaused($other));
    }

    public function test_the_per_minute_limit_on_codes_stays(): void
    {
        $user = User::factory()->editor()->create();
        $this->waitForCode($user);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('two-factor.login.store'), ['code' => '000000']);
        }

        $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])->assertTooManyRequests();
        $this->assertSame(TwoFactorChallengeController::class, get_class(app(TwoFactorAuthenticatedSessionController::class)));
    }

    private function waitForCode(User $user): void
    {
        Auth::logout();
        $this->flushSession();
        RateLimiter::clear(md5('login'.SignInLimits::addressKey($user->email).'|127.0.0.1'));

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
    }

    private function wrongPasswords(User $user, int $count): void
    {
        $this->wrongPasswordsFor($user->email, $count);
    }

    /**
     * Wrong passwords from a spread of IPs and spellings, four per IP, so the
     * per-minute limit of the route never steps in.
     */
    private function wrongPasswordsFor(string $email, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.intdiv($i, 4)])
                ->post(route('login.store'), ['email' => $i % 2 === 0 ? $email : strtoupper($email), 'password' => 'wrong-'.$i])
                ->assertSessionHasErrors('email');
        }
    }
}
