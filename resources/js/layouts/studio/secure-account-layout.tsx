import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import {
    PageErrorBoundary,
    StudioPageProblem,
} from '@/components/page-problem';
import { Button } from '@/components/ui/button';
import { StudioProblemNotice } from '@/components/studio/studio-problem-notice';
import { Toaster } from '@/components/ui/sonner';
import { logout } from '@/routes';

/**
 * The frame of the one screen a person without a second factor can reach
 * (D-065): the studio's palette, no menu, and a way to sign out.
 */
export default function SecureAccountLayout({
    children,
}: {
    children: ReactNode;
}) {
    const page = usePage();
    const { name } = page.props;

    return (
        <div className="flex min-h-svh flex-col bg-background text-foreground">
            <header className="flex min-h-16 items-center justify-between gap-4 border-b border-border px-4 sm:px-6">
                <p className="text-lg font-semibold">{name}</p>
                <Button asChild variant="outline" size="lg">
                    <Link href={logout()} as="button">
                        Sign out
                    </Link>
                </Button>
            </header>
            <main
                id="main"
                className="mx-auto w-full max-w-2xl flex-1 px-4 py-10 sm:px-6"
            >
                <PageErrorBoundary
                    resetKey={page}
                    fallback={<StudioPageProblem plain />}
                >
                    {children}
                </PageErrorBoundary>
            </main>
            <StudioProblemNotice />
            <Toaster />
        </div>
    );
}
