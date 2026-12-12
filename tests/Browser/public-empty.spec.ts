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

        for (const theme of ['morning-mist', 'blue-hour'] as const) {
            test(`made to order on an empty site in ${theme} says that nothing is being made, with a way on and no link to itself`, async ({
                page,
            }) => {
                // The page is opened in a look of its own (`?theme=`); the
                // link out of it then changes the look, which the site
                // answers with a whole new page (409, then the page).
                const problems = watchForProblems(page, {
                    expected: [{ status: 409, path: '/gallery' }],
                });

                // Made to order is offered (the setting is on until she
                // turns it off) and no series is on the site: the page is
                // for someone who kept its address (D-234).
                const response = await page.goto(
                    themed('/made-to-order', theme),
                );
                await settle(page);
                expect(response?.status()).toBe(200);

                await expect(
                    page.getByRole('heading', {
                        level: 1,
                        name: 'Made to order',
                    }),
                ).toBeVisible();
                await expect(
                    page.locator('[data-test="made-to-order-intro"]'),
                ).toBeVisible();

                const empty = page.locator('[data-test="exhibition-empty"]');
                await expect(empty.getByRole('status')).toHaveText(
                    'Nothing is being made to order just now.',
                );
                // One sentence and where to go: no picture, no sign, no grid.
                await expect(empty.locator('img, svg')).toHaveCount(0);
                await expect(
                    page.locator('[data-test="series-card"]'),
                ).toHaveCount(0);
                await expect(
                    page.getByLabel('Made-to-order series'),
                ).toHaveCount(0);
                const gallery = empty.getByRole('link', {
                    name: 'Go to the gallery',
                });
                await expect(gallery).toBeVisible();
                await expect(gallery).toHaveAttribute('href', '/gallery');
                expect(
                    await empty.getByRole('link').count(),
                ).toBeLessThanOrEqual(2);

                // Neither the menu nor the footer leads here, and it asks
                // not to be listed.
                await expect(
                    page.locator('a[href="/made-to-order"]'),
                ).toHaveCount(0);
                await expect(
                    page.locator('head meta[name="robots"]'),
                ).toHaveAttribute('content', /noindex/);
                await expect(
                    page.locator('head link[rel="canonical"]'),
                ).toHaveCount(0);

                // Nothing is shown, so the footer puts its painting away
                // at every width and keeps its links (ExhibitionPage).
                await expect(
                    page.locator('[data-exhibition-sparse]'),
                ).toHaveAttribute(
                    'data-exhibition-sparse',
                    'phone tablet desktop',
                );
                const footer = page.locator('footer[data-scenery]');
                await expect(footer.locator('.scenery-stage')).toHaveCSS(
                    'opacity',
                    '0',
                );
                await expect(
                    footer
                        .getByRole('navigation', { name: 'Footer' })
                        .getByRole('link')
                        .first(),
                ).toBeVisible();

                // The way on works.
                await gallery.click();
                await expect(page).toHaveURL(/\/gallery/);
                await expect(
                    page.getByRole('heading', { level: 1, name: 'Gallery' }),
                ).toBeVisible();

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
            // Said as an exhibition with nothing in it says it: one
            // sentence in place of the status line and the grid.
            await expect(
                page
                    .locator('[data-test="exhibition-empty"]')
                    .getByRole('status'),
            ).toHaveText('There is nothing in the gallery yet.');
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
