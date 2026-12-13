import { router, usePage } from '@inertiajs/react';
import type { RefObject } from 'react';
import { useEffect, useState, useSyncExternalStore } from 'react';
import { addHistoryGuard } from '@/lib/saving/history-guard';
import { recoveryKey } from '@/lib/saving/recovery';
import { neverSent, sendAgain } from '@/lib/saving/stopped-visit';
import type { RecordKey } from '@/lib/saving/recovery';
import type {
    ActionResult,
    QueueOptions,
    RecordSaveQueue as Queue,
    SaveMode,
    SaverSnapshot,
    Values,
} from '@/lib/saving/save-queue';
import { RecordSaveQueue } from '@/lib/saving/save-queue';
import type { RecordState } from '@/lib/saving/transport';
import { session, signedInAgain } from '@/routes/studio';

/**
 * The editor's side of the save contract, for any record (plan section 7,
 * "Autosave and recovery"). One queue per record (save-queue.ts) owns the
 * values; this hook connects it to the screen, the browser and Inertia.
 *
 *     const saver = useRecordSaver<PieceValues>({
 *         record: { type: 'artwork', id: piece.id },
 *         noun: 'piece',
 *         initial: piece,                    // { lock_version, values, status, … }
 *         saveUrl: save.url(piece.id),
 *         modeFor: (record) => (record.status === 'draft' ? 'auto' : 'manual'),
 *     });
 *
 *     <Field label="Title" error={saver.errors.title}>
 *         <Input value={saver.values.title} onChange={(e) => saver.set('title', e.target.value)} />
 *     </Field>
 *     <ActionBar status={<SaveState status={saver.status} detail={saver.detail} onRetry={saver.canRetry ? saver.retryNow : undefined} />}>…</ActionBar>
 *     <RecordSaverDialogs saver={saver} />
 *
 * It also: retries when the connection returns or she has signed in again
 * in another tab; asks before she leaves with changes that are not saved
 * (Inertia visits, the browser's Back, closing the tab); and offers back
 * recovery data from an earlier visit.
 */

export type LeaveRequest = {
    /**
     * discard: published changes would be lost. unsaved: a draft could not
     * be saved first. uploading: files are still on their way, and leaving
     * stops them.
     */
    kind: 'discard' | 'unsaved' | 'uploading';
    /** For `uploading`: how many files are still on their way. */
    count?: number;
    leave: () => void;
    stay: () => void;
};

/** Files on their way to the record, which leaving would stop. */
export type PendingUploads = {
    /** How many are waiting or being sent now; kept current by the editor. */
    count: RefObject<number>;
    /** What one is called: photo, picture. */
    noun: string;
};

export type RecordSaverOptions<V extends Values> = {
    record: RecordKey;
    noun: string;
    initial: RecordState<V>;
    saveUrl: string;
    modeFor: (record: RecordState<V>) => SaveMode;
    /**
     * Where the server forgets what the editor held back for Save, if
     * anything (a piece's staged photographs). When she leaves with
     * "Discard changes", this is asked too, as an action of the queue.
     */
    discardUrl?: string;
    /** Files on their way: leaving is not "settled" while any are. */
    uploads?: PendingUploads;
    /** See QueueOptions.afterSaved. */
    afterSaved?: QueueOptions<V>['afterSaved'];
};

export type RecordSaver<V extends Values> = SaverSnapshot<V> & {
    set: Queue<V>['set'];
    setValues: Queue<V>['setValues'];
    save: () => Promise<boolean>;
    flush: () => Promise<boolean>;
    discard: () => V;
    canDiscard: boolean;
    retryNow: () => void;
    /** Whether "Try now" is worth offering. */
    canRetry: boolean;
    action: (url: string) => Promise<ActionResult>;
    showLatest: () => V;
    keepMine: () => void;
    restoreRecovery: () => void;
    discardRecovery: () => void;
    /** Opens signing in again in a new tab; see SessionController. */
    signInAgain: () => void;
    /**
     * The browser did not open that tab (a pop-up blocker): offer an
     * ordinary link to it instead, which a click always opens.
     */
    signInBlocked: boolean;
    /** Where signing in again leads, for this person (`for`). */
    signInUrl: string;
    leave: LeaveRequest | null;
    noun: string;
    /** What a file on its way is called (photo, picture), if any are sent. */
    uploadNoun: string | null;
};

