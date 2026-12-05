import type { ConsoleMessage, Page } from '@playwright/test';

export const themes = ['misty-lake', 'alpine-dusk', 'winter-birches'] as const;

export type ThemeSlug = (typeof themes)[number];

export function themed(path: string, theme: ThemeSlug): string {
    return `${path}?theme=${theme}`;
}

/**
 * Collects console errors, uncaught exceptions and failed requests while a
 * page is in use, so a test can assert that none happened.
 */
export function watchForProblems(page: Page): string[] {
    const problems: string[] = [];

    page.on('console', (message: ConsoleMessage) => {
        if (message.type() === 'error') {
            problems.push(`console: ${message.text()}`);
        }
    });
    page.on('pageerror', (error) =>
        problems.push(`exception: ${error.message}`),
    );
    page.on('requestfailed', (request) => {
        problems.push(
            `request failed: ${request.url()} (${request.failure()?.errorText})`,
        );
    });
    page.on('response', (response) => {
        if (response.status() >= 400) {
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
