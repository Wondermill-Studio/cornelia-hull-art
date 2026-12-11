import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/*
 * The notice for a page that could not be opened or something that could
 * not be sent (lib/visit-problems.ts says when, and in what words). One
 * set of words, two dresses: the public site's
 * (components/site/site-problem-notice.tsx) and the studio's
 * (components/studio/studio-problem-notice.tsx). Each layout shows its
 * own, once, over the page: at the foot of the window on the public site,
 * at the top in the studio, clear of the bar its editors keep at the foot.
 *
 * The page underneath is not changed and focus is not moved: the notice is
 * read out (`role="alert"`) and goes away when she begins something else,
 * or closes it.
 */

/**
 * Over the page, at the foot or the top of the window. Only the notice
 * itself takes the pointer: the page around it stays in reach, also while
 * a dialog is open.
 */
export function PlacedNotice({
    where,
    children,
}: {
    where: 'foot' | 'top';
    children: ReactNode;
}) {
    return (
        <div
            className={cn(
                'pointer-events-none fixed inset-x-0 z-[60] flex justify-center p-4 sm:p-6',
                where === 'foot' ? 'bottom-0' : 'top-0',
            )}
        >
            {children}
        </div>
    );
}
