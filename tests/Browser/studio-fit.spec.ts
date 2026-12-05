import { mkdirSync } from 'node:fs';
import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';
import { signedInAs } from './auth';
import { test as locked } from './settings-lock';
import { settle, watchForProblems } from './support';

/**
 * Site settings and Activity fit the window without sideways scrolling and
 * load without console errors, at laptop, tablet and phone widths, in light
 * and dark, with a long subject name and a long line in the log to push on
 * the layout. On the desktop project each is also checked at 1366 x 768. A
 * screenshot of each is kept in storage/app/browser/screenshots/ to look at.
 *
 * The long subject is added once for the run (and removed again by the test
 * that made it), so nothing here depends on the other tests' data. It changes
 * the subjects, so it holds the settings lock (settings-lock.ts).
 */
const SHOTS = 'storage/app/browser/screenshots';
// The longest a subject's name may be is 60 characters; this is most of it.
const LONG_NAME = 'A very long subject name that must wrap';

type Scheme = 'light' | 'dark';

async function overflow(page: Page): Promise<number> {
    return page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
}

for (const scheme of ['light', 'dark'] as Scheme[]) {
    locked.describe(`fit in ${scheme}`, () => {
        locked.use({
            storageState: signedInAs('administrator'),
            lockedProjects: ['desktop', 'tablet', 'mobile'],
        });
        locked.describe.configure({ timeout: 120_000 });

        locked(
            `Site settings fits and loads cleanly`,
            async ({ page }, testInfo) => {
                mkdirSync(SHOTS, { recursive: true });
                await page.emulateMedia({ colorScheme: scheme });
                const problems = watchForProblems(page);
                const sizes: ({ width: number; height: number } | null)[] = [
                    null,
                ];

                if (testInfo.project.name === 'desktop') {
                    sizes.push({ width: 1366, height: 768 });
                }

                // A long name (and one removed) to push on the rows.
                await page.goto('/studio/site-settings');
                await settle(page);
                // Unique per run of the test: a removed subject's name stays taken.
                const name = `${LONG_NAME} ${testInfo.project.name[0]}${scheme[0]}${testInfo.repeatEachIndex}${testInfo.retry}${Date.now().toString(36).slice(-4)}`;
                await page.getByLabel('Add a subject').fill(name);
                await page.getByRole('button', { name: 'Add subject' }).click();
                await expect(
                    page.getByText(name, { exact: true }),
                ).toBeVisible();

                try {
                    for (const size of sizes) {
                        if (size) {
                            await page.setViewportSize(size);
                        }

                        const width = page.viewportSize()?.width;
                        await page.goto('/studio/site-settings');
                        await settle(page);
                        await expect(
                            page.getByRole('heading', {
                                level: 1,
                                name: 'Site settings',
                            }),
                        ).toBeVisible();
                        await expect(page.locator('html')).toHaveClass(
                            scheme === 'dark' ? /\bdark\b/ : /^(?!.*\bdark\b)/,
                        );
                        // Pictures are in before the picture is taken.
                        await page
                            .locator('[data-slot="theme-picker"] img')
                            .evaluateAll((images) =>
                                Promise.all(
                                    images.map(async (image) => {
                                        (image as HTMLImageElement).loading =
                                            'eager';
                                        await (image as HTMLImageElement)
                                            .decode()
                                            .catch(() => undefined);
                                    }),
                                ),
                            );

                        expect(
                            await overflow(page),
                            `Site settings at ${width}px, ${scheme}: no horizontal overflow`,
                        ).toBeLessThanOrEqual(0);

                        await page.screenshot({
                            path: `${SHOTS}/site-settings--${testInfo.project.name}-${width}--${scheme}.png`,
                            fullPage: true,
                        });
                    }
                } finally {
                    await page
                        .getByRole('button', { name: `Remove ${name}` })
                        .click();
                }

                expect(problems).toEqual([]);
            },
        );
    });

    test.describe(`activity fit in ${scheme}`, () => {
        test.use({ storageState: signedInAs('administrator') });

        test(`Activity fits and loads cleanly`, async ({
            page,
            request,
        }, testInfo) => {
            mkdirSync(SHOTS, { recursive: true });
            await page.emulateMedia({ colorScheme: scheme });
            const problems = watchForProblems(page);

            await request.post('/e2e/fixtures/activity', {
                data: {
                    count: 3,
                    summary: `A long line about something that was done, to see how it wraps on a narrow screen ${scheme}`,
                },
            });

            const sizes: ({ width: number; height: number } | null)[] = [null];

            if (testInfo.project.name === 'desktop') {
                sizes.push({ width: 1366, height: 768 });
            }

            for (const size of sizes) {
                if (size) {
                    await page.setViewportSize(size);
                }

                const width = page.viewportSize()?.width;
                await page.goto('/studio/activity');
                await settle(page);
                await expect(
                    page.getByRole('heading', { level: 1, name: 'Activity' }),
                ).toBeVisible();
                await expect(page.locator('html')).toHaveClass(
                    scheme === 'dark' ? /\bdark\b/ : /^(?!.*\bdark\b)/,
                );

                expect(
                    await overflow(page),
                    `Activity at ${width}px, ${scheme}: no horizontal overflow`,
                ).toBeLessThanOrEqual(0);

                await page.screenshot({
                    path: `${SHOTS}/activity--${testInfo.project.name}-${width}--${scheme}.png`,
                    fullPage: true,
                });
            }

            expect(problems).toEqual([]);
        });
    });
}
