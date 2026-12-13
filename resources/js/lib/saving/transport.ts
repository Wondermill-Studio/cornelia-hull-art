/**
 * The wire format of the studio's save contract (App\Saving\RecordSaver) and
 * the one function that sends to it. Only the save queue (save-queue.ts)
 * calls this; nothing else in the studio talks to a save endpoint.
 *
 * Plain fetch, not an Inertia visit: a save must never replace the page,
 * follow a redirect to the sign-in form or show an error page, and the queue
 * needs every answer, including a dropped connection, as a value it can act
 * on.
 */

/** The stored state of a record, as every answer and the edit screen carry it. */
export type RecordState<V> = {
    lock_version: number;
    values: V;
    /** draft, published… */
    status: string;
    status_label?: string;
    [key: string]: unknown;
};

export type FieldErrors = Record<string, string[]>;

/** What came back, sorted into what the queue does about it. */
export type Reply<V> =
    | { kind: 'saved'; record: RecordState<V>; replayed: boolean }
    | {
          kind: 'invalid';
          record: RecordState<V> | null;
          errors: FieldErrors;
          /** Fields stored even so (a draft); null when the answer did not say. */
          savedFields: string[] | null;
          message: string;
      }
    | { kind: 'conflict'; record: RecordState<V> }
    /** Not signed in: ask her to sign in again, then send the same thing. */
    | { kind: 'signed-out' }
    /**
     * Someone else is signed in now (the server compared USER_HEADER):
     * nothing was read or written. Wait until she signs in as herself.
     */
    | { kind: 'other-user' }
    /** Signed in but the form token is stale: refresh it and send again. */
    | { kind: 'token-expired' }
    | { kind: 'forbidden' }
    | { kind: 'not-found' }
    /** The server failed. Whether it applied the request is unknown. */
    | { kind: 'server-error'; status: number }
    /** No answer at all: offline, dropped or timed out. Outcome unknown. */
    | { kind: 'offline' }
    /** Any other refusal; the request was not applied. */
    | { kind: 'refused'; status: number };

export type Method = 'GET' | 'POST' | 'PUT';

export type Transport = <V>(
    method: Method,
    url: string,
    body?: unknown,
    /** The id of the person the request is for (App\Saving\RecordSaver). */
    userId?: number,
) => Promise<Reply<V>>;

/**
 * Names the person a save is for. The server refuses it, unread, if
 * someone else is signed in by the time it arrives.
 */
export const USER_HEADER = 'X-Studio-User';

/** How long one request may take before it counts as dropped. */
export const REQUEST_TIMEOUT_MS = 30_000;

/**
 * Laravel's XSRF-TOKEN cookie, read fresh for every request, so a token
 * renewed by another tab (signing in again there) is picked up here.
 */
export function xsrfToken(): string | null {
    const match = document.cookie
        .split('; ')
        .find((part) => part.startsWith('XSRF-TOKEN='));

    return match ? decodeURIComponent(match.slice('XSRF-TOKEN='.length)) : null;
}

export const sendJson: Transport = async <V>(
    method: Method,
    url: string,
    body?: unknown,
    userId?: number,
): Promise<Reply<V>> => {
    const controller = new AbortController();
    const timer = window.setTimeout(
        () => controller.abort(),
        REQUEST_TIMEOUT_MS,
    );
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };
    const token = xsrfToken();

    if (token) {
        headers['X-XSRF-TOKEN'] = token;
    }

    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }

    if (userId !== undefined) {
        headers[USER_HEADER] = String(userId);
    }

    let response: Response;

    try {
        response = await fetch(url, {
            method,
            headers,
            body: body === undefined ? undefined : JSON.stringify(body),
            credentials: 'same-origin',
            // A redirect is never an answer to a save: the sign-in check
            // answers in JSON. Seeing one means she is not signed in.
            redirect: 'manual',
            cache: 'no-store',
            signal: controller.signal,
        });
    } catch {
        return { kind: 'offline' };
    } finally {
        window.clearTimeout(timer);
    }

    if (response.type === 'opaqueredirect') {
        return { kind: 'signed-out' };
    }

    let data: Record<string, unknown> = {};

    try {
        data = (await response.json()) as Record<string, unknown>;
    } catch {
        // A body that is not JSON is judged by its status alone.
    }

    const record = (data.record ?? null) as RecordState<V> | null;

    if (data.outcome === 'other_user') {
        return { kind: 'other-user' };
    }

    switch (true) {
        case response.ok && record !== null:
            return {
                kind: 'saved',
                record: record as RecordState<V>,
                replayed: data.replayed === true,
            };
        case response.ok:
            // A 2xx without the contract's body: not something we sent to.
            return { kind: 'server-error', status: response.status };
        case response.status === 422:
            return {
                kind: 'invalid',
                record,
                errors: (data.errors ?? {}) as FieldErrors,
                savedFields: Array.isArray(data.saved_fields)
                    ? (data.saved_fields as string[])
                    : null,
                message:
                    typeof data.message === 'string'
                        ? data.message
                        : 'Check the highlighted fields.',
            };
        case response.status === 409 && record !== null:
            return { kind: 'conflict', record: record as RecordState<V> };
        case response.status === 401:
            return { kind: 'signed-out' };
        case response.status === 419:
            return { kind: 'token-expired' };
        case response.status === 403:
            return { kind: 'forbidden' };
        case response.status === 404:
            return { kind: 'not-found' };
        case response.status >= 500:
            return { kind: 'server-error', status: response.status };
        default:
            return { kind: 'refused', status: response.status };
    }
};

/**
 * Who is signed in now. Also renews the XSRF-TOKEN cookie, like any
 * response from the studio.
 */
export type SessionCheck =
    | { kind: 'signed-in'; userId: number }
    | { kind: 'signed-out' }
    | { kind: 'unknown' };

export async function checkSession(url: string): Promise<SessionCheck> {
    try {
        const response = await fetch(url, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            redirect: 'manual',
            cache: 'no-store',
        });

        if (response.type === 'opaqueredirect' || response.status === 401) {
            return { kind: 'signed-out' };
        }

        if (!response.ok) {
            return { kind: 'unknown' };
        }

        const data = (await response.json()) as { user_id?: unknown };

        return typeof data.user_id === 'number'
            ? { kind: 'signed-in', userId: data.user_id }
            : { kind: 'signed-out' };
    } catch {
        return { kind: 'unknown' };
    }
}

/** A new identifier for one save (a version 4 UUID). */
export function newSaveId(): string {
    if (typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    // randomUUID needs a secure context; getRandomValues does not.
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) =>
        byte.toString(16).padStart(2, '0'),
    ).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}
