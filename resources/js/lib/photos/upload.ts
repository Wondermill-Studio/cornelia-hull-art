/**
 * Sending one photograph to the studio (App\Http\Controllers\Studio\PhotoController
 * and App\Http\Controllers\PhotoUploadController). The photo field of work
 * package 7 calls uploadPhoto(); nothing else in the studio sends a file.
 *
 * Two steps:
 *
 * 1. A ticket, asked for in her session (an ordinary studio request, with
 *    the form token and USER_HEADER). It names her, the piece or page and
 *    this upload's id, and lasts a few minutes.
 * 2. The file, sent with the ticket in a header to a route that runs
 *    without the session: a large file on a slow line never holds up her
 *    other studio requests, and signing in again in another tab (a new
 *    session id) does not break it. No cookie is needed or sent.
 *
 * The upload id is made here, once per file, and kept across retries: the
 * server stores one photograph per id, so sending again after a lost answer
 * can never make two. Before sending again it asks whether the first one
 * arrived. Each step is one request; the ticket and upload id would let a
 * later version send a large file in pieces without changing the field.
 *
 * Positive confirmation: an upload only counts as done when the server's
 * answer names this upload id, this byte count and, where the browser can
 * compute it, this file's SHA-256.
 */

import { USER_HEADER, xsrfToken } from '@/lib/saving/transport';

/** A photograph as the studio's photo routes present it (App\Photos\PhotoPresenter). */
export type StudioPhoto = {
    id: number;
    /** live, staged (added to a piece on the site, not yet saved) or removed */
    standing: 'live' | 'staged' | 'removed';
    position: number;
    /** Her working word for it; seen only in the studio. */
    label: string | null;
    /** What visitors are shown beside it, if she wrote anything. */
    caption: string | null;
    /** The side of the piece it shows for "Turn it over", if she chose one. */
    face?: 'front' | 'reverse' | null;
    alt_text: string | null;
    /** Upright size of the source, in pixels. */
    width: number;
    height: number;
    original_name: string;
    byte_size: number;
    checksum_sha256: string;
    /**
     * pending: preparing for the first time; regenerating: new sizes on the
     * way, the current ones still in use; ready; failed: none could be made.
     */
    sizes_state: 'pending' | 'regenerating' | 'ready' | 'failed';
    /**
     * Her words for why the sizes could not be made, when they failed, or
     * why new ones could not be made (ready, earlier sizes kept).
     */
    sizes_message: string | null;
    /** Private studio addresses of the sizes. Empty until first made. */
    sizes: Partial<
        Record<
            'thumbnail' | 'gallery' | 'full',
            { width: number; height: number; url: string }
        >
    >;
    /**
     * On a removed photo, the one that replaced it; on a live photo of a
     * piece on the site, the replacement that takes its place at Save.
     */
    replaced_by_id: number | null;
    upload_id: string | null;
    source_url: string;
    status_url: string;
    added_at: string | null;
    removed_at: string | null;
};

/** The photographs of one piece or page (PhotoPresenter::all). */
export type StudioPhotos = {
    lock_version: number;
    photos: StudioPhoto[];
    removed: StudioPhoto[];
};

type Ticket = {
    ticket: string;
    header: string;
    upload_url: string;
    status_url: string;
    expires_at: string;
    max_bytes: number;
};

type StoredAnswer = {
    outcome: 'stored';
    replayed: boolean;
    upload_id: string;
    checksum_sha256: string;
    byte_size: number;
    photo: StudioPhoto;
    duplicates: { id: number; standing: string; label: string | null }[];
    duplicate_question: string | null;
};

