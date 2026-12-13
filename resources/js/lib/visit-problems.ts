import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';
import { aDialogIsOpen, afterDialogs } from '@/lib/after-dialogs';
import { checkSession } from '@/lib/saving/transport';

/*
 * What a person is told when a page she asked for, or something she sent,
 * fails while the site is open in the browser (D-163; the design audit's
 * AU-02). The server's side of it is App\Http\ProblemPages.
 *
 * Left to itself Inertia shows the server's answer in a white box over the
 * dimmed page, or, when no answer came at all, nothing. Here every such
 * failure becomes one notice in the site's own words, shown by the layout
 * the page is in (components/site/site-problem-notice.tsx and
 * components/studio/studio-problem-notice.tsx). The page stays as
 * it is, with whatever was typed into it. Nothing is ever sent again by
 * itself: a page she asked to open can be asked for again with "Try again"
 * (opening a page changes nothing), and anything she sent is hers to send
 * again.
 *
 * Not touched: an answer that is itself a page ("not found", the studio's
 * "not available": Inertia shows it as any page); a new version of the
 * site or a redirect (Inertia's own); the studio's save queue and
 * uploads, which do not go through Inertia and speak for themselves; and a
 * request that says it handles its own failure (`onHttpException` or
 * `onNetworkError` returning false, as the gallery's next batch does).
 */

export type VisitProblemKind =
    /** No answer: offline, dropped or timed out. */
    | 'offline'
    /** The form token is no longer the session's (419). */
    | 'expired'
    /** Signed out of the studio while the page stood open (419, then asked). */
    | 'signed-out'
    /** Asked for too often (429). */
    | 'too-many'
    /** Not allowed (403). */
    | 'refused'
    /** No longer there (404, 410). */
    | 'missing'
    /** More than the server accepts (413). */
    | 'too-large'
    /** Maintenance, or a moment when the site cannot answer (503). */
    | 'unavailable'
    /** The server failed, or answered with something unexpected. */
    | 'failed'
    /** A look that could not be loaded (lib/site-theme.ts). */
    | 'look';

export type VisitProblem = {
    /** Tells one notice from the next. */
    id: number;
    kind: VisitProblemKind;
    /**
     * Whether it was something she sent (a form, a button that changes
     * something) and not a page she asked to open.
     */
    sent: boolean;
    /** Asks for the page again. Only for a page she asked to open. */
    retry: (() => void) | null;
};

type Foreground = {
    id: string;
    method: string;
    href: string;
};

let problem: VisitProblem | null = null;
let count = 0;
// Goes up whenever she begins something or a notice is shown: an answer
// that was being waited for meanwhile is then about the past.
let generation = 0;
let installed = false;
// The visit she is waiting for: one she began, not one a page makes by
// itself in the background (more pieces, a quiet refresh).
let foreground: Foreground | null = null;

const listeners = new Set<() => void>();

// A notice held back while a dialog leaves the page (below).
let holding: (() => void) | null = null;

function show(next: VisitProblem | null): void {
    problem = next;

    for (const listener of listeners) {
        listener();
    }
}

/**
 * A problem met while a dialog is open (a confirmation waiting on its
 * action, the phone menu) is shown once the dialog has gone: until then
 * the rest of the page is covered and hidden from assistive technology,
 * so a notice put there would be neither seen nor read out.
 */
function publish(next: VisitProblem | null): void {
    holding?.();
    holding = null;

    if (next !== null && aDialogIsOpen()) {
        holding = afterDialogs(
            () => true,
            () => {
                holding = null;
                show(next);
            },
        );

        return;
    }

    show(next);
}

/** Shows a notice. For a failure outside Inertia, such as a look that did not load. */
export function reportProblem(
    kind: VisitProblemKind,
    details: Partial<Pick<VisitProblem, 'sent' | 'retry'>> = {},
): void {
    count += 1;
    generation += 1;
    publish({
        id: count,
        kind,
        sent: details.sent ?? false,
        retry: details.retry ?? null,
    });
}

export function dismissProblem(): void {
    if (problem !== null || holding !== null) {
        publish(null);
    }
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => {
        listeners.delete(listener);
    };
}

/** The notice to show now, if any. */
export function useVisitProblem(): VisitProblem | null {
    return useSyncExternalStore(
        subscribe,
        () => problem,
        () => null,
    );
}

function kindOf(status: number): VisitProblemKind {
    switch (true) {
        case status === 419:
            return 'expired';
        case status === 429:
            return 'too-many';
        case status === 401 || status === 403:
            return 'refused';
        case status === 404 || status === 410:
            return 'missing';
        case status === 413:
            return 'too-large';
        case status === 503:
            return 'unavailable';
        default:
            return 'failed';
    }
}

function inStudio(): boolean {
    return /^\/studio(\/|$)/.test(window.location.pathname);
}

/**
 * A studio form refused for its token, or as sent by nobody: was she
 * signed out, or did only the token go stale? Asking also brings a fresh token (the refusal
 * itself already did). Signed out, she is offered the sign-in page in a
 * tab of its own, so this page and her typing stay (the notice).
 */
async function expiredInStudio(): Promise<void> {
    generation += 1;

    const asked = generation;
    // Fetched when it is first needed: the public site never asks. If it
    // cannot be fetched, the refusal is still said, as a stale token.
    let who: Awaited<ReturnType<typeof checkSession>>;

    try {
        const { session } = await import('@/routes/studio');
        who = await checkSession(session.url());
    } catch {
        if (generation === asked) {
            reportProblem('expired', { sent: true });
        }

        return;
    }

    // She has gone on to something else meanwhile.
    if (generation !== asked) {
        return;
    }

    reportProblem(who.kind === 'signed-out' ? 'signed-out' : 'expired', {
        sent: true,
    });
}

