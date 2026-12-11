import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/*
 * The notice for a page that could not be opened or something that could
 * not be sent (lib/visit-problems.ts says when, and in what words). One
 * set of words, two dresses: the public site's
 * (components/site/site-problem-notice.tsx) and the studio's
 * (components/studio/studio-problem-notice.tsx). Each layout shows its
 * own, once, over the page, at the foot of the window: where the studio's
 * other messages are (components/ui/sonner.tsx), and away from the header,
 * the menu and a page's links back, which are at the top and must stay in
 * reach. (It was first put at the top in the studio, and covered them.)
 *
 * The page underneath is not changed and focus is not moved: the notice is
 * read out (`role="alert"`) and goes away when she begins something else,
 * or closes it.
 */

/**
 * Over the page, at the foot of the window. Only the notice itself takes
 * the pointer: the page around it stays in reach.
 *
 * - `foot`: the public site, at the very foot.
 * - `lifted`: the studio, as far above the foot as its other messages, so
 *   clear of the bar an editor keeps there with its Save button
 *   (`--toast-lift`, app.css).
 *
 * Above those other messages, and under an open dialog and its veil, as
 * they are: it never covers a dialog's buttons, and is there when the
 * dialog has gone.
 */
export function PlacedNotice({
    where,
    children,
}: {
    where: 'foot' | 'lifted';
    children: ReactNode;
}) {
    return (
        <div
            className={cn(
                'pointer-events-none fixed inset-x-0 z-[45] flex justify-center px-4 sm:px-6',
                where === 'foot'
                    ? 'bottom-4 sm:bottom-6'
                    : 'bottom-[var(--toast-lift,6.5rem)]',
            )}
        >
            {children}
        </div>
    );
}
