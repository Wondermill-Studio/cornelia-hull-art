import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { login } from '@/routes';

/**
 * An emailed link (an invitation or a set-up link) that cannot be used. The
 * same words whatever the reason, so the page tells nobody which it was.
 */
export default function LinkUnusable() {
    return (
        <>
            <Head title="This link no longer works" />

            <div className="space-y-6 text-base">
                <p>
                    It may have expired, been used already, or been replaced by
                    a newer one. Links like this work once, for three days.
                </p>
                <p>Ask the person who sent it to you for a new one.</p>
                <p className="text-muted-foreground">
                    If you have already finished setting up your account, sign
                    in as usual.
                </p>
                <Button asChild variant="outline" size="lg" className="w-full">
                    <Link href={login()}>Go to the sign-in page</Link>
                </Button>
            </div>
        </>
    );
}

LinkUnusable.layout = {
    title: 'This link no longer works',
    description: '',
};
