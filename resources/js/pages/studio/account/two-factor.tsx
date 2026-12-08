import { Head, Link, router, useHttp, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { AuthenticatorAppSetup } from '@/components/account/authenticator-app-setup';
import { RecoveryCodes } from '@/components/account/recovery-codes';
import InputError from '@/components/input-error';
import { ConfirmDialog, PageHeader } from '@/components/studio';
import { Button } from '@/components/ui/button';
import { askForPasswordAgain, needsFreshSignIn } from '@/lib/account';
import { edit as passkeys } from '@/routes/passkey';
import {
    disable,
    recoveryCodes,
    regenerateRecoveryCodes,
} from '@/routes/two-factor';

type Props = {
    canManageTwoFactor: boolean;
    twoFactorEnabled: boolean;
    requiresConfirmation: boolean;
    /** With a passkey, the app may be turned off; without, it is her only way. */
    hasPasskey: boolean;
};

function Section({
    title,
    children,
}: {
    title: string;
    children: React.ReactNode;
}) {
    return (
        <section className="space-y-4 border-t border-border pt-8 first:border-t-0 first:pt-0">
            <h3 className="text-xl font-semibold">{title}</h3>
            {children}
        </section>
    );
}

function NewRecoveryCodes() {
    const http = useHttp();
    const [codes, setCodes] = useState<string[] | null>(null);
    const [problem, setProblem] = useState<string | null>(null);

    const makeNew = async () => {
        setProblem(null);

        try {
            await http.submit(regenerateRecoveryCodes());
            setCodes((await http.submit(recoveryCodes())) as string[]);
        } catch (error) {
            if (needsFreshSignIn(error)) {
                askForPasswordAgain();

                return;
            }

            setProblem(
                'The new codes could not be made. Please reload the page and try again.',
            );
        }
    };

    if (codes) {
        return (
            <div className="space-y-4">
                <p className="text-base font-semibold">
                    Here are your new recovery codes. The old ones no longer
                    work.
                </p>
                <p className="text-base">
                    Print them or write them down, and keep them with your
                    important papers. You will not see them again.
                </p>
                <RecoveryCodes codes={codes} />
            </div>
        );
    }

    return (
        <div className="space-y-4">
            <p className="text-base">
                You were given recovery codes when you set up the app. Each one
                lets you sign in once if you cannot use your phone. If you have
                lost them, or used most of them, make a new set.
            </p>
            <ConfirmDialog
                trigger={
                    <Button type="button" variant="outline" size="lg">
                        Make new recovery codes…
                    </Button>
                }
                title="Make new recovery codes?"
                description="Your old codes stop working. To be safe, you will also be signed out on every other computer and phone, and each will be asked for a code next time."
                confirmLabel="Make new codes"
                processing={http.processing}
                onConfirm={() => void makeNew()}
            />
            {problem && <InputError message={problem} />}
        </div>
    );
}

/**
 * The authenticator app: set it up, make new recovery codes, or turn it off
 * when a passkey can take its place (D-065).
 */
export default function TwoFactor({
    canManageTwoFactor,
    twoFactorEnabled,
    hasPasskey,
}: Props) {
    const { errors } = usePage().props;
    const [settingUp, setSettingUp] = useState(false);
    const [turningOff, setTurningOff] = useState(false);

    const turnOff = () => {
        router.delete(disable.url(), {
            preserveScroll: true,
            onStart: () => setTurningOff(true),
            onFinish: () => setTurningOff(false),
        });
    };

    return (
        <>
            <Head title="Authenticator app" />

            <PageHeader
                level={2}
                title="Authenticator app"
                description="An app on your phone that shows a new 6-digit code every 30 seconds, for you to type when you sign in."
            />

            {!canManageTwoFactor ? (
                <p className="text-base">
                    The authenticator app is not switched on for this site.
                </p>
            ) : twoFactorEnabled ? (
                <div className="space-y-8">
                    <Section title="Recovery codes">
                        <NewRecoveryCodes />
                    </Section>

                    <Section title="Turn off the app">
                        {hasPasskey ? (
                            <>
                                <p className="text-base">
                                    You will sign in with your passkey instead.
                                    Your recovery codes stop working.
                                </p>
                                <ConfirmDialog
                                    trigger={
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="lg"
                                        >
                                            Turn off the app…
                                        </Button>
                                    }
                                    title="Turn off the authenticator app?"
                                    description="You will sign in with your passkey. You will also be signed out on every other computer and phone."
                                    confirmLabel="Turn off the app"
                                    tone="destructive"
                                    processing={turningOff}
                                    onConfirm={turnOff}
                                />
                            </>
                        ) : (
                            <p className="text-base" data-test="only-factor">
                                The app is the only second step you have, so it
                                cannot be turned off. To stop using it,{' '}
                                <Link
                                    href={passkeys()}
                                    className="text-link underline underline-offset-4"
                                >
                                    add a passkey
                                </Link>{' '}
                                first.
                            </p>
                        )}
                        <InputError message={errors.two_factor} />
                    </Section>
                </div>
            ) : settingUp ? (
                <AuthenticatorAppSetup
                    onDone={() => {
                        setSettingUp(false);
                        router.reload();
                    }}
                    onBack={() => setSettingUp(false)}
                />
            ) : (
                <div className="space-y-4">
                    <p className="text-base">
                        You sign in with a passkey. You can also set up an
                        authenticator app, for when you use a computer that does
                        not have your passkey.
                    </p>
                    <Button
                        type="button"
                        size="lg"
                        onClick={() => setSettingUp(true)}
                    >
                        Set up an authenticator app
                    </Button>
                </div>
            )}
        </>
    );
}
