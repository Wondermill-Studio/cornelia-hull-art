import type { ConsoleMessage, Page, Request } from '@playwright/test';

export const themes = ['misty-lake', 'alpine-dusk', 'winter-birches'] as const;

export type ThemeSlug = (typeof themes)[number];

export function themed(path: string, theme: ThemeSlug): string {
    return `${path}?theme=${theme}`;
}

/** A response a test asks for on purpose, such as a refusal it checks. */
export type ExpectedResponse = { status: number; path: string };

/**
 * Collects console errors, uncaught exceptions and failed requests while a
 * page is in use, so a test can assert that none happened.
 *
 * Two things are left out, and only these:
 *
 * - The responses in `expected`, each by its status and path, with the
 *   console line Chromium writes for it ("Failed to load resource: the
 *   server responded with a status of …", which names the address only in
 *   its location). Nothing else with that status, or at another address.
 * - A font cancelled (net::ERR_ABORTED) because the document that asked for
 *   it was being left: a page load of the main frame (page.goto, a link
 *   that leaves the app, a full page load such as signing out) began after
 *   the font was asked for, or was already under way when it was. The
 *   browser cancels what the old document was still loading; that is the
 *   page being left, not a fault. A font cancelled with no page load to
 *   explain it, or any other request cancelled, is still a problem.
 */
export function watchForProblems(
    page: Page,
    { expected = [] }: { expected?: ExpectedResponse[] } = {},
): string[] {
    const problems: string[] = [];
    const isExpected = (status: number, url: string | undefined) => {
        if (url === undefined || url === '') {
            return false;
        }

        const path = new URL(url, 'http://localhost').pathname;

        return expected.some(
            (response) => response.status === status && response.path === path,
        );
    };

    // Page loads of the main frame begun so far, and those not yet answered.
    let pageLoads = 0;
    const unanswered = new Set<Request>();
    // For each font, the number of page loads begun before its document.
    const documentOf = new WeakMap<Request, number>();

    page.on('request', (request) => {
        if (
            request.isNavigationRequest() &&
            request.frame() === page.mainFrame()
        ) {
            pageLoads++;
            unanswered.add(request);
        }

        if (request.resourceType() === 'font') {
            // Asked for while a page load is unanswered: by the document
            // being left, which the newest load will replace.
            documentOf.set(
                request,
                unanswered.size > 0 ? pageLoads - 1 : pageLoads,
            );
        }
    });
    page.on('response', (response) => {
        unanswered.delete(response.request());
    });

    page.on('console', (message: ConsoleMessage) => {
        if (message.type() !== 'error') {
            return;
        }

        const status = /status of (\d{3})/.exec(message.text())?.[1];

        if (
            status !== undefined &&
            message.text().startsWith('Failed to load resource') &&
            isExpected(Number(status), message.location().url)
        ) {
            return;
        }

        problems.push(`console: ${message.text()}`);
    });
    page.on('pageerror', (error) =>
        problems.push(`exception: ${error.message}`),
    );
    page.on('requestfailed', (request) => {
        unanswered.delete(request);
        const error = request.failure()?.errorText;
        const loadedBy = documentOf.get(request);

        if (
            error === 'net::ERR_ABORTED' &&
            request.resourceType() === 'font' &&
            loadedBy !== undefined &&
            pageLoads > loadedBy
        ) {
            return;
        }

        problems.push(`request failed: ${request.url()} (${error})`);
    });
    page.on('response', (response) => {
        if (
            response.status() >= 400 &&
            !isExpected(response.status(), response.url())
        ) {
            problems.push(`HTTP ${response.status()}: ${response.url()}`);
        }
    });

    return problems;
}

/**
 * Waits until fonts and eagerly loaded images are in, so layout is final.
 * Lazy images are skipped: they only load once scrolled near.
 */
export async function settle(page: Page): Promise<void> {
    // Not 'networkidle': the dev server keeps a hot-reload connection open.
    await page.waitForLoadState('load');
    await page.evaluate(async () => {
        await document.fonts.ready;
        await Promise.all(
            Array.from(document.images)
                .filter((image) => !image.complete && image.loading !== 'lazy')
                .map(
                    (image) =>
                        new Promise((resolve) => {
                            image.addEventListener('load', resolve, {
                                once: true,
                            });
                            image.addEventListener('error', resolve, {
                                once: true,
                            });
                        }),
                ),
        );
    });
}
