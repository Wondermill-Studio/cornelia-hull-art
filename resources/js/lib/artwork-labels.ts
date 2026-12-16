import { useSyncExternalStore } from 'react';

/*
 * Whether the gallery shows the words under its pieces, or only the pieces
 * (ArtworkLabelsToggle). One answer for the visit: it holds across filters,
 * more pieces and coming back from a piece, because it is kept here and not
 * in the page. It is remembered on the device when the visitor has pressed
 * the toggle, never before, and nothing of it goes to the server.
 */

const KEY = 'gallery_labels';

const listeners = new Set<() => void>();
let hidden: boolean | null = null;

function read(): boolean {
    if (hidden === null) {
        try {
            hidden = window.localStorage.getItem(KEY) === 'hidden';
        } catch {
            // No storage to read: the words are shown.
            hidden = false;
        }
    }

    return hidden;
}

export function setArtworkLabelsHidden(next: boolean): void {
    hidden = next;

    try {
        if (next) {
            window.localStorage.setItem(KEY, 'hidden');
        } else {
            // Back to how everyone begins: nothing to remember.
            window.localStorage.removeItem(KEY);
        }
    } catch {
        // Not remembered; it still holds for this visit.
    }

    listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

export function useArtworkLabelsHidden(): boolean {
    return useSyncExternalStore(subscribe, read, () => false);
}
