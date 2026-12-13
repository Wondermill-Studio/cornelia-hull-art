import type { SaveStatus } from '@/components/studio/save-state';
import type { RecoveryEntry } from './recovery';
import {
    RECOVERY_MAX_AGE_MS,
    readRecovery,
    removeRecovery,
    sweepRecovery,
    writeRecovery,
} from './recovery';
import type {
    FieldErrors,
    Method,
    RecordState,
    Reply,
    SessionCheck,
    Transport,
} from './transport';
import { checkSession, newSaveId, sendJson } from './transport';

/**
 * The save queue of one record: the only thing in the studio that talks to
 * a save endpoint (plan section 7, "Autosave and recovery"; the server side
 * is App\Saving\RecordSaver). Plain TypeScript, so it can be reasoned about
 * and tested apart from React; useRecordSaver() wraps it for a screen.
 *
 * - It owns the editor's values. Nothing the server answers ever replaces
 *   what she typed, except her own choices: Discard, "Show me the latest",
 *   restoring recovery data.
 * - Two modes, chosen from the stored record by `modeFor`: `auto` (drafts)
 *   saves a moment after each change; `manual` (published) holds changes
 *   until save().
 * - One request in flight. Changes made meanwhile are coalesced: only the
 *   newest state is sent next, with the `lock_version` of the last answer.
 * - A request whose outcome is unknown (no answer, server error) is sent
 *   again exactly as it was, same `save_id`, before anything newer; the
 *   server answers a repeat as saved without applying it twice.
 * - A save the server fails the same way SERVER_ERROR_LIMIT times running
 *   is given up (`stuck`), so one change that cannot be stored never holds
 *   back the ones after it. Her values stay, here and in recovery data, and
 *   the next change sends her whole state anew. That is safe: the server
 *   applies a save in one transaction, which an error rolls back; and should
 *   the given-up one have been stored after all (a gateway that timed out
 *   after the commit), the newer save still names the version the editor
 *   last heard of, so the server refuses it as a conflict rather than
 *   writing over it. The given-up request is never sent again, so nothing
 *   is applied twice.
 * - A save answered with a refusal the contract does not name (429, 413, a
 *   request filter's 400 or 406…) was not applied and is not sent again as
 *   it was (`failed`): only when she changes something or asks ("Try now",
 *   "Save changes"). A draft would otherwise ask again at once, for ever.
 * - Server messages about one row of a list (`photos.2.alt_text`) are kept
 *   with that row, by its `id` (or a new row's `key`), and shown at the
 *   place it has now, so a reorder never moves them to another row.
 * - Unsaved values are mirrored to recovery data in this browser.
 */

export type SaveMode = 'auto' | 'manual';

export type Values = Record<string, unknown>;

/** Why it is not saving. Null while all is well. */
export type Problem =
    /** No answer: offline or dropped. Retrying with back-off. */
    | 'offline'
    /** The server failed. Retrying with back-off. */
    | 'server'
    /**
     * The server failed the same save SERVER_ERROR_LIMIT times: given up.
     * Her values are kept; her next change is sent as usual.
     */
    | 'stuck'
    /** Signed out: waits until she signs in again. */
    | 'signed-out'
    /** Someone else signed in to this browser meanwhile. */
    | 'other-user'
    /** Changed somewhere else: waits for her choice. */
    | 'conflict'
    /** Refused by validation: waits for her to change something. */
    | 'invalid'
    | 'forbidden'
    | 'not-found'
    /** Any other refusal. */
    | 'failed';

/** Problems that stop all saving until she does something. */
const BLOCKING: Problem[] = [
    'signed-out',
    'other-user',
    'conflict',
    'forbidden',
    'not-found',
];

export type RecoveryOffer<V> = {
    values: V;
    changedAt: number;
    /** The stored record changed after these changes were made. */
    serverIsNewer: boolean;
};

export type ActionResult =
    | { ok: true; record: RecordState<Values> }
    | {
          ok: false;
          reason:
              | 'unsaved'
              | 'invalid'
              | 'conflict'
              | 'signed-out'
              | 'offline'
              | 'failed';
          message?: string;
      };

