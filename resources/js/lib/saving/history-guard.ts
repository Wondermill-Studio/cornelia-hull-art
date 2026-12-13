/**
 * Lets an editor stop the browser's Back and Forward between studio screens
 * while she has changes that are not stored (useRecordSaver's leave guard).
 *
 * Inertia handles Back and Forward with a `popstate` listener on the window,
 * added when the app starts, and swaps the page from it. Listeners on the
 * window run in the order they were added, capturing or not (observed in
 * Chromium), so a guard must be listening before Inertia is. app.tsx calls
 * installHistoryGuard() before it creates the Inertia app; an editor then
 * adds and removes its own guard here.
 */

/** Returns true if it stopped the navigation (and dealt with it). */
export type HistoryGuard = (event: PopStateEvent) => boolean;

const guards = new Set<HistoryGuard>();
let installed = false;

export function installHistoryGuard(): void {
    if (installed || typeof window === 'undefined') {
        return;
    }

    installed = true;
    window.addEventListener('popstate', (event) => {
        for (const guard of guards) {
            if (guard(event)) {
                // Inertia's listener, added later, never sees it.
                event.stopImmediatePropagation();

                return;
            }
        }
    });
}

export function addHistoryGuard(guard: HistoryGuard): () => void {
    guards.add(guard);

    return () => {
        guards.delete(guard);
    };
}