/** Signing in again in another tab says so on this channel. */
export const SESSION_CHANNEL = 'studio-session';

export function useRecordSaver<V extends Values>(
    options: RecordSaverOptions<V>,
): RecordSaver<V> {
    const { auth } = usePage().props;
    const userId = auth.user.id;

    const [queue] = useState(
        () =>
            new RecordSaveQueue<V>({
                saveUrl: options.saveUrl,
                sessionUrl: session.url(),
                initial: options.initial,
                modeFor: options.modeFor,
                userId,
                recoveryKey: recoveryKey(userId, options.record),
                noun: options.noun,
                afterSaved: options.afterSaved,
            }),
    );

    const snapshot = useSyncExternalStore(
        queue.subscribe,
        queue.getSnapshot,
        queue.getSnapshot,
    );

    useEffect(() => {
        queue.start();

        return () => queue.dispose();
    }, [queue]);

    useReconnect(queue);

    const leave = useLeaveGuard(
        queue,
        options.discardUrl,
        options.uploads?.count,
    );

    // Names who is expected back, so the tab can tell when someone else
    // signed in there instead (pages/auth/signed-in-again.tsx).
    const signInUrl = signedInAgain.url({ query: { for: userId } });
    const [signInBlocked, setSignInBlocked] = useState(false);
    const waitingForSignIn =
        snapshot.problem === 'signed-out' || snapshot.problem === 'other-user';

    // Once nothing waits for signing in, the link is not needed any more.
    if (signInBlocked && !waitingForSignIn) {
        setSignInBlocked(false);
    }

    return {
        ...snapshot,
        set: queue.set,
        setValues: queue.setValues,
        save: queue.save,
        flush: queue.flush,
        discard: queue.discard,
        canDiscard: snapshot.dirty && !snapshot.busy && queue.canDiscard(),
        retryNow: queue.retryNow,
        canRetry:
            snapshot.problem === 'offline' ||
            snapshot.problem === 'server' ||
            snapshot.problem === 'failed' ||
            snapshot.problem === 'stuck',
        action: queue.action,
        showLatest: queue.showLatest,
        keepMine: queue.keepMine,
        restoreRecovery: queue.restoreRecovery,
        discardRecovery: queue.discardRecovery,
        signInAgain: () => {
            // A tab of its own keeps this one, and what she typed, as it is.
            // Named, so pressing it twice reuses the same tab. A pop-up
            // blocker answers with no window, or one already closed; then
            // the notice offers a plain link, which a click always opens.
            let opened: Window | null = null;

            try {
                opened = window.open(signInUrl, 'studio-sign-in');
            } catch {
                opened = null;
            }

            setSignInBlocked(opened === null || opened.closed);
        },
        signInBlocked,
        signInUrl,
        leave,
        noun: options.noun,
        uploadNoun: options.uploads?.noun ?? null,
    };
}

/**
 * Tries again at once when the connection comes back, when she has signed
 * in again in another tab, and when she comes back to this tab.
 */
function useReconnect<V extends Values>(queue: Queue<V>): void {
    useEffect(() => {
        const retryIfWaiting = () => {
            const { problem } = queue.getSnapshot();

            if (
                problem === 'offline' ||
                problem === 'server' ||
                problem === 'signed-out' ||
                problem === 'other-user'
            ) {
                queue.retryNow();
            }
        };
        const onVisible = () => {
            if (document.visibilityState === 'visible') {
                retryIfWaiting();
            }
        };

        window.addEventListener('online', retryIfWaiting);
        window.addEventListener('focus', retryIfWaiting);
        document.addEventListener('visibilitychange', onVisible);

        let channel: BroadcastChannel | null = null;

        try {
            channel = new BroadcastChannel(SESSION_CHANNEL);
            channel.onmessage = retryIfWaiting;
        } catch {
            // Focus and "Try now" still work.
        }

        return () => {
            window.removeEventListener('online', retryIfWaiting);
            window.removeEventListener('focus', retryIfWaiting);
            document.removeEventListener('visibilitychange', onVisible);
            channel?.close();
        };
    }, [queue]);
}

