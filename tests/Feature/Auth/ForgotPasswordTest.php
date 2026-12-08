<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Security review L-2 (R-5): "Forgot password" answers every request the
 * same way, so it says nothing about which addresses have accounts, and it
 * is limited per IP and per address without saying so
 * (App\Http\Controllers\Auth\PasswordResetLinkController).
 */
class ForgotPasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    /**
     * R-5, as the reviewer wrote it.
     */
    public function test_forgot_password_does_not_reveal_whether_an_address_has_an_account(): void
    {
        $user = User::factory()->editor()->create();

        $known = $this->post(route('password.email'), ['email' => $user->email]);
        $this->flushSession();
        $unknown = $this->post(route('password.email'), ['email' => 'nobody-here@example.com']);

        $known->assertSessionHasNoErrors();
        $unknown->assertSessionHasNoErrors();
    }

    public function test_known_unknown_disabled_odd_and_limited_addresses_all_get_the_same_answer(): void
    {
        $user = User::factory()->editor()->create(['email' => 'cornelia@example.com']);
        $disabled = User::factory()->editor()->disabled()->create();

        $expected = $this->ask('cornelia@example.com');
        Notification::assertSentToTimes($user, ResetPassword::class, 1);

        foreach ([
            'unknown' => 'nobody-here@example.com',
            'disabled' => $disabled->email,
            'not ASCII' => 'cornélia@example.com',
        ] as $label => $address) {
            $this->assertSameAnswer($expected, $this->ask($address), $label);
        }

        // Past the hourly limit for her address: the same answer, no email.
        // (Minutes apart: the broker itself sends one link a minute per
        // person, config auth.passwords.users.throttle, also silently now.)
        for ($i = 1; $i < PasswordResetLinkController::PER_ADDRESS_PER_HOUR; $i++) {
            $this->travel(61)->seconds();
            $this->ask('Cornelia@Example.com');
        }
        $this->travel(61)->seconds();
        Notification::assertSentToTimes($user, ResetPassword::class, PasswordResetLinkController::PER_ADDRESS_PER_HOUR);
        $this->assertSameAnswer($expected, $this->ask('cornelia@example.com'), 'limited');
        Notification::assertSentToTimes($user, ResetPassword::class, PasswordResetLinkController::PER_ADDRESS_PER_HOUR);
        Notification::assertNotSentTo($disabled, ResetPassword::class);

        // A malformed address is a form error, which depends only on what was
        // typed: Laravel's email rule already refuses a zero-width space, for
        // an address with an account as for one without.
        $this->post(route('password.email'), ['email' => 'not an address'])->assertSessionHasErrors('email');
        $this->assertSame(
            $this->ask("corn\u{200B}elia@example.com"),
            $this->ask("nob\u{200B}ody-here@example.com"),
        );
        Notification::assertSentToTimes($user, ResetPassword::class, PasswordResetLinkController::PER_ADDRESS_PER_HOUR);
    }

    public function test_the_limit_per_ip_stops_sending_without_saying_so(): void
    {
        $users = User::factory()->editor()->count(PasswordResetLinkController::PER_IP_PER_MINUTE + 1)->create();
        $expected = null;

        foreach ($users as $user) {
            $answer = $this->ask($user->email);
            $expected ??= $answer;
            $this->assertSameAnswer($expected, $answer, $user->email);
        }

        foreach ($users->take(PasswordResetLinkController::PER_IP_PER_MINUTE) as $user) {
            Notification::assertSentTo($user, ResetPassword::class);
        }
        Notification::assertNotSentTo($users->last(), ResetPassword::class);

        // From another IP, it is sent.
        $this->flushSession();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->post(route('password.email'), ['email' => $users->last()->email]);
        Notification::assertSentTo($users->last(), ResetPassword::class);

        // And a minute later from the first.
        $this->travel(61)->seconds();
        $late = User::factory()->editor()->create();
        $this->ask($late->email);
        Notification::assertSentTo($late, ResetPassword::class);
    }

    public function test_json_requests_get_the_same_answer_too(): void
    {
        $user = User::factory()->editor()->create();

        $known = $this->postJson(route('password.email'), ['email' => $user->email])->assertOk();
        $unknown = $this->postJson(route('password.email'), ['email' => 'nobody-here@example.com'])->assertOk();

        $this->assertSame($known->json(), $unknown->json());
    }

    /**
     * @return array{int, string|null, mixed, mixed}
     */
    private function ask(string $email): array
    {
        $this->flushSession();
        $response = $this->from(route('password.request'))->post(route('password.email'), ['email' => $email]);

        return $this->answer($response);
    }

    /**
     * @return array{int, string|null, mixed, mixed}
     */
    private function answer(TestResponse $response): array
    {
        return [
            $response->getStatusCode(),
            $response->headers->get('Location'),
            $response->getSession()?->get('status'),
            $response->getSession()?->get('errors'),
        ];
    }

    /**
     * @param  array{int, string|null, mixed, mixed}  $expected
     * @param  array{int, string|null, mixed, mixed}  $actual
     */
    private function assertSameAnswer(array $expected, array $actual, string $label): void
    {
        $this->assertSame($expected, $actual, "{$label}: answered differently.");
        $this->assertNull($actual[3], "{$label}: an error was shown.");
        $this->assertSame(PasswordResetLinkController::ANSWER, $actual[2], "{$label}: not the usual answer.");
    }
}
