<?php

namespace Tests\Feature\Security;

use App\Models\TrustedDevice;
use App\Models\User;
use App\Security\TrustedDevices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakesPasskeyVerification;
use Tests\Support\OpensSetUpLinks;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

/**
 * Security review M-4 (R-6): the studio issues no "remember me" cookie. The
 * box is gone from the sign-in page, and a `remember` field sent anyway is
 * ignored on every way in: the password alone (an account with no second
 * factor yet), the password on a trusted device, the code, a recovery code
 * and a passkey.
 */
class RememberMeTest extends TestCase
{
    use FakesPasskeyVerification, OpensSetUpLinks, RefreshDatabase, TwoFactorCodes;

    /**
     * R-6. The reviewer's test asked that the cookie last no longer than a
     * trusted device (90 days). No cookie at all is strictly stronger, and is
     * what this asserts.
     */
    public function test_remember_me_does_not_outlast_a_trusted_device(): void
    {
        $user = User::factory()->editor()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'remember' => '1']);
        $response = $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user), 'remember' => '1']);
        $this->assertAuthenticatedAs($user);

        $this->assertNoRememberCookie($response, $user);
    }

    public function test_a_remember_flag_smuggled_into_the_waiting_session_is_ignored(): void
    {
        $user = User::factory()->editor()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'remember' => 'on'])
            ->assertSessionHas('login.remember', false);
        $this->withSession([...session()->all(), 'login.remember' => true]);
        $response = $this->post(route('two-factor.login.store'), ['recovery_code' => $this->recoveryCodesOf($user)[0]]);
        $this->assertAuthenticatedAs($user);

        $this->assertNoRememberCookie($response, $user);
    }

    public function test_the_password_alone_and_on_a_trusted_device_issue_none(): void
    {
        $withoutFactor = User::factory()->editor()->withoutTwoFactor()->create();
        $this->openSetUpLinkFor($withoutFactor);
        $response = $this->post(route('login.store'), ['email' => $withoutFactor->email, 'password' => 'password', 'remember' => '1']);
        $this->assertAuthenticatedAs($withoutFactor);
        $this->assertNoRememberCookie($response, $withoutFactor);

        $this->post(route('logout'));
        $this->flushSession();

        $user = User::factory()->editor()->create();
        $token = TrustedDevices::newToken();
        TrustedDevice::factory()->for($user)->withToken($token)->create();
        $response = $this->withCookie(TrustedDevices::cookieName(), $token)
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'remember' => '1']);
        $response->assertRedirect(route('studio.home'));
        $this->assertAuthenticatedAs($user);
        $this->assertNoRememberCookie($response, $user);
    }

    public function test_a_passkey_issues_none(): void
    {
        $user = User::factory()->editor()->create();
        $this->passkeyVerifiesAs($user);

        $response = $this->postJson(route('passkey.login'), [...$this->passkeyAssertion(), 'remember' => true])->assertOk();

        $this->assertAuthenticatedAs($user);
        $this->assertNoRememberCookie($response, $user);
    }

    public function test_the_sign_in_page_has_no_remember_me_box(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/auth/login.tsx'));

        $this->assertStringNotContainsStringIgnoringCase('remember', $page);
    }

    private function assertNoRememberCookie(TestResponse $response, User $user): void
    {
        $recaller = $this->app['auth']->guard('web')->getRecallerName();

        $this->assertNull($response->getCookie($recaller, false), 'A remember-me cookie was issued.');
        // The guard sets a token only when it remembers someone.
        $this->assertSame($user->remember_token, $user->fresh()?->remember_token, 'The remember token was set.');
    }
}
