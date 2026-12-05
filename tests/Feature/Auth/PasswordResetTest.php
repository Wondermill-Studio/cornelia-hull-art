<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\Support\ReadsStoredSessions;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use ReadsStoredSessions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::resetPasswords());
    }

    public function test_reset_password_link_screen_can_be_rendered()
    {
        $response = $this->get(route('password.request'));

        $response->assertOk();
    }

    public function test_reset_password_link_can_be_requested()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_reset_password_screen_can_be_rendered()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
            $response = $this->get(route('password.reset', $notification->token));

            $response->assertOk();

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $response = $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login'));

            return true;
        });
    }

    public function test_password_cannot_be_reset_with_invalid_token(): void
    {
        $user = User::factory()->create();

        $response = $this->post(route('password.update'), [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ]);

        $response->assertSessionHasErrors('email');
    }

    // The reset page's address holds the token: it is kept out of the stored
    // session (App\Http\Middleware\StartSession), and a failed form goes
    // back to the page explicitly (App\Http\Responses\PasswordResetFailure).

    public function test_the_reset_token_is_not_written_into_the_stored_session(): void
    {
        $this->storeSessionsInDatabase();
        $user = User::factory()->editor()->create();
        $token = Password::broker()->createToken($user);

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))->assertOk();

        $this->assertStringNotContainsString($token, $this->storedSessions());
    }

    public function test_a_mistyped_new_password_goes_back_to_the_reset_page_with_the_message(): void
    {
        $this->storeSessionsInDatabase();
        $user = User::factory()->editor()->create();
        $token = Password::broker()->createToken($user);
        $page = route('password.reset', ['token' => $token, 'email' => $user->email]);

        $this->get($page)->assertOk();

        // No Referer: the way back must not depend on the browser sending one.
        $data = [
            'token' => $token,
            'email' => $user->email,
            'password' => 'a-new-long-password',
            'password_confirmation' => 'something-else',
        ];
        $this->post(route('password.update'), $data)->assertRedirect($page)->assertSessionHasErrors('password');
        // The address is kept as old input; the token is not.
        $this->assertSame($user->email, session('_old_input.email'));
        $this->assertStringNotContainsString($token, $this->storedSessions());

        // Followed, it is the reset page again, with the message.
        $this->followingRedirects()->post(route('password.update'), $data)
            ->assertOk()
            ->assertInertia(fn (Assert $inertia) => $inertia
                ->component('auth/reset-password')
                ->where('token', $token)
                ->where('email', $user->email)
                ->has('errors.password'));

        $this->assertTrue(Hash::check('password', (string) $user->fresh()?->password));
    }

    public function test_a_refused_reset_goes_back_to_the_reset_page_with_the_message(): void
    {
        $user = User::factory()->editor()->create();
        $wrong = str_repeat('a1', 32);

        $this->post(route('password.update'), [
            'token' => $wrong,
            'email' => $user->email,
            'password' => 'a-new-long-password',
            'password_confirmation' => 'a-new-long-password',
        ])->assertRedirect(route('password.reset', ['token' => $wrong, 'email' => $user->email]))
            ->assertSessionHasErrors('email');
    }

    public function test_a_garbled_token_goes_to_ask_for_a_new_link(): void
    {
        $user = User::factory()->editor()->create();

        $this->post(route('password.update'), [
            'token' => '../not a token',
            'email' => $user->email,
            'password' => 'a-new-long-password',
            'password_confirmation' => 'a-new-long-password',
        ])->assertRedirect(route('password.request'))->assertSessionHasErrors('email');
    }

    public function test_a_reset_link_answers_the_same_whether_or_not_the_address_has_an_account(): void
    {
        $user = User::factory()->editor()->create();
        $wrong = str_repeat('a1', 32);

        $answer = function (string $email) use ($wrong): array {
            $response = $this->post(route('password.update'), [
                'token' => $wrong,
                'email' => $email,
                'password' => 'a-new-long-password',
                'password_confirmation' => 'a-new-long-password',
            ]);

            $errors = json_decode((string) json_encode(session('errors')), true);
            session()->flush();

            return [$response->getStatusCode(), $errors];
        };

        $known = $answer($user->email);
        $unknown = $answer('nobody-here@example.test');

        $this->assertSame($known, $unknown);
        $this->assertStringContainsString('no longer works', (string) json_encode($known[1]));
    }
}