export type SaverSnapshot<V extends Values> = {
    /** What the editor shows: her values. */
    values: V;
    /** The stored record as last heard from the server. */
    record: RecordState<V>;
    mode: SaveMode;
    /** One of the four states, for <SaveState />. */
    status: SaveStatus;
    detail?: string;
    problem: Problem | null;
    /** Messages by field key (nested keys too, such as `photos.2.alt_text`). */
    errors: Record<string, string>;
    /** Her values differ from what is stored. */
    dirty: boolean;
    /** A request is on its way. */
    busy: boolean;
    /** Everything she changed is stored and nothing is on its way. */
    settled: boolean;
    /** The stored record, when a save was refused because it moved on. */
    conflict: RecordState<V> | null;
    recoveryOffer: RecoveryOffer<V> | null;
    /** False when the browser would not keep recovery data. */
    recoveryKept: boolean;
};

export type QueueOptions<V extends Values> = {
    saveUrl: string;
    /** App\Http\Controllers\Studio\SessionController::check */
    sessionUrl: string;
    initial: RecordState<V>;
    modeFor: (record: RecordState<V>) => SaveMode;
    userId: number;
    /** Where recovery data lives (recovery.ts), or null to keep none. */
    recoveryKey: string | null;
    /** What the record is called in messages: "page", "piece". */
    noun: string;
    /** The pause in typing after which a draft saves. */
    debounceMs?: number;
    /** The longest a draft waits while she keeps typing. */
    maxWaitMs?: number;
    transport?: Transport;
    sessionCheck?: (url: string) => Promise<SessionCheck>;
    /**
     * After a save is stored: what the answer tells the editor about what
     * it sent, as a change to apply to her values and to the confirmed ones
     * alike (so nothing looks changed by it), or null. A piece's new print
     * rows get the numbers the server gave them here.
     */
    afterSaved?: (sent: V, stored: RecordState<V>) => ((values: V) => V) | null;
};

type Request<V> = {
    kind: 'save' | 'action';
    method: Method;
    url: string;
    saveId: string;
    lockVersion: number;
    payload?: V;
};

type Outcome<V> = Reply<V> | { kind: 'other-user' };

export const DEBOUNCE_MS = 800;
export const MAX_WAIT_MS = 5_000;
const RETRY_BASE_MS = 2_000;
const RETRY_MAX_MS = 30_000;
/** The same save failed by the server this many times running is given up. */
export const SERVER_ERROR_LIMIT = 5;

/** What a row of a list is known by: its stored number, or a new row's key. */
function rowIdentity(row: unknown): string | null {
    if (typeof row !== 'object' || row === null) {
        return null;
    }

    const { id, key } = row as { id?: unknown; key?: unknown };

    if (typeof id === 'number') {
        return `id:${id}`;
    }

    return typeof key === 'string' && key !== '' ? `key:${key}` : null;
}

/** The value a message's key names: "title", "photos.2.alt_text". */
function valueAt(values: Values, key: string): unknown {
    return key
        .split('.')
        .reduce<unknown>(
            (value, part) =>
                typeof value === 'object' && value !== null
                    ? (value as Record<string, unknown>)[part]
                    : undefined,
            values,
        );
}

export function sameValues(a: unknown, b: unknown): boolean {
    if (a === b) {
        return true;
    }

    if (
        typeof a !== 'object' ||
        typeof b !== 'object' ||
        a === null ||
        b === null
    ) {
        return false;
    }

    if (Array.isArray(a) !== Array.isArray(b)) {
        return false;
    }

    const aKeys = Object.keys(a);
    const bKeys = Object.keys(b);

    return (
        aKeys.length === bKeys.length &&
        aKeys.every((key) =>
            sameValues(
                (a as Record<string, unknown>)[key],
                (b as Record<string, unknown>)[key],
            ),
        )
    );
}

function copy<T>(value: T): T {
    return structuredClone(value);
}

/** The top-level field a (possibly nested) error key belongs to. */
function fieldOf(key: string): string {
    return key.split('.')[0];
}

export class RecordSaveQueue<V extends Values> {
    private local: V;
    /** What the server confirmed storing, as she typed it. */
    private confirmed: V;
    private record: RecordState<V>;
    private lockVersion: number;
    private mode: SaveMode;