/**
 * Asks before she leaves with changes that are not stored (plan section 7):
 *
 * - files still on their way (photos, pictures): leaving would stop them,
 *   so she is asked first, whatever the mode; then as below;
 * - manual mode (published) with changes: "Discard changes" or stay;
 * - auto mode (draft): saves first and goes on; if that cannot be done now,
 *   she is told, and recovery data stays.
 *
 * Covers Inertia visits (links, the menu, Sign out), the browser's Back and
 * Forward between studio screens, and closing or reloading the tab (there
 * only the browser's own question can be asked).
 */
function useLeaveGuard<V extends Values>(
    queue: Queue<V>,
    discardUrl?: string,
    uploads?: RefObject<number>,
): LeaveRequest | null {
    const [request, setRequest] = useState<LeaveRequest | null>(null);

    useEffect(() => {
        // Once she has chosen to leave, let the navigation through, until
        // she changes something again.
        let letThrough = false;
        let lastValues = queue.getSnapshot().values;
        // This screen's history entry, to go back to when Back is stopped.
        let entryState: unknown = window.history.state;
        let entryUrl = window.location.href;

        const unsubscribe = queue.subscribe(() => {
            const { values } = queue.getSnapshot();

            if (values !== lastValues) {
                lastValues = values;
                letThrough = false;
            }

            if (!letThrough) {
                entryState = window.history.state;
                entryUrl = window.location.href;
            }
        });

        const sending = () => uploads?.current ?? 0;
        const settled = () => queue.isSettled() && sending() === 0;

        const attempt = (
            proceed: () => void,
            uploadsAsked = false,
            stayed?: () => void,
        ) => {
            const go = () => {
                letThrough = true;
                setRequest(null);
                proceed();
            };
            // Whoever started the visit hears that it did not happen, so
            // that nothing waits for it for ever (a confirmation waiting
            // on "Move to trash", ConfirmDialog).
            const stay = () => {
                setRequest(null);
                stayed?.();
            };

            if (!uploadsAsked && sending() > 0) {
                setRequest({
                    kind: 'uploading',
                    count: sending(),
                    leave: () => {
                        setRequest(null);
                        attempt(proceed, true, stayed);
                    },
                    stay,
                });

                return;
            }

            if (queue.getMode() === 'manual' && queue.isDirty()) {
                setRequest({
                    kind: 'discard',
                    leave: () => {
                        queue.discard();

                        if (discardUrl) {
                            // Sent before the screen is left; its answer
                            // is not waited for.
                            void queue.action(discardUrl);
                        }

                        go();
                    },
                    stay,
                });

                return;
            }

            void queue.flush().then((saved) => {
                if (saved) {
                    go();
                } else {
                    setRequest({ kind: 'unsaved', leave: go, stay });
                }
            });
        };

        const offBefore = router.on('before', (event) => {
            const visit = event.detail.visit;

            if (letThrough || visit.prefetch || settled()) {
                return;
            }

            attempt(
                () => sendAgain(visit),
                false,
                () => neverSent(visit),
            );

            return false;
        });

        // Runs before Inertia's own handler (history-guard.ts), so the page
        // is not swapped before she answers. The browser has already moved
        // to the other entry: put this screen's entry back on top.
        const offHistory = addHistoryGuard(() => {
            if (letThrough || settled()) {
                return false;
            }

            window.history.pushState(entryState, '', entryUrl);
            attempt(() => window.history.back());

            return true;
        });

        const onBeforeUnload = (event: BeforeUnloadEvent) => {
            if (letThrough || settled()) {
                return;
            }

            if (queue.getMode() === 'auto') {
                void queue.flush();
            }

            // The browser asks its own question; recovery data stays.
            event.preventDefault();
        };

        window.addEventListener('beforeunload', onBeforeUnload);

        return () => {
            unsubscribe();
            offBefore();
            offHistory();
            window.removeEventListener('beforeunload', onBeforeUnload);
        };
    }, [queue, discardUrl, uploads]);

    return request;
}
