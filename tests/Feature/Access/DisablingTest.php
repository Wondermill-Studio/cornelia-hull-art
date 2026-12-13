<?php

namespace Tests\Feature\Access;

use App\Actions\People\DisablePerson;
use App\Actions\People\EnablePerson;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Support\FakesPasskeyVerification;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * Disabling a person (plan section 9, "Accounts"): it ends their sessions at
 * once, and nothing later gets them back in: not a surviving session, not a
 * "remember me" cookie, not their password, not a passkey, not a password
 * reset.
 */
class DisablingTest extends TestCase
{
    use FakesPasskeyVerification, RefreshDatabase, TwoFactorCodes;

    public function test_disabling_sets_the_date_and_deletes_that_persons_sessions_only(): void
    {
        config(['session.driver' => 'database']);

        $owner = User::factory()->owner()->create();
        $editor = User::factory()->editor()->create();

        foreach ([[$editor, 'editor-laptop'], [$editor, 'editor-phone'], [$owner, 'owner-laptop']] as [$user, $id]) {
            DB::table('sessions')->insert([
                'id' => $id, 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
                'user_agent' => 'test', 'payload' => '', 'last_activity' => time(),
            ]);
        }

        app(DisablePerson::class)($owner, $editor);

        $this->assertTrue($editor->fresh()?->isDisabled());
        $this->assertSame(['owner-laptop'], DB::table('sessions')->pluck('id')->all());
    }

    public function test_the_session_driver_is_the_database_outside_tests(): void
    {
        // RevokeAccess can only delete sessions it can list. The tests use
        // the array driver (phpunit.xml); the application default is the
        // database, and the dev stack and production must keep it.
        $this->assertStringContainsString("env('SESSION_DRIVER', 'database')", (string) file_get_contents(base_path('config/session.php')));
    }

    public function test_disabling_invalidates_remember_me(): void
    {
        $owner = User::factory()->owner()->create();
        $editor = User::factory()->editor()->create();
        $cookie = $this->rememberCookieFor($editor);

        // The cookie works while the account is enabled...
        $this->withCookie(...$cookie)->get(route('studio.home'))->assertOk();
        $this->assertAuthenticatedAs($editor);

        Auth::forgetGuards();
        $this->flushSession();
        app(DisablePerson::class)($owner, $editor);

        // ...and not after.
        $this->withCookie(...$cookie)->get(route('studio.home'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNotSame($cookie[1], $this->rememberCookieFor($editor->fresh() ?? $editor)[1]);
    }

    public function test_a_surviving_session_is_signed_out_on_its_next_request_anywhere(): void
    {
        $owner = User::factory()->owner()->create();
        $editor = User::factory()->editor()->create();

        $this->actingAs($editor)->get(route('studio.home'))->assertOk();

        app(DisablePerson::class)($owner, $editor);

        // In the studio, on a Fortify route outside it, and on the public site.
        foreach ([route('studio.home'), route('profile.edit'), '/user/confirmed-password-status', '/'] as $url) {
            $this->actingAs($editor->fresh() ?? $editor);

            $this->get($url)
                ->assertRedirect(route('login'))
                ->assertSessionHas('status', 'This account has been turned off. If you think it should not be, ask the person who looks after the site.');
            $this->assertGuest();
        }
    }

    public function test_a_disabled_person_cannot_sign_in_with_their_password(): void
    {
        $user = User::factory()->owner()->disabled()->create();
        $wrong = User::factory()->owner()->create();

        $disabled = $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $this->assertGuest();

        $mistyped = $this->post(route('login.store'), ['email' => $wrong->email, 'password' => 'not-the-password']);
        $this->assertGuest();

        // The same answer as a wrong password: it says nothing about the account.
        $disabled->assertSessionHasErrors(['email' => __('auth.failed')]);
        $mistyped->assertSessionHasErrors(['email' => __('auth.failed')]);
    }

    public function test_a_disabled_person_with_two_factor_is_not_even_asked_for_a_code(): void
    {
        $user = User::factory()->owner()->disabled()->withTwoFactor()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => __('auth.failed')])
            ->assertSessionMissing('login.id');

        $this->assertGuest();
    }

    public function test_an_enabled_person_still_signs_in_with_their_password(): void
    {
        $user = User::factory()->editor()->create();

        // Password, then the code from the authenticator app (D-065).
        $this->signInWithCode($user)->assertRedirect(route('studio.home', absolute: false));

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_disabled_person_cannot_sign_in_with_a_passkey(): void
    {
        $user = User::factory()->owner()->disabled()->create();
        $this->passkeyVerifiesAs($user);

        $this->postJson(route('passkey.login'), $this->passkeyAssertion())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['credential' => 'This account cannot sign in. If you think it should, ask the person who looks after the site.']);

        $this->assertGuest();
    }

    public function test_an_enabled_person_still_signs_in_with_a_passkey(): void
    {
        // The control for the test above: the same fake, an enabled account.
        $user = User::factory()->owner()->create();
        $this->passkeyVerifiesAs($user);

        $this->postJson(route('passkey.login'), $this->passkeyAssertion())->assertOk();

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_disabled_person_is_sent_no_password_reset_link_and_the_answer_does_not_say_so(): void
    {
        Notification::fake();

        $disabled = User::factory()->editor()->disabled()->create();
        $enabled = User::factory()->editor()->create();

        $toDisabled = $this->post(route('password.email'), ['email' => $disabled->email]);
        $toEnabled = $this->post(route('password.email'), ['email' => $enabled->email]);

        Notification::assertNotSentTo($disabled, ResetPassword::class);
        Notification::assertSentTo($enabled, ResetPassword::class);

        $this->assertSame($toEnabled->getStatusCode(), $toDisabled->getStatusCode());
        $this->assertSame($toEnabled->getSession()?->get('status'), $toDisabled->getSession()?->get('status'));
    }

    public function test_a_disabled_person_cannot_reset_their_password_with_a_token(): void
    {
        $user = User::factory()->editor()->disabled()->create();
        $token = Password::broker()->createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('password', (string) $user->fresh()?->password));
        $this->assertGuest();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'a-brand-new-password']);
        $this->assertGuest();
    }

    public function test_a_re_enabled_person_signs_in_again_from_scratch(): void
    {
        $owner = User::factory()->owner()->create();
        $editor = User::factory()->editor()->create();
        $cookie = $this->rememberCookieFor($editor);

        app(DisablePerson::class)($owner, $editor);
        app(EnablePerson::class)($owner, $editor);

        $this->assertFalse($editor->fresh()?->isDisabled());

        // The old "remember me" cookie stays dead...
        $this->withCookie(...$cookie)->get(route('studio.home'))->assertRedirect(route('login'));
        $this->assertGuest();

        // ...and the password (with the code) works again.
        $this->signInWithCode($editor);
        $this->assertAuthenticatedAs($editor);
    }

    /**
     * The "remember me" cookie the guard would set for this person now.
     *
     * @return array{0: string, 1: string}
     */
    private function rememberCookieFor(User $user): array
    {
        $guard = Auth::guard('web');

        return [
            $guard->getRecallerName(),
            $user->getAuthIdentifier().'|'.$user->getRememberToken().'|'.$user->getAuthPassword(),
        ];
    }
}