    private inFlight: Request<V> | null = null;
    private uncertain: Request<V> | null = null;
    /** Server errors in a row for the request in `uncertain`. */
    private serverErrors = 0;
    /** A payload given up after SERVER_ERROR_LIMIT server errors: not sent again unchanged. */
    private abandoned: V | null = null;
    /** The values the publish refusal's errors were about. */
    private actionErrorBase: V | null = null;
    private problem: Problem | null = null;
    private saveErrors: FieldErrors = {};
    private actionErrors: FieldErrors = {};
    private conflict: RecordState<V> | null = null;
    /** A payload refused by validation: not sent again unchanged. */
    private refused: V | null = null;
    /** Manual mode: save() asked for the current values to be saved. */
    private requested = false;
    private pendingAction: ((result: ActionResult) => void) | null = null;

    private debounceTimer: number | null = null;
    private maxWaitTimer: number | null = null;
    private retryTimer: number | null = null;
    private retryAttempt = 0;
    private checkingSession = false;

    private waiters: Array<(ok: boolean) => void> = [];
    private listeners = new Set<() => void>();
    private snapshot: SaverSnapshot<V>;
    private running = false;

    private changedAt = 0;
    private recoveryOffer: RecoveryOffer<V> | null = null;
    private recoveryKept = true;
    private readonly tab = newSaveId();

    private readonly options: Required<
        Omit<QueueOptions<V>, 'recoveryKey' | 'afterSaved'>
    > & {
        recoveryKey: string | null;
        afterSaved?: QueueOptions<V>['afterSaved'];
    };

    constructor(options: QueueOptions<V>) {
        this.options = {
            debounceMs: DEBOUNCE_MS,
            maxWaitMs: MAX_WAIT_MS,
            transport: sendJson,
            sessionCheck: checkSession,
            ...options,
        };
        this.record = copy(options.initial);
        this.local = copy(options.initial.values);
        this.confirmed = copy(options.initial.values);
        this.lockVersion = options.initial.lock_version;
        this.mode = options.modeFor(options.initial);
        this.recoveryOffer = this.findRecovery();
        this.snapshot = this.buildSnapshot();
    }

    // ---- For React (useSyncExternalStore) -----------------------------

    subscribe = (listener: () => void): (() => void) => {
        this.listeners.add(listener);

        return () => this.listeners.delete(listener);
    };

    getSnapshot = (): SaverSnapshot<V> => this.snapshot;

    /** Starts work: timers, storage. Safe to call again after dispose(). */
    start = (): void => {
        this.running = true;
        sweepRecovery();

        if (this.options.recoveryKey && !this.recoveryOffer) {
            // Unreadable, expired or identical to what is stored.
            const entry = readRecovery<V>(this.options.recoveryKey);

            if (entry && !this.offerable(entry)) {
                removeRecovery(this.options.recoveryKey);
            }
        }

        this.pump();
    };

    dispose = (): void => {
        this.running = false;
        this.clearTimers();
        this.settleWaiters(false);
    };

    // ---- What the editor does -------------------------------------------

    /** Replaces her values (or derives them from the current ones). */
    setValues = (next: V | ((current: V) => V)): void => {
        if (this.recoveryOffer) {
            return;
        }

        const values = typeof next === 'function' ? next(this.local) : next;

        if (sameValues(values, this.local)) {
            return;
        }

        this.local = values;
        this.changedAt = Date.now();
        this.forgetAnsweredRefusals();
        this.mirror();

        if (this.mode === 'auto') {
            this.scheduleAuto();
        }

        this.publish();
    };

    /**
     * A refusal is about the values that were sent. Once she is back at
     * what is stored there is nothing left to refuse, and a field she has
     * changed since is no longer the one that was refused: its message
     * goes, and with the last message the "Couldn't save". Without this a
     * page on the site, which sends nothing until Save changes, kept the
     * message and the red field after she had put the old words back,
     * with nothing to save and nothing to discard.
     */
    private forgetAnsweredRefusals(): void {
        if (this.inFlight !== null || this.uncertain !== null) {
            return;
        }

        if (!this.isDirty()) {
            this.refused = null;
            this.abandoned = null;
            this.saveErrors = {};
            this.requested = false;

            if (
                this.problem === 'invalid' ||
                this.problem === 'failed' ||
                this.problem === 'stuck'
            ) {
                this.problem = null;
            }

            return;
        }

        if (this.problem !== 'invalid' || this.refused === null) {
            return;
        }

        const kept: FieldErrors = {};

        for (const [key, messages] of Object.entries(this.saveErrors)) {
            const placed = this.placeError(key, this.refused);

            if (
                placed !== null &&
                sameValues(
                    valueAt(this.refused, key),
                    valueAt(this.local, placed),
                )
            ) {
                kept[key] = messages;
            }
        }

        this.saveErrors = kept;

        if (Object.keys(kept).length === 0) {
            this.problem = null;
            this.refused = null;
        }
    }

