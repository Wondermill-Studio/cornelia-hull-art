/**
 * Recovery data: a copy, in this browser, of changes that are not saved yet
 * (plan section 7, "Autosave and recovery"), so that closing or reloading
 * the tab loses nothing.
 *
 * - One entry per signed-in person and record, under
 *   `studio-recovery:v1:{userId}:{type}:{id}`. Another person signed in to
 *   the same browser never reads it, and signing out removes that person's.
 * - It holds field values only (never file contents), the `lock_version`
 *   they were based on, when they were last changed and which tab wrote them.
 * - It is removed after a successful save, on discard, and when older than
 *   seven days (swept whenever an editor opens).
 *
 * Every function here survives storage being unavailable or full: recovery
 * is a safety net, and its absence must never stop her saving.
 */

export const RECOVERY_PREFIX = 'studio-recovery:v1:';

export const RECOVERY_MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;

export type RecoveryEntry<V> = {
    values: V;
    /** The `lock_version` of the stored record these changes were made on. */
    baseVersion: number;
    /** When she last changed something (ms since the epoch). */
    changedAt: number;
    /** The tab that wrote it, so one tab never removes another's. */
    tab: string;
};

export type RecordKey = { type: string; id: number | string };

function storage(): Storage | null {
    try {
        return window.localStorage;
    } catch {
        return null;
    }
}

export function recoveryKey(userId: number, record: RecordKey): string {
    return `${RECOVERY_PREFIX}${userId}:${record.type}:${record.id}`;
}

export function readRecovery<V>(key: string): RecoveryEntry<V> | null {
    try {
        const raw = storage()?.getItem(key);

        if (!raw) {
            return null;
        }

        const entry = JSON.parse(raw) as RecoveryEntry<V>;

        if (
            typeof entry !== 'object' ||
            entry === null ||
            typeof entry.baseVersion !== 'number' ||
            typeof entry.changedAt !== 'number' ||
            typeof entry.values !== 'object'
        ) {
            return null;
        }

        return entry;
    } catch {
        return null;
    }
}

/** Returns false if the browser would not keep it. */
export function writeRecovery<V>(
    key: string,
    entry: RecoveryEntry<V>,
): boolean {
    try {
        const store = storage();

        if (!store) {
            return false;
        }

        store.setItem(key, JSON.stringify(entry));

        return true;
    } catch {
        return false;
    }
}

/** Removes the entry; with `tab`, only if that tab wrote it. */
export function removeRecovery(key: string, tab?: string): void {
    try {
        if (tab !== undefined) {
            const entry = readRecovery(key);

            if (entry && entry.tab !== tab) {
                return;
            }
        }

        storage()?.removeItem(key);
    } catch {
        // Nothing to do: it will be swept.
    }
}

function keys(prefix: string): string[] {
    const store = storage();
    const found: string[] = [];

    if (!store) {
        return found;
    }

    for (let index = 0; index < store.length; index++) {
        const key = store.key(index);

        if (key?.startsWith(prefix)) {
            found.push(key);
        }
    }

    return found;
}

/** Removes every entry, of anyone, older than seven days or unreadable. */
export function sweepRecovery(now: number = Date.now()): void {
    for (const key of keys(RECOVERY_PREFIX)) {
        const entry = readRecovery(key);

        if (!entry || now - entry.changedAt > RECOVERY_MAX_AGE_MS) {
            removeRecovery(key);
        }
    }
}

/** On sign-out: removes everything kept for that person. */
export function clearRecoveryForUser(userId: number): void {
    for (const key of keys(`${RECOVERY_PREFIX}${userId}:`)) {
        removeRecovery(key);
    }
}