/**
 * Starts listening. Once, from app.tsx, in the browser only.
 */
export function installVisitProblemHandling(): void {
    if (installed || typeof window === 'undefined') {
        return;
    }

    installed = true;

    router.on('start', (event) => {
        const visit = event.detail.visit;

        if (visit.async || visit.prefetch) {
            return;
        }

        foreground = {
            id: visit.id,
            method: visit.method,
            href: visit.url.href,
        };
        // She has moved on: the last notice is about something past.
        generation += 1;
        dismissProblem();
    });

    router.on('finish', (event) => {
        if (foreground?.id === event.detail.visit.id) {
            foreground = null;
        }
    });

    router.on('httpException', (event) => {
        const response = event.detail.response;

        // A page of the site with a refusal's status ("not found"): shown
        // as any page.
        if (response.headers['x-inertia']) {
            return;
        }

        // While developing, the framework's own page about a failure in
        // the code is worth more than a kind sentence.
        if (import.meta.env.DEV && response.status >= 500) {
            return;
        }

        const failed = foreground;

        // Nothing she is waiting for: it fails quietly, where it was asked.
        if (failed === null) {
            return false;
        }

        const kind = kindOf(response.status);
        const sent = failed.method !== 'get';

        // In the studio, a form refused for its token (419) or because
        // nobody is signed in (401): which of the two decides the words.
        if ((kind === 'expired' || response.status === 401) && inStudio()) {
            void expiredInStudio();

            return false;
        }

        reportProblem(kind, {
            sent,
            retry: sent ? null : () => router.visit(failed.href),
        });

        return false;
    });

    router.on('networkError', () => {
        const failed = foreground;

        if (failed !== null) {
            const sent = failed.method !== 'get';

            reportProblem('offline', {
                sent,
                retry: sent ? null : () => router.visit(failed.href),
            });
        }

        // Handled, here or by saying nothing: no error is left unanswered
        // in the console for each one.
        return false;
    });
}

export type ProblemWords = {
    /** What happened. */
    headline: string;
    /** What it means for her, and what to do. */
    detail: string;
};

/**
 * The words for a problem. `place` is how the speaker names itself: "the
 * site" to a visitor, "the studio" to the artist.
 *
 * A failure that leaves the outcome unknown (no answer, a failure on the
 * server) never says that nothing was sent; a refusal says plainly that
 * nothing was.
 */
export function problemWords(
    problem: VisitProblem,
    place: string,
): ProblemWords {
    // True also where nothing was typed (a button, a chooser of files).
    const kept = 'Anything you typed is still here.';
    const Place = place.charAt(0).toUpperCase() + place.slice(1);
    // "On the site", "in the studio".
    const there = place === 'the studio' ? `in ${place}` : `on ${place}`;

    switch (problem.kind) {
        case 'offline':
            return problem.sent
                ? {
                      headline:
                          'No answer came back, so that may not have gone through.',
                      detail: `${kept} Check your connection, then try again.`,
                  }
                : {
                      headline: 'That page could not be reached.',
                      detail: 'Check your connection, then try again.',
                  };
        case 'expired':
            return {
                headline:
                    'This page had been open a long time, so that was not sent.',
                detail: 'Nothing you typed is lost. Please send it again.',
            };
        case 'signed-out':
            return {
                headline:
                    'You were signed out while this page was open, so that was not saved.',
                detail: `${kept} Sign in again in a new tab, then come back to this one and press the button again.`,
            };
        case 'too-many':
            return {
                headline: 'That was tried too many times in a short while.',
                detail: problem.sent
                    ? `${kept} Please wait a minute, then try again.`
                    : 'Please wait a minute, then try again.',
            };
        case 'refused':
            return {
                headline: 'That is not allowed, so nothing was changed.',
                detail: 'Load the page again to see how things stand now.',
            };
        case 'missing':
            return {
                headline: problem.sent
                    ? 'What that was about is no longer here, so nothing was changed.'
                    : 'That page is no longer here.',
                detail: 'Load the page again to see how things stand now.',
            };
        case 'too-large':
            return {
                headline: `That was more than ${place} can take at once, so it was not sent.`,
                detail: `${kept} Try again with less.`,
            };
        case 'unavailable':
            return problem.sent
                ? {
                      headline: `${Place} can’t answer just now, so that was not sent.`,
                      detail: `${kept} Please try again in a moment.`,
                  }
                : {
                      headline: `${Place} can’t answer just now.`,
                      detail: 'Please try again in a moment.',
                  };
        case 'look':
            return {
                headline: 'That look could not be loaded just now.',
                detail: 'Nothing on this page has changed. Please try again in a moment.',
            };
        case 'failed':
            return problem.sent
                ? {
                      headline: `Something went wrong ${there}, so that may not have gone through.`,
                      detail: `${kept} Please try again in a moment.`,
                  }
                : {
                      headline: `Something went wrong ${there}, and that page could not be opened.`,
                      detail: 'Please try again in a moment.',
                  };
    }
}

/** Whether "Load the page again" helps: the page no longer says how things stand. */
export function problemIsOutOfDate(problem: VisitProblem): boolean {
    return problem.kind === 'refused' || problem.kind === 'missing';
}