    /** Sets one field. */
    set = <K extends keyof V>(field: K, value: V[K]): void => {
        this.setValues((current) => ({ ...current, [field]: value }));
    };

    /**
     * Resolves true once everything she changed is stored and nothing is on
     * its way; false as soon as that cannot happen without her (signed out,
     * conflict, refused, offline). In manual mode it saves her changes.
     */
    flush = (): Promise<boolean> => {
        if (this.isSettled()) {
            return Promise.resolve(true);
        }

        if (!this.running || this.isBlocked() || this.recoveryOffer) {
            return Promise.resolve(false);
        }

        if (this.mode === 'manual' && this.isDirty()) {
            this.requested = true;
        }

        this.clearAutoTimers();
        this.clearRetryTimer();

        const promise = new Promise<boolean>((resolve) =>
            this.waiters.push(resolve),
        );

        this.pump();

        return promise;
    };

    /**
     * "Save changes" (manual mode). Pressed on a change that was given up,
     * it is her asking for it to be tried again: sent as a new save.
     */
    save = (): Promise<boolean> => {
        if (this.problem === 'stuck' || this.problem === 'failed') {
            this.problem = null;
            this.abandoned = null;
        }

        return this.flush();
    };

    /** Whether Discard can run now: not while a save's outcome is open. */
    canDiscard = (): boolean =>
        this.inFlight === null && this.uncertain === null;

    /**
     * Puts the stored values back in the editor and forgets her changes,
     * here and in recovery data. Sends nothing. Returns what was discarded,
     * for an Undo.
     */
    discard = (): V => {
        const discarded = copy(this.local);

        if (!this.canDiscard()) {
            return discarded;
        }

        this.local = copy(this.record.values);
        this.confirmed = copy(this.record.values);
        this.saveErrors = {};
        this.actionErrors = {};
        this.refused = null;
        this.abandoned = null;
        this.requested = false;
        this.clearAutoTimers();

        if (
            this.problem === 'invalid' ||
            this.problem === 'failed' ||
            this.problem === 'stuck'
        ) {
            this.problem = null;
        }

        if (this.options.recoveryKey) {
            removeRecovery(this.options.recoveryKey, this.tab);
        }

        this.publish();
        this.pump();

        return discarded;
    };

    /** "Try now", and what reconnecting or signing in again triggers. */
    retryNow = (): void => {
        if (!this.running) {
            return;
        }

        this.clearRetryTimer();
        this.retryAttempt = 0;

        if (this.problem === 'signed-out' || this.problem === 'other-user') {
            void this.recheckSession();

            return;
        }

        // She asks for the given-up or refused change to be tried again:
        // as a new save.
        if (this.problem === 'stuck' || this.problem === 'failed') {
            this.problem = null;
            this.abandoned = null;
        }

        this.pump();
    };

    /** Conflict: take the stored record, set her values aside. Returns them, for an Undo. */
    showLatest = (): V => {
        const mine = copy(this.local);
        const latest = this.conflict;

        if (!latest) {
            return mine;
        }

        this.conflict = null;
        this.problem = null;
        this.uncertain = null;
        this.refused = null;
        this.abandoned = null;
        this.requested = false;
        this.saveErrors = {};
        this.actionErrors = {};
        this.adopt(latest);
        this.local = copy(latest.values);
        this.confirmed = copy(latest.values);
        this.clearAutoTimers();

        if (this.options.recoveryKey) {
            removeRecovery(this.options.recoveryKey, this.tab);
        }

        this.publish();
        this.pump();

        return mine;
    };

    /** Conflict: send her values again over the stored record, on purpose. */
    keepMine = (): void => {
        const latest = this.conflict;

        if (!latest) {
            return;
        }

        this.conflict = null;
        this.problem = null;
        this.uncertain = null;
        this.refused = null;
        this.abandoned = null;
        this.adopt(latest);
        this.confirmed = copy(latest.values);
        this.requested = this.mode === 'manual';
        this.clearAutoTimers();
        this.mirror();
        this.publish();
        this.pump();
    };

