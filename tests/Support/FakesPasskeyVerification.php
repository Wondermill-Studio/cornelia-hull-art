<?php

namespace Tests\Support;

use App\Models\User;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;
use Laravel\Passkeys\Passkey;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Lets a test drive the real passkey routes and controllers
 * (Laravel\Passkeys\Http\Controllers\PasskeyLoginController and
 * PasskeyConfirmationController) without a browser authenticator: only the
 * WebAuthn cryptography is replaced, by a verifier that answers "this is
 * the passkey of $user". Everything the application adds around it (the
 * disabled-account hook, the session, the redirect) runs for real.
 */
trait FakesPasskeyVerification
{
    protected function passkeyVerifiesAs(User $user): void
    {
        $passkey = new Passkey;
        $passkey->forceFill(['id' => 1, 'user_id' => $user->getKey(), 'name' => 'Test key']);
        $passkey->setRelation('user', $user);

        $this->app->bind(VerifyPasskey::class, fn () => new class($passkey) extends VerifyPasskey
        {
            public function __construct(private readonly Passkey $passkey) {}

            public function __invoke(
                PublicKeyCredential $credential,
                PublicKeyCredentialRequestOptions $options,
                ?PasskeyUser $user = null,
            ): Passkey {
                if ($user !== null && $user->getAuthIdentifier() !== $this->passkey->getAttribute('user_id')) {
                    throw InvalidPasskeyException::make('This passkey belongs to someone else.');
                }

                return $this->passkey;
            }
        });

        $this->app->bind(PasskeyVerificationRequest::class, FakePasskeyVerificationRequest::class);
    }

    /**
     * A body shaped like a browser's passkey assertion.
     *
     * @return array<string, mixed>
     */
    protected function passkeyAssertion(): array
    {
        return [
            'credential' => [
                'id' => 'test-credential',
                'rawId' => 'test-credential',
                'type' => 'public-key',
                'response' => ['clientDataJSON' => 'x', 'authenticatorData' => 'x', 'signature' => 'x'],
            ],
        ];
    }
}
