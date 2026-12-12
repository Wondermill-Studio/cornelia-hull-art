import type { ActiveVisit, PendingVisit, VisitOptions } from '@inertiajs/core';
import { router } from '@inertiajs/react';

/**
 * A visit a leave guard stopped (`router.on('before')` returning false)
 * while it asks her whether to leave. Inertia then calls none of the
 * visit's own callbacks, so whoever started it, a confirmation waiting on
 * "Move to trash" for one (ConfirmDialog), would wait for ever.
 *
 * Inertia spreads a visit's options, its callbacks among them, into the
 * visit itself; these two give them back to their caller.
 */
type StoppedVisit = PendingVisit & VisitOptions;

/** She chose to leave: the same visit, with its caller's callbacks. */
export function sendAgain(visit: PendingVisit): void {
    const own = visit as StoppedVisit;

    router.visit(visit.url, {
        method: visit.method,
        data: visit.data,
        replace: visit.replace,
        preserveScroll: visit.preserveScroll,
        preserveState: visit.preserveState,
        headers: visit.headers,
        only: visit.only,
        except: visit.except,
        errorBag: visit.errorBag,
        onCancelToken: own.onCancelToken,
        onBeforeUpdate: own.onBeforeUpdate,
        onStart: own.onStart,
        onProgress: own.onProgress,
        onFinish: own.onFinish,
        onCancel: own.onCancel,
        onSuccess: own.onSuccess,
        onError: own.onError,
        onHttpException: own.onHttpException,
        onNetworkError: own.onNetworkError,
        onFlash: own.onFlash,
    });
}

/** She stayed: the caller hears that the visit was cancelled and is over. */
export function neverSent(visit: PendingVisit): void {
    const own = visit as StoppedVisit;

    own.onCancel?.();
    own.onFinish?.(visit as ActiveVisit);
}
