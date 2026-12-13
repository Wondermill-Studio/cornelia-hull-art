<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\NewPasswordController;
use App\Models\User;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Http\Controllers\NewPasswordController as FortifyNewPasswordController;
use Tests\TestCase;

/**
 * Security review A6 (c): "Choose a new password" (POST /reset-password) is
 * limited per network address and per email address
 * (App\Http\Controllers\Auth\NewPasswordController). Past a limit the form
 * says so in words, and nothing is checked: the broker, with its timebox
 * and password hashing, is not reached.
 */
class ResetPasswordLimitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_route_uses_the_studios_controller(): void
    {
        $this->assertInstanceOf(NewPasswordController::class, app(FortifyNewPasswordController::class));
    }

    public function test_five_tries_a_minute_from_one_network_address(): void
    {
        $user = User::factory()->editor()->create();
        $token = Password::broker()->createToken($user);

        for ($i = 1; $i <= NewPasswordController::PER_IP_PER_MINUTE; $i++) {
            $this->choose("someone{$i}@example.com", 'wrong-token')
                ->assertSessionHasErrors(['email' => __(Password::INVALID_USER)]);
        }

        // The sixth, even with her right token: refused in words, unchecked.
        $this->choose($user->email, $token)
            ->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Too many tries. Please wait 1 minute', (string) session('errors')?->first('email'));
        $this->assertTrue(Password::broker()->tokenExists($user, $token), 'The token was checked and used.');

        // From another address it works.
        $this->choose($user->email, $token, '198.51.100.20')->assertSessionHasNoErrors()->assertRedirect(route('login'));
    }

    public function test_ten_tries_an_hour_for_one_email_address_from_anywhere(): void
    {
        $user = User::factory()->editor()->create();
        $token = Password::broker()->createToken($user);
        $real = Password::broker();
        $checked = $this->countBrokerResets($real);

        for ($i = 1; $i <= NewPasswordController::PER_ADDRESS_PER_HOUR; $i++) {
            $this->choose(strtoupper($user->email), 'wrong-token', "203.0.113.{$i}")
                ->assertSessionHasErrors('email');
        }
        $this->assertSame(NewPasswordController::PER_ADDRESS_PER_HOUR, $checked->count);

        $this->choose($user->email, $token, '203.0.113.99')->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Too many tries. Please wait', (string) session('errors')?->first('email'));
        $this->assertSame(NewPasswordController::PER_ADDRESS_PER_HOUR, $checked->count, 'The broker was reached past the limit.');

        // An hour later, with a link still in time, it works.
        $this->travel(61)->minutes();
        $fresh = $real->createToken($user);
        $this->choose($user->email, $fresh, '203.0.113.100')->assertSessionHasNoErrors();
    }

    private function choose(string $email, string $token, string $ip = '127.0.0.1'): TestResponse
    {
        $this->flushSession();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post(route('password.update'), [
            'token' => $token,
            'email' => $email,
            'password' => 'a-brand-new-password-1',
            'password_confirmation' => 'a-brand-new-password-1',
        ]);
    }

    /**
     * Counts the times the password broker is asked to reset.
     */
    private function countBrokerResets(\Illuminate\Auth\Passwords\PasswordBroker $real): object
    {
        $counter = new class
        {
            public int $count = 0;
        };

        Password::shouldReceive('broker')->andReturnUsing(function () use ($real, $counter): PasswordBroker {
            return new class($real, $counter) implements PasswordBroker
            {
                public function __construct(private readonly PasswordBroker $real, private readonly object $counter) {}

                public function sendResetLink(array $credentials, ?\Closure $callback = null)
                {
                    return $this->real->sendResetLink($credentials, $callback);
                }

                public function reset(array $credentials, \Closure $callback)
                {
                    $this->counter->count++;

                    return $this->real->reset($credentials, $callback);
                }
            };
        });

        return $counter;
    }
}
