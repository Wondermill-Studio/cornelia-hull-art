import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { logout } from '@/routes';
import { home } from '@/routes/studio';

type Props = {
    /** Who is signed in in this browser. */
    signedInAs: string;
};

/**
 * An emailed link opened in a browser where someone is already signed in.
 * The link is not used: it may be for someone else.
 */
export default function LinkSignedIn({ signedInAs }: Props) {
    return (
        <>
            <Head title="Someone is signed in" />

            <div className="space-y-6 text-base">
                <p>
                    <strong>{signedInAs}</strong> is signed in on this browser,
                    so the link from the email was not used.
                </p>
                <p>
                    If the link is for someone else, sign out first, then open
                    the link from the email again.
                </p>
                <div className="grid gap-3">
                    <Button asChild size="lg" className="w-full">
                        <Link href={logout()} as="button">
                            Sign out
                        </Link>
                    </Button>
                    <Button
                        asChild
                        variant="outline"
                        size="lg"
                        className="w-full"
                    >
                        <Link href={home()}>Go to the studio</Link>
                    </Button>
                </div>
            </div>
        </>
    );
}

LinkSignedIn.layout = {
    title: 'Someone is already signed in',
    description: '',
};
