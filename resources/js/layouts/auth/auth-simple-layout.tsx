import { Link, usePage } from '@inertiajs/react';
import {
    PageErrorBoundary,
    StudioPageProblem,
} from '@/components/page-problem';
import { StudioProblemNotice } from '@/components/studio/studio-problem-notice';
import { Toaster } from '@/components/ui/sonner';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

/**
 * The frame of the sign-in pages: the site's name in words (a link to the
 * site), the page's heading and, when there is one, a sentence under it.
 * A page that fails while being drawn, and a form that cannot be sent, are
 * answered as in the studio's frame (layouts/studio-layout.tsx).
 */
export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const page = usePage();
    const { name } = page.props;

    return (
        <div className="flex min-h-svh flex-col items-center justify-center gap-6 bg-background p-6 text-foreground md:p-10">
            <main className="w-full max-w-md">
                <div className="flex flex-col gap-8">
                    <div className="flex flex-col items-center gap-6">
                        <Link
                            href={home()}
                            className="rounded-md text-lg font-semibold outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                        >
                            {name}
                        </Link>

                        <div className="space-y-2 text-center">
                            <h1 className="text-2xl font-semibold">{title}</h1>
                            {description && (
                                <p className="text-center text-base text-muted-foreground">
                                    {description}
                                </p>
                            )}
                        </div>
                    </div>
                    <PageErrorBoundary
                        resetKey={page}
                        fallback={<StudioPageProblem plain />}
                    >
                        {children}
                    </PageErrorBoundary>
                </div>
            </main>
            <StudioProblemNotice />
            {/* Out of the flow, so it takes no place among the centred
                parts while it has nothing to say. */}
            <div className="absolute">
                <Toaster />
            </div>
        </div>
    );
}