    restoreRecovery = (): void => {
        const offer = this.recoveryOffer;

        if (!offer) {
            return;
        }

        this.recoveryOffer = null;
        this.local = copy(offer.values);
        this.changedAt = offer.changedAt;
        this.mirror();

        if (this.mode === 'auto') {
            this.scheduleAuto();
        }

        this.publish();
    };

    discardRecovery = (): void => {
        if (!this.recoveryOffer) {
            return;
        }

        this.recoveryOffer = null;

        if (this.options.recoveryKey) {
            removeRecovery(this.options.recoveryKey);
        }

        this.publish();
    };

    /**
     * An explicit change with its own button (publish, unpublish…): waits
     * for the queue to empty, then asks the server to change the SAVED
     * record, with the same version check, one request at a time.
     */
    action = async (url: string): Promise<ActionResult> => {
        if (!(await this.flush())) {
            return {
                ok: false,
                reason: this.problemReason(),
                message: 'Your latest changes are not saved yet.',
            };
        }

        if (this.inFlight || !this.running) {
            return { ok: false, reason: 'unsaved' };
        }

        return new Promise<ActionResult>((resolve) => {
            this.pendingAction = resolve;
            this.actionErrors = {};
            void this.send({
                kind: 'action',
                method: 'POST',
                url,
                saveId: newSaveId(),
                lockVersion: this.lockVersion,
            });
        });
    };

    isSettled = (): boolean =>
        !this.isDirty() &&
        this.inFlight === null &&
        this.uncertain === null &&
        this.debounceTimer === null;

    getMode = (): SaveMode => this.mode;

    isDirty = (): boolean => !sameValues(this.local, this.confirmed);

    // ---- The queue ------------------------------------------------------

    private pump(): void {
        if (!this.running || this.inFlight || this.checkingSession) {
            return;
        }

        if (this.isBlocked()) {
            this.settleWaiters(false);
            this.publish();

            return;
        }

        if (this.retryTimer !== null) {
            // Backing off after a failure; retryNow() or the timer resumes.
            return;
        }

        if (this.uncertain) {
            void this.send(this.uncertain);

            return;
        }

        if (!this.isDirty()) {
            this.requested = false;
            this.refused = null;
            this.abandoned = null;
            this.saveErrors = {};

            if (this.problem !== null) {
                this.problem = null;
            }

            this.clearAutoTimers();
            this.settleWaiters(true);
            this.mirror();
            this.publish();

            return;
        }

        if (this.mode === 'manual' && !this.requested) {
            this.settleWaiters(false);
            this.publish();

            return;
        }

        if (this.refused && sameValues(this.local, this.refused)) {
            this.settleWaiters(false);
            this.publish();

            return;
        }

        // Given up after repeated server errors, or refused outright: not
        // sent again as it was, only once she changes something (or
        // presses Try now).
        if (this.abandoned && sameValues(this.local, this.abandoned)) {
            this.settleWaiters(false);
            this.publish();

            return;
        }

        if (this.mode === 'auto' && this.debounceTimer !== null) {
            // Wait for the pause in her typing.
            return;
        }

        // This sends everything she has, which covers any Save she asked for.
        this.requested = false;

        void this.send({
            kind: 'save',
            method: 'PUT',
            url: this.options.saveUrl,
            saveId: newSaveId(),
            lockVersion: this.lockVersion,
            payload: copy(this.local),
        });
    }

    private async send(request: Request<V>): Promise<void> {
        this.inFlight = request;
        this.publish();

        const body =
            request.kind === 'save'
                ? {
                      save_id: request.saveId,
                      lock_version: request.lockVersion,
                      values: request.payload,
                  }
                : {
                      save_id: request.saveId,
                      lock_version: request.lockVersion,
                  };

        let reply: Outcome<V> = await this.options.transport<V>(
            request.method,
            request.url,
            body,
            this.options.userId,
        );

        if (reply.kind === 'token-expired' && this.running) {
            // Signed in, but the form token went stale. Asking who is
            // signed in renews it; then send the same request once more.
            const session = await this.options.sessionCheck(
                this.options.sessionUrl,
            );

            if (
                session.kind === 'signed-in' &&
                session.userId === this.options.userId
            ) {
                reply = await this.options.transport<V>(
                    request.method,
                    request.url,
                    body,
                    this.options.userId,
                );
            } else if (session.kind === 'signed-in') {
                reply = { kind: 'other-user' };
            } else if (session.kind === 'signed-out') {
                reply = { kind: 'signed-out' };
            } else {
                reply = { kind: 'offline' };
            }

            if (reply.kind === 'token-expired') {
                reply = { kind: 'signed-out' };
            }
        }

        if (!this.running) {
            this.inFlight = null;

            return;
        }

        this.inFlight = null;
        this.handle(request, reply);
    }

