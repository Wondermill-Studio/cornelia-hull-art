import { Head, Link, setLayoutProps } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { unavailableWords } from '@/lib/unavailable';
import { login } from '@/routes';

/**
 * The same refusals as pages/studio/unavailable.tsx, in the sign-in frame:
 * for someone who is not signed in to the studio, or may not use it
 * (App\Http\ProblemPages). It shows nothing of the studio.
 */
export default function Unavailable({ status }: { status: number }) {
    const { title, detail, passing } = unavailableWords(status);

    setLayoutProps({ title, description: '' });

    return (
        <>
            <Head title={title} />

            <div className="space-y-6 text-base">
                <p>{detail}</p>
                {passing && (
                    // A fresh load of the same address.
                    <Button asChild size="lg" className="w-full">
                        <a href="">Try again</a>
                    </Button>
                )}
                <Button asChild variant="outline" size="lg" className="w-full">
                    <Link href={login()}>Go to the sign-in page</Link>
                </Button>
            </div>
        </>
    );
}

Unavailable.layout = {
    title: 'Not available',
    description: '',
};
