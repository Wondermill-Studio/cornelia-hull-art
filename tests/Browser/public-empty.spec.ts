import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { settle, themed, themes, watchForProblems } from './support';

/**
 * The public pages of a site with nothing on it yet: the browser-testing
 * instance as it starts, whose seeded pieces have no photographs and so
 * are not public. Runs before every other browser test
 * (playwright.config.ts, project public-empty), so nothing has been put on
 * the site yet.
 */

const phone = {
    viewport: { width: 412, height: 839 },
    isMobile: true,
    hasTouch: true,
    deviceScaleFactor: 2.625,
};

async function overflow(page: Page): Promise<number> {
    return page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
}

for (const [size, use] of [
    ['desktop', {}],
    ['phone', phone],
] as const) {
    test.describe(size, () => {
        test.use(use);

        test.beforeEach(({ browserName }) => {
            test.skip(
                size === 'phone' && browserName === 'firefox',
                'Playwright cannot make Firefox a phone (no isMobile); WebKit and Chromium cover the phone',
            );
        });

        for (const theme of themes) {
            test(`the home page of an empty site in ${theme} is the hero and the footer`, async ({
                page,
            }) => {
                const problems = watchForProblems(page);

                await page.goto(themed('/', theme));
                await settle(page);

                await expect(page.locator('h1')).toHaveCount(1);
                await expect(
                    page.getByRole('link', { name: /Enter the gallery/i }),
                ).toBeVisible();
                // No section without content, and no empty-state wording.
                await expect(page.locator('main section')).toHaveCount(1);
                await expect(
                    page.locator('main img:not([src*="/themes/"])'),
                ).toHaveCount(0);
                await expect(page.getByRole('banner')).toHaveCount(1);
                await expect(page.getByRole('main')).toHaveCount(1);
                await expect(page.getByRole('contentinfo')).toHaveCount(1);
                expect(await overflow(page)).toBeLessThanOrEqual(0);
                expect(problems).toEqual([]);
            });
        }

        test('the gallery of an empty site says so, with no filters', async ({
            page,
        }) => {
            const problems = watchForProblems(page);

            await page.goto('/gallery');
            await settle(page);

            await expect(
                page.getByRole('heading', { level: 1, name: 'Gallery' }),
            ).toBeVisible();
            await expect(page.getByRole('status')).toHaveText(
                'There is nothing in the gallery yet.',
            );
            await expect(
                page.getByRole('group', { name: 'Filter the gallery' }),
            ).toHaveCount(0);
            await expect(
                page.getByRole('link', { name: 'More pieces' }),
            ).toHaveCount(0);
            expect(await overflow(page)).toBeLessThanOrEqual(0);
            expect(problems).toEqual([]);
        });
    });
}
