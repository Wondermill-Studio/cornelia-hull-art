<?php

namespace Tests\Feature\Security;

use App\Providers\FortifyServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Passkey sign-in is limited per credential (10 a minute) and, since the
 * security review, per network address whatever credential is sent
 * (FortifyServiceProvider::PASSKEYS_PER_IP_PER_MINUTE), so a script cannot
 * get round the first by sending a new credential id each time.
 */
class PasskeySignInLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_network_address_gets_sixty_tries_a_minute_whatever_credential_it_sends(): void
    {
        for ($i = 1; $i <= FortifyServiceProvider::PASSKEYS_PER_IP_PER_MINUTE; $i++) {
            $this->assertNotSame(429, $this->signInWith("credential-{$i}", '192.0.2.1')->getStatusCode(), "Try {$i} was refused.");
        }

        $this->signInWith('credential-new', '192.0.2.1')->assertStatus(429);
        $this->assertNotSame(429, $this->signInWith('credential-new', '198.51.100.1')->getStatusCode());

        $this->travel(61)->seconds();
        $this->assertNotSame(429, $this->signInWith('credential-later', '192.0.2.1')->getStatusCode());
    }

    private function signInWith(string $credential, string $ip): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson(route('passkey.login'), [
            'credential' => [
                'id' => $credential,
                'rawId' => $credential,
                'type' => 'public-key',
                'response' => ['clientDataJSON' => 'x', 'authenticatorData' => 'x', 'signature' => 'x'],
            ],
        ]);
    }
}