/** How an upload ended, sorted into what the field does about it. */
export type UploadResult =
    | {
          kind: 'stored';
          photo: StudioPhoto;
          /** This was a retry of an upload the server already had. */
          replayed: boolean;
          /** sha256: the checksum was compared; size: the browser could not compute it, so only the size was. */
          confirmedBy: 'sha256' | 'size';
          /** The same file already on this piece: ask her whether to keep both. */
          duplicates: { id: number; standing: string; label: string | null }[];
          duplicateQuestion: string | null;
      }
    /** Not accepted (wrong kind, too large, cannot be read…): show `message`; nothing was stored. */
    | { kind: 'refused'; reason: string; message: string }
    /** She may no longer add photographs here, or the piece went to the trash. */
    | { kind: 'not-allowed'; message: string }
    /** Her session has ended: sign in again, then retry with the same upload id. */
    | { kind: 'signed-out' }
    /** Someone else is signed in now; nothing was sent. */
    | { kind: 'other-user' }
    /** She cancelled. The file may or may not have arrived: retry() or check() tells. */
    | { kind: 'cancelled' }
    /** No answer, or the server failed: the outcome is unknown; retrying is safe. */
    | { kind: 'failed'; status: number | null }
    /** The server's answer does not match this file. Treat as not stored; tell her. */
    | { kind: 'mismatch' };

export type UploadProgress = { sent: number; total: number };

export type UploadOptions = {
    /** The piece's or page's photo routes, e.g. /studio/artwork/12/photos */
    photosUrl: string;
    /** The signed-in person's id (USER_HEADER). */
    userId: number;
    file: File;
    /** Keep and pass back on a retry of the same file. Made when absent. */
    uploadId?: string;
    onProgress?: (progress: UploadProgress) => void;
    signal?: AbortSignal;
};

/** A new id for one file's upload; reuse it for every retry of that file. */
export function newUploadId(): string {
    return crypto.randomUUID();
}

/**
 * Sends one file and resolves with what happened. Never rejects: every
 * outcome, including a dropped connection or a cancel, is a value.
 */
export async function uploadPhoto(
    options: UploadOptions,
): Promise<UploadResult & { uploadId: string }> {
    const uploadId = options.uploadId ?? newUploadId();
    const result = await run(
        { ...options, uploadId },
        options.uploadId !== undefined,
    );

    return { ...result, uploadId };
}

async function run(
    options: UploadOptions & { uploadId: string },
    isRetry: boolean,
): Promise<UploadResult> {
    const checksum = sha256(options.file);
    let ticket = await askForTicket(options);

    if ('kind' in ticket) {
        return ticket;
    }

    // A retry: if the first attempt arrived, say so without sending it again.
    if (isRetry && options.signal?.aborted !== true) {
        const earlier = await askStatus(ticket, options.signal);

        if (earlier !== null) {
            return confirm(earlier, options, await checksum);
        }
    }

    let answer = await send(ticket, options);

    // The ticket ran out while waiting (a long queue of files): one fresh try.
    if (
        answer.status === 403 &&
        answer.body?.outcome === 'ticket_refused' &&
        answer.body.reason === 'ticket'
    ) {
        const renewed = await askForTicket(options);

        if ('kind' in renewed) {
            return renewed;
        }

        ticket = renewed;
        answer = await send(ticket, options);
    }

    if (answer.status === 0) {
        return options.signal?.aborted
            ? { kind: 'cancelled' }
            : { kind: 'failed', status: null };
    }

    const body = answer.body;

    if (
        (answer.status === 200 || answer.status === 201) &&
        body?.outcome === 'stored'
    ) {
        return confirm(body as StoredAnswer, options, await checksum);
    }

    if (body?.outcome === 'refused') {
        return {
            kind: 'refused',
            reason: text(body.reason),
            message: text(body.message),
        };
    }

    if (body?.outcome === 'ticket_refused') {
        return { kind: 'not-allowed', message: text(body.message) };
    }

    if (answer.status === 413) {
        return {
            kind: 'refused',
            reason: 'too_large_unknown',
            message: 'This file is too large to send.',
        };
    }

    return { kind: 'failed', status: answer.status };
}

/** Whether a stored answer is this file. */
function confirm(
    answer: StoredAnswer,
    options: UploadOptions & { uploadId: string },
    checksum: string | null,
): UploadResult {
    if (
        answer.upload_id !== options.uploadId ||
        answer.byte_size !== options.file.size
    ) {
        return { kind: 'mismatch' };
    }

    if (checksum !== null && checksum !== answer.checksum_sha256) {
        return { kind: 'mismatch' };
    }

    return {
        kind: 'stored',
        photo: answer.photo,
        replayed: answer.replayed,
        confirmedBy: checksum === null ? 'size' : 'sha256',
        duplicates: answer.duplicates,
        duplicateQuestion: answer.duplicate_question,
    };
}

