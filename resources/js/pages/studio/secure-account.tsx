import { Head, router } from '@inertiajs/react';
import { usePasskeyRegister } from '@laravel/passkeys/react';
import { Fingerprint, Smartphone } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { AuthenticatorAppSetup } from '@/components/account/authenticator-app-setup';
import { PasskeySetup } from '@/components/account/passkey-setup';
import { PageHeader } from '@/components/studio';
import { home } from '@/routes/studio';

type Props = {
    canUseAuthenticatorApp: boolean;
    canUsePasskey: boolean;
};

type Choice = 'choose' | 'passkey' | 'app';

function Option({
    icon,
    title,
    description,
    onChoose,
    testId,
}: {
    icon: ReactNode;
    title: string;
    description: string;
    onChoose: () => void;
    testId: string;
}) {
    return (
        <li>
            <button
                type="button"
                onClick={onChoose}
                data-test={testId}
                className="flex w-full items-start gap-4 rounded-xl border border-border bg-card p-5 text-left text-card-foreground outline-none hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring"
            >
                <span className="mt-1 shrink-0 rounded-full bg-muted p-3">
                    {icon}
                </span>
                <span className="min-w-0">
                    <span className="block text-lg font-semibold">{title}</span>
                    <span className="mt-1 block text-base text-muted-foreground">
                        {description}
                    </span>
                </span>
            </button>
        </li>
    );
}

/**
 * Where a person without a second factor is held (D-065) until she sets one
 * up: a passkey, recommended, or an authenticator app. One step at a time.
 */
export default function SecureAccount({
    canUseAuthenticatorApp,
    canUsePasskey,
}: Props) {
    const [choice, setChoice] = useState<Choice>('choose');
    const { isSupported: browserMakesPasskeys } = usePasskeyRegister();
    const passkeyOffered = canUsePasskey && browserMakesPasskeys;

    const finish = () => router.visit(home());

    const titles: Record<Choice, string> = {
        choose: 'Set up a second step for signing in',
        passkey: 'Use a passkey',
        app: 'Use an authenticator app',
    };

    return (
        <>
            <Head title="Set up a second step for signing in" />

            <PageHeader
                title={titles[choice]}
                description={
                    choice === 'choose'
                        ? 'After your password, the studio will also check that it is really you, with a passkey or with a code from your phone. Then a password alone is never enough to get into your account. Choose one below. You only do this once.'
                        : undefined
                }
            />

            {choice === 'choose' && (
                <div className="space-y-6">
                    <ul className="space-y-4">
                        {passkeyOffered && (
                            <Option
                                testId="choose-passkey"
                                icon={
                                    <Fingerprint
                                        aria-hidden="true"
                                        className="size-6"
                                    />
                                }
                                title="Use a passkey (recommended)"
                                description="Your computer checks it is you with your fingerprint, your face or the PIN you use to unlock it. Nothing to type and nothing to carry."
                                onChoose={() => setChoice('passkey')}
                            />
                        )}
                        {canUseAuthenticatorApp && (
                            <Option
                                testId="choose-app"
                                icon={
                                    <Smartphone
                                        aria-hidden="true"
                                        className="size-6"
                                    />
                                }
                                title="Use an authenticator app"
                                description="An app on your phone, such as Google Authenticator or Microsoft Authenticator, shows a 6-digit code for you to type when you sign in."
                                onChoose={() => setChoice('app')}
                            />
                        )}
                    </ul>

                    {canUsePasskey && !browserMakesPasskeys && (
                        <p role="status" className="text-base">
                            This browser cannot make passkeys, so use an
                            authenticator app here. You can add a passkey later
                            from a browser that can.
                        </p>
                    )}
                </div>
            )}

            {choice === 'passkey' && (
                <PasskeySetup
                    onDone={finish}
                    onBack={() => setChoice('choose')}
                />
            )}

            {choice === 'app' && (
                <AuthenticatorAppSetup
                    onDone={finish}
                    onBack={() => setChoice('choose')}
                />
            )}
        </>
    );
}
