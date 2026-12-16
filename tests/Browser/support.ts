import type { ConsoleMessage, Locator, Page, Request } from '@playwright/test';

export const themes = [
    'morning-mist',
    'birch-shore',
    'rose-dawn',
    'meadow-stone',
    'blue-hour',
] as const;

export type ThemeSlug = (typeof themes)[number];

export function themed(path: string, theme: ThemeSlug): string {
    return `${path}?theme=${theme}`;
}

/**
 * A response a test asks for on purpose, such as a refusal it checks. The
 * path is given exactly, or, where part of it is made up by the server (an
 * order's address), as a pattern for the whole path.
 */
export type ExpectedResponse = { status: number; path: string | RegExp };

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
    {
        expected = [],
        leftBehind = ['font'],
    }: {
        expected?: ExpectedResponse[];
        /**
         * The kinds of request that may be cancelled by the page being
         * left, by the rule above. Fonts everywhere. The shop's tests
         * leave whole pages for the payment page and back, so there it
         * is also a picture further down the page and the animation code
         * (shop-support.ts, watchShop()).
         */
        leftBehind?: string[];
    } = {},
): string[] {
    const problems: string[] = [];
    const isExpected = (status: number, url: string | undefined) => {
        if (url === undefined || url === '') {
            return false;
        }

        const path = new URL(url, 'http://localhost').pathname;

        return expected.some(
            (response) =>
                response.status === status &&
                (typeof response.path === 'string'
                    ? response.path === path
                    : response.path.test(path)),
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

        if (leftBehind.includes(request.resourceType())) {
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
            leftBehind.includes(request.resourceType()) &&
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
 * The contrast of an element's words as they are on the screen, read from
 * the pixels of a picture of it: between the ground (the middle of all its
 * lightnesses) and its darkest and its lightest ink. Computed styles cannot
 * say this: a browser that darkens pages by itself changes what is drawn
 * and reports the colours the page asked for.
 */
export async function drawnContrast(
    element: Locator,
): Promise<{ dark: number; light: number }> {
    const picture = (await element.screenshot()).toString('base64');

    return element.page().evaluate(async (data) => {
        const image = new Image();
        image.src = `data:image/png;base64,${data}`;
        await image.decode();

        const canvas = document.createElement('canvas');
        canvas.width = image.width;
        canvas.height = image.height;
        const context = canvas.getContext('2d')!;
        context.drawImage(image, 0, 0);

        const linear = (value: number) => {
            const part = value / 255;

            return part <= 0.03928
                ? part / 12.92
                : ((part + 0.055) / 1.055) ** 2.4;
        };
        const pixels = context.getImageData(
            0,
            0,
            image.width,
            image.height,
        ).data;
        const lightness: number[] = [];

        for (let at = 0; at < pixels.length; at += 4) {
            lightness.push(
                0.2126 * linear(pixels[at]) +
                    0.7152 * linear(pixels[at + 1]) +
                    0.0722 * linear(pixels[at + 2]),
            );
        }

        lightness.sort((a, b) => a - b);

        const at = (part: number) =>
            lightness[Math.floor((lightness.length - 1) * part)];
        const ratio = (a: number, b: number) =>
            (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);

        return {
            dark: ratio(at(0.5), at(0.01)),
            light: ratio(at(0.5), at(0.995)),
        };
    }, picture);
}

/**
 * Waits until fonts and eagerly loaded images are in and what covers a
 * public page while it is put together has lifted, so layout is final.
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
    await page.waitForFunction(() => !document.querySelector('[data-arrival]'));
}

/**
 * Scrolls through the page so lazy images load, waits for them, and ends at
 * the top.
 *
 * A page that fetches more as its end comes near (the gallery) may get a
 * batch after the scrolling is over. Seen on 8 December 2026: the third
 * batch landed 135 ms after the scroll back to the top, while a picture of
 * the second was still on its way; its pictures were lazy and far below, so
 * they never loaded and the wait ran out the test's time. So the wait goes
 * to whatever is still missing, and is over only when nothing is being
 * fetched (`aria-busy`), every picture is in and the page has kept its
 * height for a few frames: the time a batch asked for at the very end
 * takes to show that it is on its way.
 */
export async function loadEverything(page: Page): Promise<void> {
    await page.evaluate(async () => {
        for (let y = 0; y < document.body.scrollHeight; y += 400) {
            window.scrollTo(0, y);
            await new Promise((resolve) => requestAnimationFrame(resolve));
        }
    });
    // Asked again at every frame. Images that are not rendered (a hidden
    // face) are never fetched.
    await page.waitForFunction(() => {
        const seen = window as unknown as {
            loadEverything?: { height: number; frames: number };
        };
        const height = document.body.scrollHeight;
        const missing = Array.from(document.images).find(
            (image) => image.getClientRects().length > 0 && !image.complete,
        );
        const fetching = document.querySelector('[aria-busy="true"]') !== null;

        if (missing || fetching || seen.loadEverything?.height !== height) {
            seen.loadEverything = { height, frames: 0 };
            missing?.scrollIntoView({ behavior: 'instant', block: 'center' });

            return false;
        }

        seen.loadEverything.frames += 1;

        return seen.loadEverything.frames >= 5;
    });
    await page.evaluate(() => window.scrollTo(0, 0));
}

/**
 * The one place artwork is shown in a square that may hide its edges, by
 * the owner's choice (`D-274`): the two faces of "Turn it over". Every
 * other artwork image is checked whole with findCroppedArtwork, using this
 * to leave them out.
 */
export const notInSquare = ':not([data-thumbnail-frame] img)';

/**
 * The square thumbnails inside each element matching `scope` that are not
 * as `D-274` has them: each frame square, all of one size within the same
 * element, the photograph covering it at the file's own proportions (never
 * stretched) and named with its size.
 */
export async function findWrongSquares(
    page: Page,
    scope: string,
): Promise<{ count: number; found: string[] }> {
    return page.evaluate((scope) => {
        const found: string[] = [];
        let count = 0;

        for (const place of Array.from(document.querySelectorAll(scope))) {
            const frames = Array.from(
                place.querySelectorAll<HTMLElement>('[data-thumbnail-frame]'),
            ).filter((frame) => frame.getClientRects().length > 0);
            const widths: number[] = [];
            count += frames.length;

            for (const frame of frames) {
                const box = frame.getBoundingClientRect();
                const image = frame.querySelector('img');
                widths.push(box.width);

                if (Math.abs(box.width - box.height) > 1) {
                    found.push(`a frame of ${box.width} by ${box.height}`);
                }

                if (!image) {
                    found.push('a frame without a picture');
                    continue;
                }

                const name = image.src.split('/').pop();
                const drawn = image.getBoundingClientRect();
                const natural = image.naturalWidth / image.naturalHeight;
                const declared =
                    Number(image.getAttribute('width')) /
                    Number(image.getAttribute('height'));
                const rounding =
                    1 / Math.min(image.naturalWidth, image.naturalHeight);

                if (getComputedStyle(image).objectFit !== 'cover') {
                    found.push(`${name}: not covering its square`);
                }
                if (
                    Math.abs(drawn.width - box.width) > 1 ||
                    Math.abs(drawn.height - box.height) > 1
                ) {
                    found.push(`${name}: does not fill its square`);
                }
                if (Math.abs(declared - natural) / natural > 0.01 + rounding) {
                    found.push(`${name}: declared size is not the file's`);
                }
            }

            if (widths.length > 1) {
                const spread = Math.max(...widths) - Math.min(...widths);

                if (spread > 1) {
                    found.push(
                        `squares of different sizes: ${widths.join(', ')}`,
                    );
                }
            }
        }

        return { count, found };
    }, scope);
}

/**
 * Artwork images matching the selector that are cropped, distorted, clipped
 * by an ancestor or missing their size. Scenery (/themes/) is left out: it
 * may be cropped.
 */
export async function findCroppedArtwork(
    page: Page,
    selector: string,
): Promise<{ count: number; found: string[] }> {
    return page.evaluate((selector) => {
        const found: string[] = [];
        const artwork = Array.from(
            document.querySelectorAll<HTMLImageElement>(selector),
        ).filter(
            (image) =>
                !image.src.includes('/themes/') &&
                image.getClientRects().length > 0,
        );

        for (const image of artwork) {
            const box = image.getBoundingClientRect();
            const name = image.src.split('/').pop();
            const natural = image.naturalWidth / image.naturalHeight;
            const declared =
                Number(image.getAttribute('width')) /
                Number(image.getAttribute('height'));
            const shown = box.width / box.height;

            if (!image.getAttribute('width')) {
                found.push(`${name}: no width and height`);
            }
            // naturalWidth and naturalHeight of a picture chosen from a
            // srcset are its size at the density chosen, in whole pixels,
            // so a small one's proportions are only that exact.
            const rounding =
                1 / Math.min(image.naturalWidth, image.naturalHeight);
            if (Math.abs(declared - natural) / natural > 0.01 + rounding) {
                found.push(`${name}: declared size is not the file's`);
            }
            if (Math.abs(shown - natural) / natural > 0.015 + rounding) {
                found.push(`${name}: shown at ${shown}, is ${natural}`);
            }
            if (['cover', 'none'].includes(getComputedStyle(image).objectFit)) {
                found.push(`${name}: object-fit crops`);
            }

            // No ancestor that clips may cut it off.
            for (
                let parent = image.parentElement;
                parent;
                parent = parent.parentElement
            ) {
                if (getComputedStyle(parent).overflow === 'visible') {
                    continue;
                }
                const clip = parent.getBoundingClientRect();
                if (
                    box.left < clip.left - 0.5 ||
                    box.right > clip.right + 0.5 ||
                    box.top < clip.top - 0.5 ||
                    box.bottom > clip.bottom + 0.5
                ) {
                    found.push(`${name}: clipped by ${parent.tagName}`);
                }
            }
        }

        return { count: artwork.length, found };
    }, selector);
}