async function askForTicket(
    options: UploadOptions & { uploadId: string },
): Promise<Ticket | UploadResult> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        [USER_HEADER]: String(options.userId),
    };
    const token = xsrfToken();

    if (token) {
        headers['X-XSRF-TOKEN'] = token;
    }

    let response: Response;

    try {
        response = await fetch(`${options.photosUrl}/tickets`, {
            method: 'POST',
            headers,
            credentials: 'same-origin',
            signal: options.signal,
            body: JSON.stringify({
                upload_id: options.uploadId,
                file_name: options.file.name,
                byte_size: options.file.size,
            }),
        });
    } catch {
        return options.signal?.aborted
            ? { kind: 'cancelled' }
            : { kind: 'failed', status: null };
    }

    const body = (await response.json().catch(() => null)) as Record<
        string,
        unknown
    > | null;

    if (response.ok && body && typeof body.ticket === 'string') {
        return body as unknown as Ticket;
    }

    if (response.status === 401 || response.status === 419) {
        return { kind: 'signed-out' };
    }

    if (response.status === 403 && body?.outcome === 'other_user') {
        return { kind: 'other-user' };
    }

    if (response.status === 403 || response.status === 404) {
        return { kind: 'not-allowed', message: text(body?.message) };
    }

    if (response.status === 422 && body?.outcome === 'refused') {
        return {
            kind: 'refused',
            reason: text(body.reason),
            message: text(body.message),
        };
    }

    return { kind: 'failed', status: response.status };
}

async function askStatus(
    ticket: Ticket,
    signal?: AbortSignal,
): Promise<StoredAnswer | null> {
    try {
        const response = await fetch(ticket.status_url, {
            headers: {
                Accept: 'application/json',
                [ticket.header]: ticket.ticket,
            },
            credentials: 'omit',
            signal,
        });
        const body = (await response
            .json()
            .catch(() => null)) as StoredAnswer | null;

        return response.ok && body?.outcome === 'stored' ? body : null;
    } catch {
        return null;
    }
}

/** The file, with progress, through XMLHttpRequest (fetch reports no upload progress). */
function send(
    ticket: Ticket,
    options: UploadOptions,
): Promise<{ status: number; body: Record<string, unknown> | null }> {
    return new Promise((resolve) => {
        const request = new XMLHttpRequest();
        const form = new FormData();
        form.append('file', options.file, options.file.name);

        const abort = () => request.abort();
        options.signal?.addEventListener('abort', abort, { once: true });

        const finish = (status: number) => {
            options.signal?.removeEventListener('abort', abort);
            let body: Record<string, unknown> | null = null;

            try {
                body =
                    status === 0
                        ? null
                        : (JSON.parse(request.responseText) as Record<
                              string,
                              unknown
                          >);
            } catch {
                body = null;
            }

            resolve({ status, body });
        };

        request.open('POST', ticket.upload_url);
        request.withCredentials = false;
        request.setRequestHeader('Accept', 'application/json');
        request.setRequestHeader(ticket.header, ticket.ticket);
        request.upload.onprogress = (event) => {
            if (event.lengthComputable) {
                options.onProgress?.({
                    sent: event.loaded,
                    total: event.total,
                });
            }
        };
        request.onload = () => finish(request.status);
        request.onerror = () => finish(0);
        request.onabort = () => finish(0);
        request.ontimeout = () => finish(0);

        if (options.signal?.aborted) {
            finish(0);

            return;
        }

        request.send(form);
    });
}

/**
 * The file's SHA-256 in hex, or null where the browser cannot compute it
 * (outside a secure context crypto.subtle does not exist).
 */
async function sha256(file: File): Promise<string | null> {
    if (typeof crypto === 'undefined' || crypto.subtle === undefined) {
        return null;
    }

    try {
        const digest = await crypto.subtle.digest(
            'SHA-256',
            await file.arrayBuffer(),
        );

        return Array.from(new Uint8Array(digest), (byte) =>
            byte.toString(16).padStart(2, '0'),
        ).join('');
    } catch {
        return null;
    }
}

/** A string from an answer, or '' when it is not one. */
function text(value: unknown): string {
    return typeof value === 'string' ? value : '';
}
