<?php

namespace Tests\Feature\Security;

use App\Enums\ActivityAction;
use App\Models\ActivityLogEntry;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\SignInPaused;
use App\Security\SignInLimits;
use App\Security\TrustedDevices;
use ArrayObject;
use Closure;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * Security review A1 and A2: every try takes its turn (an atomic step of
 * the cache) before the password or code is checked, a right answer gives
 * its turn back and nothing more, and a trusted device has a few tries of
 * its own while the account is paused (App\Security\SignInLimits).
 */
class SignInTurnsTest extends TestCase
{
    use RefreshDatabase, TwoFactorCodes;

    private const PAUSED = 'Too many wrong passwords for this account, so signing in with a password is paused.';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    // A2: the turn is taken first.

    public function test_the_password_is_checked_only_after_its_turn_is_taken(): void
    {
        $user = User::factory()->editor()->create();
        $key = 'sign-in-password:account:'.$user->id;
        RateLimiter::increment($key, SignInLimits::PASSWORD_WINDOW_SECONDS, 7);

        $seen = $this->countsWhenThePasswordIsChecked(fn (): int => (int) RateLimiter::attempts($key));

        $this->signIn($user, 'wrong', '192.0.2.1');
        $this->assertSame(8, $seen[0] ?? null, 'The wrong password was checked before its try was counted.');
        $this->assertSame(8, RateLimiter::attempts($key));

        $seen = $this->countsWhenThePasswordIsChecked(fn (): int => (int) RateLimiter::attempts($key));

        $this->signIn($user, 'password', '192.0.2.2')->assertRedirect(route('two-factor.login'));
        $this->assertSame(9, $seen[0] ?? null, 'The right password was checked before its try was counted.');
        // Its turn given back; the wrong one before it still counts.
        $this->assertSame(8, RateLimiter::attempts($key));
    }

    public function test_tries_in_flight_at_once_get_no_more_checks_than_the_limit(): void
    {
        $user = User::factory()->editor()->create();

        // Thirty tries taking their turns before any has been checked, as
        // thirty parallel requests would.
        $allowed = 0;
        for ($i = 0; $i < 30; $i++) {
            $allowed += SignInLimits::reservePassword($user, $user->email) ? 1 : 0;
        }
        $this->assertSame(SignInLimits::PASSWORD_FAILURES, $allowed);

        $codes = 0;
        for ($i = 0; $i < 30; $i++) {
            $codes += SignInLimits::reserveCode($user) ? 1 : 0;
        }
        $this->assertSame(SignInLimits::CODE_FAILURES, $codes);

        $device = TrustedDevice::factory()->for($user)->create();
        $tries = 0;
        for ($i = 0; $i < 10; $i++) {
            $tries += SignInLimits::reserveDeviceWhilePaused($device) ? 1 : 0;
        }
        $this->assertSame(SignInLimits::DEVICE_FAILURES_WHILE_PAUSED, $tries);
    }

    /**
     * Two tries at once, in a fixed order: while the twentieth wrong password
     * is being checked, another arrives. With a check before the password
     * and a count after it, both would see 19 and both be checked.
     */
    public function test_a_try_arriving_while_the_last_allowed_one_is_checked_is_refused(): void
    {
        $user = User::factory()->editor()->create();
        RateLimiter::increment('sign-in-password:account:'.$user->id, SignInLimits::PASSWORD_WINDOW_SECONDS, SignInLimits::PASSWORD_FAILURES - 1);

        $meanwhile = $this->countsWhenThePasswordIsChecked(
            fn (): int => SignInLimits::reservePassword($user, $user->email) ? 1 : 0,
        );

        $this->signIn($user, 'wrong', '192.0.2.1')->assertSessionHasErrors('email');

        $this->assertSame([0], $meanwhile->getArrayCopy(), 'A second try was let through while the last allowed one was being checked.');
    }

    public function test_a_right_password_never_clears_the_count(): void
    {
        $user = User::factory()->editor()->create();
        $key = 'sign-in-password:account:'.$user->id;

        $this->signIn($user, 'wrong-1', '192.0.2.1');
        $this->signIn($user, 'wrong-2', '192.0.2.2');
        for ($i = 3; $i <= 5; $i++) {
            $this->flushSession();
            $this->signIn($user, 'password', "192.0.2.{$i}")->assertRedirect(route('two-factor.login'));
        }

        $this->assertSame(2, RateLimiter::attempts($key));
    }