    private handle(request: Request<V>, reply: Outcome<V>): void {
        const wasUncertain = this.uncertain === request;
        let actionResult: ActionResult | null = null;

        if (reply.kind !== 'offline' && reply.kind !== 'server-error') {
            this.clearRetryTimer();
            this.retryAttempt = 0;
            this.uncertain = null;
            this.serverErrors = 0;
        }

        switch (reply.kind) {
            case 'saved': {
                if (this.problem !== null && !this.isBlocked()) {
                    this.problem = null;
                }

                this.adopt(reply.record);

                if (request.kind === 'save' && request.payload) {
                    const before = this.confirmed;
                    this.confirmed = request.payload;
                    this.saveErrors = {};
                    this.refused = null;
                    this.abandoned = null;
                    this.forgetActionErrors(before, request.payload);
                    this.learnFrom(request.payload, reply.record);
                } else {
                    actionResult = {
                        ok: true,
                        record: reply.record as RecordState<Values>,
                    };
                }

                break;
            }

            case 'invalid': {
                if (reply.record) {
                    this.adopt(reply.record);
                }

                if (request.kind === 'save' && request.payload) {
                    const confirmed = { ...this.confirmed };

                    for (const field of reply.savedFields ?? []) {
                        if (field in request.payload) {
                            (confirmed as Values)[field] =
                                request.payload[field];
                        }
                    }

                    this.confirmed = confirmed;
                    this.saveErrors = reply.errors;
                    this.refused = request.payload;
                    this.problem = 'invalid';

                    if (reply.record) {
                        this.learnFrom(request.payload, reply.record);
                    }
                } else {
                    this.actionErrors = reply.errors;
                    this.actionErrorBase = reply.record?.values ?? null;
                    actionResult = {
                        ok: false,
                        reason: 'invalid',
                        message: reply.message,
                    };
                }

                break;
            }

            case 'conflict':
                this.conflict = reply.record;
                this.problem = 'conflict';
                actionResult = { ok: false, reason: 'conflict' };
                break;

            case 'signed-out':
            case 'other-user':
                // Refused before anything was applied. A request whose
                // earlier outcome was unknown is still unknown: keep it.
                if (wasUncertain) {
                    this.uncertain = request;
                }

                // Manual mode: she asked for this save; it goes through once
                // she is signed in again.
                if (request.kind === 'save' && this.mode === 'manual') {
                    this.requested = true;
                }

                this.problem = reply.kind;
                actionResult = { ok: false, reason: 'signed-out' };
                break;

            case 'forbidden':
            case 'not-found':
                this.problem = reply.kind;
                actionResult = { ok: false, reason: 'failed' };
                break;

            case 'offline':
            case 'server-error':
                this.serverErrors =
                    reply.kind === 'offline'
                        ? this.serverErrors
                        : (wasUncertain ? this.serverErrors : 0) + 1;

                if (this.serverErrors >= SERVER_ERROR_LIMIT) {
                    // The server fails it every time: give it up, so it
                    // stops holding back what she does next (see the top).
                    this.clearRetryTimer();
                    this.retryAttempt = 0;
                    this.uncertain = null;
                    this.serverErrors = 0;
                    this.problem = 'stuck';

                    if (request.kind === 'save' && request.payload) {
                        this.abandoned = request.payload;
                    }

                    actionResult = { ok: false, reason: 'failed' };
                    break;
                }

                // It may or may not have been applied: send it again, as it
                // was, before anything newer.
                this.uncertain = request;
                this.problem = reply.kind === 'offline' ? 'offline' : 'server';
                this.scheduleRetry();
                actionResult = { ok: false, reason: 'offline' };
                break;

            case 'refused':
            case 'token-expired':
                // An answer the contract does not name (too many requests,
                // too large, a filter in front of the site…). It was not
                // applied, and the same values would be refused the same
                // way: they are not sent again by themselves. Without
                // this a draft, which saves itself, asked again at once,
                // without end.
                this.problem = 'failed';

                if (request.kind === 'save' && request.payload) {
                    this.abandoned = request.payload;
                }

                actionResult = { ok: false, reason: 'failed' };
                break;
        }

        if (request.kind === 'action' && this.pendingAction && actionResult) {
            const resolve = this.pendingAction;
            this.pendingAction = null;
            resolve(actionResult);
        }

        if (this.problem !== null && this.problem !== 'invalid') {
            this.settleWaiters(false);
        }

        this.mirror();
        this.publish();
        this.pump();
    }

