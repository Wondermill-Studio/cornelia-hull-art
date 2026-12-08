import { router } from '@inertiajs/react';
import type { PendingVisit } from '@inertiajs/core';
import { useEffect, useRef, useState } from 'react';
import { addHistoryGuard } from '@/lib/saving/history-guard';
import { logout } from '@/routes';

/** The question to put to her when she tries to leave with changes not saved. */
export type LeaveQuestion = {
    /** She chose to leave: the navigation goes ahead and the changes are lost. */
    leave: () => void;
    /** She chose to stay where she is. */
    stay: () => void;
};

/**
 * A visit that would take her off this screen: another address, or signing
 * out. A visit to the same address (saving, a button that changes something)
 * stays.
 */
function leavesThisScreen(
    visit: Pick<PendingVisit, 'url' | 'method'>,
): boolean {
    if (visit.url.pathname === logout().url) {
        return true;
    }

    return (
        visit.method === 'get' &&
        visit.url.pathname !== window.location.pathname
    );
}

/**
 * Asks before she leaves a plain form that has changes not yet saved: a
 * studio screen with an explicit Save and no autosave or save queue (Site
 * settings). It covers links and the menu, signing out, the browser's Back
 * and Forward between studio screens, and closing or reloading the tab (the
 * browser asks its own question there).
 *
 * Returns the question to show with a DecisionDialog, or null. Screens that
 * use the record save queue have their own version of this inside
 * useRecordSaver(); this one shares its Back and Forward handling
 * (lib/saving/history-guard.ts).
 *
 *     const leaving = useUnsavedChangesGuard(isDirty);
 */
export function useUnsavedChangesGuard(dirty: boolean): LeaveQuestion | null {
    const [question, setQuestion] = useState<LeaveQuestion | null>(null);
    const dirtyRef = useRef(dirty);
    // This screen's history entry, to put back when Back is stopped.
    // Read only in the browser: where the page is first drawn on the
    // server (local development) there is no window.
    const entry = useRef({
        state:
            typeof window === 'undefined'
                ? null
                : (window.history.state as unknown),
        url: '',
    });

    useEffect(() => {
        dirtyRef.current = dirty;

        if (dirty) {
            entry.current = {
                state: window.history.state,
                url: window.location.href,
            };
        }
    }, [dirty]);

    useEffect(() => {
        // Once she has chosen to leave, let the navigation through.
        let letThrough = false;

        const ask = (proceed: () => void) => {
            setQuestion({
                leave: () => {
                    letThrough = true;
                    setQuestion(null);
                    proceed();
                },
                stay: () => setQuestion(null),
            });
        };

        const offBefore = router.on('before', (event) => {
            const visit = event.detail.visit;

            if (
                letThrough ||
                !dirtyRef.current ||
                visit.prefetch ||
                !leavesThisScreen(visit)
            ) {
                return;
            }

            ask(() =>
                router.visit(visit.url, {
                    method: visit.method,
                    data: visit.data,
                    replace: visit.replace,
                    preserveScroll: visit.preserveScroll,
                    preserveState: visit.preserveState,
                    headers: visit.headers,
                }),
            );

            return false;
        });

        // Runs before Inertia's own handler, so the page is not swapped
        // before she answers. The browser has already moved to the other
        // entry: put this screen's entry back on top.
        const offHistory = addHistoryGuard(() => {
            if (letThrough || !dirtyRef.current) {
                return false;
            }

            window.history.pushState(
                entry.current.state,
                '',
                entry.current.url || window.location.href,
            );
            ask(() => window.history.back());

            return true;
        });

        const onBeforeUnload = (event: BeforeUnloadEvent) => {
            if (!letThrough && dirtyRef.current) {
                event.preventDefault();
            }
        };

        window.addEventListener('beforeunload', onBeforeUnload);

        return () => {
            offBefore();
            offHistory();
            window.removeEventListener('beforeunload', onBeforeUnload);
        };
    }, []);

    return question;
}
