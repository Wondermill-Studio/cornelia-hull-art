import { Head, Link } from '@inertiajs/react';
import { PageHeader } from '@/components/studio';
import { Button } from '@/components/ui/button';
import { unavailableWords } from '@/lib/unavailable';
import { home } from '@/routes/studio';

/**
 * A studio address that is refused (403), has nothing at it (404) or was
 * asked for too often (429), in the studio's own frame, for someone who
 * may use the studio (App\Http\ProblemPages). The menu stays, so every
 * other part of the studio is one press away.
 */
export default function Unavailable({ status }: { status: number }) {
    const { title, detail, passing } = unavailableWords(status);

    return (
        <>
            <Head title={title} />

            <PageHeader title={title} description={detail} />

            <div className="flex flex-wrap gap-3 [&_[data-slot=button]]:text-base">
                {passing && (
                    // A fresh load of the same address.
                    <Button asChild size="lg">
                        <a href="">Try again</a>
                    </Button>
                )}
                <Button asChild size="lg" variant="outline">
                    <Link href={home()}>Go to the studio’s first page</Link>
                </Button>
            </div>
        </>
    );
}