    public function test_the_code_is_checked_only_after_its_turn_is_taken(): void
    {
        $user = User::factory()->editor()->create();
        $key = 'sign-in-code:account:'.$user->id;
        RateLimiter::increment($key, SignInLimits::CODE_WINDOW_SECONDS, 4);

        $seen = [];
        $real = app(TwoFactorAuthenticationProvider::class);
        $this->app->instance(TwoFactorAuthenticationProvider::class, new class($real, function () use (&$seen, $key): void {
            $seen[] = (int) RateLimiter::attempts($key);
        }) implements TwoFactorAuthenticationProvider
        {

            public function __construct(private readonly TwoFactorAuthenticationProvider $real, private readonly Closure $spy) {}

            public function generateSecretKey()
            {
                return $this->real->generateSecretKey();
            }

            public function qrCodeUrl($companyName, $companyEmail, $secret)
            {
                return $this->real->qrCodeUrl($companyName, $companyEmail, $secret);
            }

            public function verify($secret, $code)
            {
                ($this->spy)();

                return $this->real->verify($secret, $code);
            }
        });

        $this->signIn($user, 'password', '192.0.2.1')->assertRedirect(route('two-factor.login'));
        $this->post(route('two-factor.login.store'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertSame([5], $seen, 'The wrong code was checked before its try was counted.');

        $seen = [];
        $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)])->assertRedirect(route('studio.home'));
        $this->assertSame([6], $seen, 'The right code was checked before its try was counted.');
        $this->assertSame(5, RateLimiter::attempts($key), 'The right code gives back its own turn and nothing more.');
    }

    // A1: a trusted device's own tries during a pause.

    public function test_while_paused_her_trusted_device_signs_her_in_within_its_few_tries(): void
    {
        $user = User::factory()->editor()->create();
        [$device, $token] = $this->trustedDevice($user);
        $this->pause($user);

        // Two typing mistakes on her own laptop, then the right password.
        for ($i = 1; $i < SignInLimits::DEVICE_FAILURES_WHILE_PAUSED; $i++) {
            $this->withCookie(TrustedDevices::cookieName(), $token)
                ->signIn($user, "typo-{$i}", "192.0.2.{$i}")
                ->assertSessionHasErrors(['email' => __('auth.failed')]);
        }
        $this->flushSession();
        $this->withCookie(TrustedDevices::cookieName(), $token)
            ->signIn($user, 'password', '192.0.2.9')
            ->assertRedirect(route('studio.home'));

        $this->assertAuthenticatedAs($user);
        $this->assertTrue(TrustedDevice::query()->whereKey($device->id)->exists());
        $this->assertSame(
            SignInLimits::DEVICE_FAILURES_WHILE_PAUSED - 1,
            RateLimiter::attempts('sign-in-password:device:'.$device->id),
            'The right password gives back its own turn and nothing more.',
        );
    }

    public function test_a_device_whose_tries_are_used_up_is_no_longer_trusted_and_she_is_told_once(): void
    {
        $user = User::factory()->editor()->create();
        [$device, $token] = $this->trustedDevice($user);
        $other = TrustedDevice::factory()->for($user)->create();
        $this->pause($user);
        $checks = 0;

        for ($i = 1; $i <= SignInLimits::DEVICE_FAILURES_WHILE_PAUSED; $i++) {
            $this->withCookie(TrustedDevices::cookieName(), $token)
                ->signIn($user, "guess-{$i}", "192.0.2.{$i}")
                ->assertSessionHasErrors(['email' => __('auth.failed')]);
        }

        // That device is no longer trusted; her other one still is.
        $this->assertFalse(TrustedDevice::query()->whereKey($device->id)->exists());
        $this->assertTrue(TrustedDevice::query()->whereKey($other->id)->exists());
        $entries = ActivityLogEntry::query()->where('action', ActivityAction::DeviceRevoked)->get();
        $this->assertCount(1, $entries);
        $this->assertStringContainsString('no longer trusted', (string) $entries->first()?->summary);
        $this->assertNull($entries->first()?->user_id, 'Logged as the system, not as anyone.');
        Notification::assertSentToTimes($user, SignInPaused::class, 2);
        Notification::assertSentTo($user, SignInPaused::class, fn (SignInPaused $n): bool => $n->kind === 'device' && $n->device === $device->label);

        // From then on, even the right password is not checked from it.
        $this->countsWhenThePasswordIsChecked(function () use (&$checks): int {
            return ++$checks;
        });
        for ($i = 10; $i < 13; $i++) {
            $this->flushSession();
            $this->withCookie(TrustedDevices::cookieName(), $token)
                ->signIn($user, $i === 12 ? 'password' : "guess-{$i}", "192.0.2.{$i}")
                ->assertSessionHasErrors('email');
            $this->assertStringStartsWith(self::PAUSED, (string) session('errors')?->first('email'));
        }
        $this->assertSame(0, $checks, 'The password was checked for a device that is no longer trusted.');
        $this->assertGuest();
        $this->assertCount(1, ActivityLogEntry::query()->where('action', ActivityAction::DeviceRevoked)->get());
        Notification::assertSentToTimes($user, SignInPaused::class, 2);
    }

    /**
     * Two wrong passwords on the same device at once, both past its tries:
     * the device is dropped once, logged once, and she is told once.
     */
    public function test_two_tries_ending_one_device_at_once_drop_it_once(): void
    {
        $user = User::factory()->editor()->create();
        [$device] = $this->trustedDevice($user);
        for ($i = 0; $i <= SignInLimits::DEVICE_FAILURES_WHILE_PAUSED; $i++) {
            SignInLimits::reserveDeviceWhilePaused($device);
        }

        // Both requests loaded the device before either dropped it.
        SignInLimits::passwordFailed($user, $user->email, $device);
        SignInLimits::passwordFailed($user, $user->email, $device);

        $this->assertSame(0, $user->trustedDevices()->count());
        $this->assertCount(1, ActivityLogEntry::query()->where('action', ActivityAction::DeviceRevoked)->get());
        Notification::assertSentToTimes($user, SignInPaused::class, 1);
    }

    public function test_a_second_device_used_up_the_same_day_sends_no_second_email(): void
    {
        $user = User::factory()->editor()->create();
        [, $first] = $this->trustedDevice($user);
        [, $second] = $this->trustedDevice($user);
        $this->pause($user);

        foreach ([$first, $second] as $n => $token) {
            for ($i = 1; $i <= SignInLimits::DEVICE_FAILURES_WHILE_PAUSED; $i++) {
                $this->withCookie(TrustedDevices::cookieName(), $token)
                    ->signIn($user, "guess-{$n}-{$i}", "192.0.2.{$n}{$i}");
            }
        }

        $this->assertSame(0, $user->trustedDevices()->count());
        $this->assertCount(2, ActivityLogEntry::query()->where('action', ActivityAction::DeviceRevoked)->get());
        // One about the pause, one about a device: no more that day.
        Notification::assertSentToTimes($user, SignInPaused::class, 2);
    }

    /**
     * Records, each time a password is checked, what $count says then.
     *
     * @param  Closure(): int  $count
     * @return ArrayObject<int, int> filled in as passwords are checked
     */
    private function countsWhenThePasswordIsChecked(Closure $count): ArrayObject
    {
        /** @var ArrayObject<int, int> $seen */
        $seen = new ArrayObject;
        $real = $this->app->make('hash');

        Hash::swap(new class($real, function () use ($seen, $count): void {
            $seen->append($count());
        }) implements Hasher
        {

            public function __construct(private readonly Hasher $real, private readonly Closure $spy) {}

            public function info($hashedValue)
            {
                return $this->real->info($hashedValue);
            }

            public function make($value, array $options = [])
            {
                return $this->real->make($value, $options);
            }

            public function check($value, $hashedValue, array $options = [])
            {
                ($this->spy)();

                return $this->real->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = [])
            {
                return $this->real->needsRehash($hashedValue, $options);
            }
        });

        return $seen;
    }

    /**
     * @return TestResponse<Response>
     */
    private function signIn(User $user, string $password, string $ip): TestResponse
    {
        Auth::forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post(route('login.store'), ['email' => $user->email, 'password' => $password]);
    }

    /**
     * @return array{TrustedDevice, string}
     */
    private function trustedDevice(User $user): array
    {
        $token = TrustedDevices::newToken();

        return [TrustedDevice::factory()->for($user)->withToken($token)->create(), $token];
    }

    private function pause(User $user): void
    {
        for ($i = 1; $i <= SignInLimits::PASSWORD_FAILURES; $i++) {
            $this->flushSession();
            $this->signIn($user, "wrong-{$i}", "198.51.100.{$i}");
        }

        $this->flushSession();
        $this->assertTrue(SignInLimits::passwordPaused($user, $user->email));
        Notification::assertSentToTimes($user, SignInPaused::class, 1);
    }
}
