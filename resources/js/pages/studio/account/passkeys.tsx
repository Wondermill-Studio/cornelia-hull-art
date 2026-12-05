import { Head, Link, router, usePage } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useState } from 'react';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import { PasskeySetup } from '@/components/account/passkey-setup';
import InputError from '@/components/input-error';
import {
    ConfirmDialog,
    EmptyState,
    ItemList,
    ItemListRow,
    PageHeader,
} from '@/components/studio';
import { Button } from '@/components/ui/button';
import { edit as twoFactor } from '@/routes/two-factor';
import type { Passkey } from '@/types/auth';

type Props = {
    canManagePasskeys: boolean;
    /** Without the app, her last passkey is her only second step (D-065). */
    hasAuthenticatorApp: boolean;
    passkeys: Passkey[];
};

/**
 * Passkeys: add one on this computer, or remove one, never the last way in.
 */
export default function Passkeys({
    canManagePasskeys,
    hasAuthenticatorApp,
    passkeys,
}: Props) {
    const { errors } = usePage().props;
    const [adding, setAdding] = useState(false);
    const [removing, setRemoving] = useState<number | null>(null);
    const lastWayIn = !hasAuthenticatorApp && passkeys.length <= 1;

    const remove = (passkey: Passkey) => {
        router.delete(destroy.url(passkey.id), {
            preserveScroll: true,
            onStart: () => setRemoving(passkey.id),
            onFinish: () => setRemoving(null),
        });
    };

    return (
        <>
            <Head title="Passkeys" />

            <PageHeader
                level={2}
                title="Passkeys"
                description="A passkey lets your computer confirm it is you with your fingerprint, your face or its PIN, so you do not need a code."
            />

            {!canManagePasskeys ? (
                <p className="text-base">
                    Passkeys are not switched on for this site.
                </p>
            ) : (
                <div className="space-y-8">
                    {passkeys.length > 0 ? (
                        <ItemList label="Passkeys">
                            {passkeys.map((passkey) => (
                                <ItemListRow
                                    key={passkey.id}
                                    title={passkey.name}
                                    meta={
                                        <>
                                            Added {passkey.created_at_diff}
                                            {passkey.last_used_at_diff &&
                                                `. Last used ${passkey.last_used_at_diff}`}
                                            {passkey.authenticator &&
                                                `. ${passkey.authenticator}`}
                                        </>
                                    }
                                    aside={
                                        lastWayIn ? undefined : (
                                            <ConfirmDialog
                                                trigger={
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="lg"
                                                        aria-label={`Remove ${passkey.name}`}
                                                    >
                                                        Remove…
                                                    </Button>
                                                }
                                                title={`Remove “${passkey.name}”?`}
                                                description="You will no longer sign in with it. To be safe, you will also be signed out on every other computer and phone."
                                                confirmLabel="Remove passkey"
                                                tone="destructive"
                                                processing={
                                                    removing === passkey.id
                                                }
                                                onConfirm={() =>
                                                    remove(passkey)
                                                }
                                            />
                                        )
                                    }
                                />
                            ))}
                        </ItemList>
                    ) : (
                        <EmptyState
                            level={3}
                            icon={KeyRound}
                            title="No passkeys yet"
                            description="Add one to sign in with this computer’s fingerprint, face or PIN."
                        />
                    )}

                    {lastWayIn && passkeys.length === 1 && (
                        <p className="text-base" data-test="only-factor">
                            This passkey is the only second step you have, so it
                            cannot be removed. To remove it, add another passkey
                            or{' '}
                            <Link
                                href={twoFactor()}
                                className="text-link underline underline-offset-4"
                            >
                                set up an authenticator app
                            </Link>{' '}
                            first.
                        </p>
                    )}
                    <InputError message={errors.passkey} />

                    {adding ? (
                        <PasskeySetup
                            label="Add the passkey"
                            onBack={() => setAdding(false)}
                            onDone={() => {
                                setAdding(false);
                                router.reload();
                            }}
                        />
                    ) : (
                        <Button
                            type="button"
                            size="lg"
                            onClick={() => setAdding(true)}
                        >
                            Add a passkey
                        </Button>
                    )}
                </div>
            )}
        </>
    );
}
