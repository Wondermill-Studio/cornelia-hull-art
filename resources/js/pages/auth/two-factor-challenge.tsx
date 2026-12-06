import { Form, Head, setLayoutProps } from '@inertiajs/react';
import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { useMemo, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Label } from '@/components/ui/label';
import { OTP_MAX_LENGTH } from '@/hooks/use-two-factor-auth';
import { store } from '@/routes/two-factor/login';

/** How long a trusted device skips the code (App\Security\TrustedDevices::DAYS). */
const TRUSTED_DAYS = 90;

export default function TwoFactorChallenge() {
    const [showRecoveryInput, setShowRecoveryInput] = useState<boolean>(false);
    const [code, setCode] = useState<string>('');

    const authConfigContent = useMemo<{
        title: string;
        description: string;
        toggleText: string;
    }>(() => {
        if (showRecoveryInput) {
            return {
                title: 'Use a recovery code',
                description:
                    'Type one of the recovery codes you kept when you set up the app. Each code works once.',
                toggleText: 'Use the code from my app instead',
            };
        }

        return {
            title: 'Type the code from your app',
            description:
                'Open the authenticator app on your phone and type the 6-digit code it shows now.',
            toggleText: 'I can’t use my phone. Use a recovery code instead',
        };
    }, [showRecoveryInput]);

    setLayoutProps({
        title: authConfigContent.title,
        description: authConfigContent.description,
    });

    const toggleRecoveryMode = (clearErrors: () => void): void => {
        setShowRecoveryInput(!showRecoveryInput);
        clearErrors();
        setCode('');
    };

    return (
        <>
            <Head title="Code from your app" />

            <div className="space-y-6">
                <Form
                    {...store.form()}
                    className="space-y-4"
                    resetOnError
                    resetOnSuccess={!showRecoveryInput}
                >
                    {({ errors, processing, clearErrors }) => (
                        <>
                            {showRecoveryInput ? (
                                <>
                                    <Input
                                        name="recovery_code"
                                        type="text"
                                        aria-label="Recovery code"
                                        autoComplete="off"
                                        autoFocus={showRecoveryInput}
                                        required
                                    />
                                    <InputError
                                        message={errors.recovery_code}
                                    />
                                </>
                            ) : (
                                <div className="flex flex-col items-center justify-center space-y-3 text-center">
                                    <div className="flex w-full items-center justify-center">
                                        <InputOTP
                                            name="code"
                                            maxLength={OTP_MAX_LENGTH}
                                            value={code}
                                            onChange={(value) => setCode(value)}
                                            disabled={processing}
                                            pattern={REGEXP_ONLY_DIGITS}
                                            autoFocus
                                        >
                                            <InputOTPGroup>
                                                {Array.from(
                                                    { length: OTP_MAX_LENGTH },
                                                    (_, index) => (
                                                        <InputOTPSlot
                                                            key={index}
                                                            index={index}
                                                        />
                                                    ),
                                                )}
                                            </InputOTPGroup>
                                        </InputOTP>
                                    </div>
                                    <InputError message={errors.code} />
                                </div>
                            )}

                            {!showRecoveryInput && (
                                <div className="space-y-1 rounded-lg border border-border px-4 py-3">
                                    <div className="flex items-start gap-3">
                                        <Checkbox
                                            id="trust_device"
                                            name="trust_device"
                                            value="1"
                                            aria-describedby="trust_device_help"
                                            className="mt-0.5"
                                        />
                                        <Label
                                            htmlFor="trust_device"
                                            className="leading-snug"
                                        >
                                            Trust this device for {TRUSTED_DAYS}{' '}
                                            days
                                        </Label>
                                    </div>
                                    <p
                                        id="trust_device_help"
                                        className="pl-7 text-sm text-muted-foreground"
                                    >
                                        You will not be asked for a code on this
                                        computer for {TRUSTED_DAYS} days. You
                                        will still type your password. Tick this
                                        only on your own computer, never on a
                                        shared one.
                                    </p>
                                </div>
                            )}

                            <Button
                                type="submit"
                                className="w-full"
                                disabled={processing}
                            >
                                Sign in
                            </Button>

                            <div className="text-center text-sm">
                                <button
                                    type="button"
                                    className="min-h-11 cursor-pointer text-link underline underline-offset-4"
                                    onClick={() =>
                                        toggleRecoveryMode(clearErrors)
                                    }
                                >
                                    {authConfigContent.toggleText}
                                </button>
                            </div>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}
