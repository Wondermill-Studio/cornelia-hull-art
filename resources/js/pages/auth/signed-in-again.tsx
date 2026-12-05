import { Head, Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { SESSION_CHANNEL } from '@/hooks/use-record-saver';
import { home } from '@/routes/studio';

/**
 * Where "Sign in again" leads (App\Http\Controllers\Studio\SessionController).
 * It opened in a tab of its own while her work waits in the first one: it
 * tells that tab she is signed in, so the waiting save goes through, and
 * closes itself. If the browser will not let it close, it says what to do.
 */
export default function SignedInAgain() {
    const { auth } = usePage().props;
    const [stillOpen, setStillOpen] = useState(false);

    useEffect(() => {
        try {
            const channel = new BroadcastChannel(SESSION_CHANNEL);
            channel.postMessage({ type: 'signed-in', userId: auth.user.id });
            channel.close();
        } catch {
            // The editor also tries again when she returns to its tab.
        }

        window.close();
        const timer = window.setTimeout(() => setStillOpen(true), 400);

        return () => window.clearTimeout(timer);
    }, [auth.user.id]);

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

SignedInAgain.layout = {
    title: 'You are signed in again',
    description: 'Your work is waiting in the other tab.',
};