    /** What a stored save's answer says about the values it sent (afterSaved). */
    private learnFrom(sent: V, stored: RecordState<V>): void {
        const fill = this.options.afterSaved?.(sent, stored);

        if (!fill) {
            return;
        }

        this.confirmed = fill(this.confirmed);
        this.local = fill(this.local);
    }

    /**
     * A message about one row of a list, moved to where that row is now
     * (by its id or key), or null when the row is gone. Other keys as they are.
     */
    private placeError(key: string, base: V | null): string | null {
        const [field, position, ...rest] = key.split('.');
        const before = base?.[field];
        const now = this.local[field];

        if (
            rest.length === 0 ||
            !/^\d+$/.test(position) ||
            !Array.isArray(before) ||
            !Array.isArray(now)
        ) {
            return key;
        }

        const identity = rowIdentity(before[Number(position)]);

        if (identity === null) {
            return key;
        }

        const at = now.findIndex((row) => rowIdentity(row) === identity);

        return at < 0 ? null : [field, String(at), ...rest].join('.');
    }

    private adopt(record: RecordState<V>): void {
        this.record = record;
        this.lockVersion = record.lock_version;

        const mode = this.options.modeFor(record);

        if (mode !== this.mode) {
            this.mode = mode;
            this.requested = false;
            this.clearAutoTimers();

            if (mode === 'auto' && this.isDirty()) {
                this.scheduleAuto();
            }
        }
    }

    private async recheckSession(): Promise<void> {
        if (this.checkingSession) {
            return;
        }

        this.checkingSession = true;
        this.publish();

        const session = await this.options.sessionCheck(
            this.options.sessionUrl,
        );

        this.checkingSession = false;

        if (!this.running) {
            return;
        }

        if (
            session.kind === 'signed-in' &&
            session.userId === this.options.userId
        ) {
            this.problem = null;
        } else if (session.kind === 'signed-in') {
            this.problem = 'other-user';
        }

        this.publish();
        this.pump();
    }

    private scheduleAuto(): void {
        this.clearTimer('debounceTimer');
        this.debounceTimer = window.setTimeout(
            () => this.fireAuto(),
            this.options.debounceMs,
        );

        if (this.maxWaitTimer === null) {
            this.maxWaitTimer = window.setTimeout(
                () => this.fireAuto(),
                this.options.maxWaitMs,
            );
        }
    }

    private fireAuto(): void {
        this.clearAutoTimers();
        this.pump();
    }

    private scheduleRetry(): void {
        this.clearRetryTimer();
        const delay = Math.min(
            RETRY_MAX_MS,
            RETRY_BASE_MS * 2 ** this.retryAttempt,
        );
        this.retryAttempt++;
        this.retryTimer = window.setTimeout(() => {
            this.retryTimer = null;
            this.pump();
        }, delay);
    }

    private isBlocked(): boolean {
        return this.problem !== null && BLOCKING.includes(this.problem);
    }

    private problemReason(): Extract<ActionResult, { ok: false }>['reason'] {
        switch (this.problem) {
            case 'signed-out':
            case 'other-user':
                return 'signed-out';
            case 'offline':
            case 'server':
                return 'offline';
            case 'stuck':
                return 'failed';
            case 'conflict':
                return 'conflict';
            case 'invalid':
                return 'invalid';
            case null:
                return 'unsaved';
            default:
                return 'failed';
        }
    }

    /** A publish error stays until she changes that field and it saves. */
    private forgetActionErrors(before: V, saved: V): void {
        const kept: FieldErrors = {};

        for (const [key, messages] of Object.entries(this.actionErrors)) {
            const field = fieldOf(key);

            if (sameValues(before[field], saved[field])) {
                kept[key] = messages;
            }
        }

        this.actionErrors = kept;
    }

    private settleWaiters(ok: boolean): void {
        const waiters = this.waiters;
        this.waiters = [];
        waiters.forEach((resolve) => resolve(ok));
    }

