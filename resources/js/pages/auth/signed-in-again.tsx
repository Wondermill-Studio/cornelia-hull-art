import { Head, Link, setLayoutProps, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { SESSION_CHANNEL } from '@/hooks/use-record-saver';
import { clearRecoveryForUser } from '@/lib/saving/recovery';
import { xsrfToken } from '@/lib/saving/transport';
import { logout } from '@/routes';
import { home, signedInAgain } from '@/routes/studio';

type Props = {
    /** Someone other than the person whose work is waiting signed in here. */
    someoneElse: boolean;
    /** Who the waiting work belongs to (the editor's `for`), if it said. */
    expectedUserId: number | null;
};

/**
 * Where "Sign in again" leads (App\Http\Controllers\Studio\SessionController).
 * It opened in a tab of its own while her work waits in the first one: it
 * tells that tab she is signed in, so the waiting save goes through, and
 * closes itself. If the browser will not let it close, it says what to do.
 *
 * If someone else signed in here instead, the other tab saves nothing (it
 * checks who is signed in, and the server refuses a save for someone else);
 * this page says so, and offers to sign that person out and go back to the
 * sign-in form, from where signing in as herself brings her back here.
 */
export default function SignedInAgain({ someoneElse, expectedUserId }: Props) {
    const { auth } = usePage().props;
    const [stillOpen, setStillOpen] = useState(false);
    const [signingOut, setSigningOut] = useState(false);
    const [signOutFailed, setSignOutFailed] = useState(false);

    setLayoutProps(
        someoneElse
            ? {
                  title: 'Someone else is signed in',
                  description: 'Changes are waiting in the other tab.',
              }
            : {
                  title: 'You are signed in again',
                  description: 'Your work is waiting in the other tab.',
              },
    );

    useEffect(() => {
        // Told either way: the other tab checks who is signed in, and either
        // saves or says that someone else is.
        try {
            const channel = new BroadcastChannel(SESSION_CHANNEL);
            channel.postMessage({ type: 'signed-in', userId: auth.user.id });
            channel.close();
        } catch {
            // The editor also tries again when she returns to its tab.
        }

        if (someoneElse) {
            return;
        }

        window.close();
        const timer = window.setTimeout(() => setStillOpen(true), 400);

        return () => window.clearTimeout(timer);
    }, [auth.user.id, someoneElse]);

    const signOutAndBack = async () => {
        setSigningOut(true);
        setSignOutFailed(false);
        // As signing out from the studio menu does (studio-layout.tsx): this
        // person's unsaved changes leave the browser. Only theirs: the work
        // waiting in the other tab is kept under its own person.
        clearRecoveryForUser(auth.user.id);

        const token = xsrfToken();

        try {
            const response = await fetch(logout.url(), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...(token ? { 'X-XSRF-TOKEN': token } : {}),
                },
                credentials: 'same-origin',
                redirect: 'manual',
            });

            if (!response.ok && response.type !== 'opaqueredirect') {
                throw new Error(String(response.status));
            }
        } catch {
            setSigningOut(false);
            setSignOutFailed(true);

            return;
        }

        // Signed out now, so this address leads to the sign-in form and,
        // once signed in, back here.
        window.location.assign(
            signedInAgain.url(
                expectedUserId === null
                    ? undefined
                    : { query: { for: expectedUserId } },
            ),
        );
    };

    if (someoneElse) {
        return (
            <>
                <Head title="Someone else is signed in" />

                <div className="space-y-6 text-base" role="status">
                    <p className="text-lg">
                        This browser is now signed in as{' '}
                        <strong>{auth.user.name}</strong>, not as the person
                        whose changes are waiting in the other tab.
                    </p>
                    <p>
                        Those changes are kept, but they are not saved. To save
                        them, sign out here, then sign in as the person who made
                        them.
                    </p>
                    {signOutFailed && (
                        <p
                            role="alert"
                            className="font-medium text-destructive-foreground"
                        >
                            Signing out did not work. Please try again.
                        </p>
                    )}
                    <div className="grid gap-3">
                        <Button
                            type="button"
                            size="lg"
                            className="w-full"
                            disabled={signingOut}
                            onClick={() => void signOutAndBack()}
                        >
                            Sign out, then sign in again
                        </Button>
                        <Button
                            asChild
                            variant="outline"
                            size="lg"
                            className="w-full"
                        >
                            <Link href={home()}>
                                Stay signed in as {auth.user.name}
                            </Link>
                        </Button>
                    </div>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Signed in again" />

            <div className="space-y-6 text-center" role="status">
                <p className="text-lg">
                    {stillOpen
                        ? 'You can close this tab and go back to the one with your work. Your changes will be saved there.'
                        : 'Going back to your work…'}
                </p>
                {stillOpen && (
                    <div className="flex flex-wrap justify-center gap-3 [&_[data-slot=button]]:text-base">
                        <Button
                            type="button"
                            size="lg"
                            onClick={() => window.close()}
                        >
                            Close this tab
                        </Button>
                        <Button asChild size="lg" variant="outline">
                            <Link href={home()}>Go to the studio</Link>
                        </Button>
                    </div>
                )}
            </div>
        </>
    );
}
