<?php

namespace Tests\Support;

use App\Actions\Passkeys\StorePasskey;
use Laravel\Passkeys\Actions\StorePasskey as PackageStorePasskey;
use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest;
use ReflectionClass;
use Symfony\Component\Uid\Uuid;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Lets a test post to the real passkey registration route
 * (POST /user/passkeys, PasskeyRegistrationController::store) without a
 * browser authenticator. Only the WebAuthn steps are replaced: the request
 * no longer parses the credential, and the package's two cryptographic
 * steps (getResponse() and validate()) return a made-up credential record.
 * App\Actions\Passkeys\StorePasskey::__invoke() runs as it is, so its
 * FactorEnrolment, the package's uniqueness check and the stored row are
 * all real.
 */
trait FakesPasskeyRegistration
{
    protected function passkeyRegistrationSucceeds(string $credentialId = 'registered-credential'): void
    {
        $this->app->bind(PackageStorePasskey::class, fn () => new class($credentialId) extends StorePasskey
        {
            public function __construct(private readonly string $credentialId) {}

            protected function getResponse(PublicKeyCredential $credential): AuthenticatorAttestationResponse
            {
                return (new ReflectionClass(AuthenticatorAttestationResponse::class))->newInstanceWithoutConstructor();
            }

            protected function validate(
                AuthenticatorAttestationResponse $response,
                PublicKeyCredentialCreationOptions $options,
            ): CredentialRecord {
                return CredentialRecord::create(
                    publicKeyCredentialId: $this->credentialId,
                    type: 'public-key',
                    transports: [],
                    attestationType: 'none',
                    trustPath: EmptyTrustPath::create(),
                    aaguid: Uuid::v4(),
                    credentialPublicKey: 'public-key',
                    userHandle: 'user-handle',
                    counter: 0,
                );
            }
        });

        $this->app->bind(PasskeyRegistrationRequest::class, FakePasskeyRegistrationRequest::class);
    }

    /**
     * A body shaped like a browser's passkey registration.
     *
     * @return array<string, mixed>
     */
    protected function passkeyRegistration(string $name = 'My laptop'): array
    {
        return [
            'name' => $name,
            'credential' => [
                'id' => 'test-credential',
                'rawId' => 'test-credential',
                'type' => 'public-key',
                'response' => ['clientDataJSON' => 'x', 'attestationObject' => 'x'],
            ],
        ];
    }
}
