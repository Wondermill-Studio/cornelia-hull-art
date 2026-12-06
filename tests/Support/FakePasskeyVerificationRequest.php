<?php

namespace Tests\Support;

use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;
use ReflectionClass;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The request without WebAuthn parsing: the credential and the options are
 * never looked at by the fake verifier in FakesPasskeyVerification.
 */
class FakePasskeyVerificationRequest extends PasskeyVerificationRequest
{
    protected function passedValidation(): void {}

    public function credential(): PublicKeyCredential
    {
        return (new ReflectionClass(PublicKeyCredential::class))->newInstanceWithoutConstructor();
    }

    public function verificationOptions(): PublicKeyCredentialRequestOptions
    {
        return (new ReflectionClass(PublicKeyCredentialRequestOptions::class))->newInstanceWithoutConstructor();
    }
}
