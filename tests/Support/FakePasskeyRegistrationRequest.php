<?php

namespace Tests\Support;

use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest;
use ReflectionClass;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * The registration request without WebAuthn parsing: the credential and the
 * options are never looked at by the fake steps in FakesPasskeyRegistration.
 * Its validation rules (a name, a credential shaped like one) still apply.
 */
class FakePasskeyRegistrationRequest extends PasskeyRegistrationRequest
{
    protected function passedValidation(): void {}

    public function credential(): PublicKeyCredential
    {
        return (new ReflectionClass(PublicKeyCredential::class))->newInstanceWithoutConstructor();
    }

    public function registrationOptions(): PublicKeyCredentialCreationOptions
    {
        return (new ReflectionClass(PublicKeyCredentialCreationOptions::class))->newInstanceWithoutConstructor();
    }
}