    private clearTimer(
        name: 'debounceTimer' | 'maxWaitTimer' | 'retryTimer',
    ): void {
        const timer = this[name];

        if (timer !== null) {
            window.clearTimeout(timer);
            this[name] = null;
        }
    }

    private clearAutoTimers(): void {
        this.clearTimer('debounceTimer');
        this.clearTimer('maxWaitTimer');
    }

    private clearRetryTimer(): void {
        this.clearTimer('retryTimer');
    }

    private clearTimers(): void {
        this.clearAutoTimers();
        this.clearRetryTimer();
    }

    // ---- Recovery data --------------------------------------------------

    private offerable(entry: RecoveryEntry<V>): boolean {
        return (
            Date.now() - entry.changedAt <= RECOVERY_MAX_AGE_MS &&
            !sameValues(entry.values, this.record.values)
        );
    }

    private findRecovery(): RecoveryOffer<V> | null {
        if (!this.options.recoveryKey) {
            return null;
        }

        const entry = readRecovery<V>(this.options.recoveryKey);

        if (!entry || !this.offerable(entry)) {
            return null;
        }

        return {
            values: entry.values,
            changedAt: entry.changedAt,
            serverIsNewer: entry.baseVersion < this.record.lock_version,
        };
    }

    /** Keeps her unsaved values in this browser, or forgets them once stored. */
    private mirror(): void {
        const key = this.options.recoveryKey;

        if (!key || this.recoveryOffer || !this.running) {
            return;
        }

        if (this.isDirty()) {
            this.recoveryKept = writeRecovery<V>(key, {
                values: this.local,
                baseVersion: this.lockVersion,
                changedAt: this.changedAt || Date.now(),
                tab: this.tab,
            });
        } else {
            removeRecovery(key, this.tab);
        }
    }

    // ---- What she sees --------------------------------------------------

    private publish(): void {
        this.snapshot = this.buildSnapshot();
        this.listeners.forEach((listener) => listener());
    }

    private buildSnapshot(): SaverSnapshot<V> {
        const dirty = this.isDirty();
        const [status, detail] = this.describe(dirty);
        const errors: Record<string, string> = {};

        const placed: Array<[string | null, string[]]> = [
            ...Object.entries(this.actionErrors).map(
                ([key, messages]): [string | null, string[]] => [
                    this.placeError(key, this.actionErrorBase),
                    messages,
                ],
            ),
            ...Object.entries(this.saveErrors).map(
                ([key, messages]): [string | null, string[]] => [
                    this.placeError(key, this.refused),
                    messages,
                ],
            ),
        ];

        for (const [key, messages] of placed) {
            if (key !== null && messages.length > 0) {
                errors[key] = messages[0];
            }
        }

        return {
            values: this.local,
            record: this.record,
            mode: this.mode,
            status,
            detail,
            problem: this.problem,
            errors,
            dirty,
            busy: this.inFlight !== null,
            settled: this.isSettled(),
            conflict: this.conflict,
            recoveryOffer: this.recoveryOffer,
            recoveryKept: this.recoveryKept,
        };
    }

    private describe(dirty: boolean): [SaveStatus, string | undefined] {
        const noun = this.options.noun;

        switch (this.problem) {
            case 'offline':
                return ['unsaved', 'Trying again…'];
            case 'server':
                return ['failed', 'Trying again…'];
            case 'stuck':
                return [
                    'failed',
                    'This change could not be saved. Tell the person who looks after the site.',
                ];
            case 'signed-out':
                return ['unsaved', 'You need to sign in again.'];
            case 'other-user':
                return ['failed', 'Someone else is signed in.'];
            case 'conflict':
                return ['failed', `This ${noun} was changed somewhere else.`];
            case 'invalid':
                return ['failed', 'Check the highlighted field.'];
            case 'forbidden':
                return ['failed', `You can’t change this ${noun}.`];
            case 'not-found':
                return ['failed', `This ${noun} is no longer in the studio.`];
            case 'failed':
                return [
                    'failed',
                    'It is sent again when you change something, or with “Try now”.',
                ];
            case null:
                break;
        }

        if (this.inFlight || this.checkingSession) {
            return ['saving', undefined];
        }

        if (!dirty) {
            return ['saved', undefined];
        }

        // A draft is about to save itself: say so, rather than alarm her
        // between keystrokes.
        return this.mode === 'auto'
            ? ['saving', undefined]
            : [
                  'unsaved',
                  'Your changes aren’t on the site until you save them.',
              ];
    }
}
