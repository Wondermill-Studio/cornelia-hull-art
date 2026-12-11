import { expect, test } from '@playwright/test';
import { themed, themes } from './support';

/**
 * The hero painting is asked for in the first response of the pages that
 * open on it (the design audit's AU-32; App\Site\HeroScenery): exactly
 * those pages, from the address the page itself draws it from, and once.
 *
 * The run serves compiled assets, as the host will, where the painting is
 * drawn by the page's scripts and not found in the first response.
 */

/** Pages that are there on a site with nothing on it yet. */
const pages = [
    '/',
    '/gallery',
    '/styleguide/home',
    '/styleguide',
    '/an-address-nothing-lives-at',
];

test('a page asks early for the hero painting exactly when it draws it', async ({
    page,
}) => {
    for (const path of pages) {
        const heroRequests: string[] = [];
        const listen = (request: { url(): string }) => {
            if (/\/themes\/[^/]+\/hero\.webp/.test(request.url())) {
                heroRequests.push(request.url());
            }
        };

        page.on('request', listen);
        await page.goto(path);

        // A page opens on the painting when it draws it at once
        // (`priority`), not as a sample further down (/styleguide).
        const stage = page.locator(
            '.scenery-stage--hero .scenery-stage__img[loading="eager"]',
        );
        const link = page.locator('link[rel="preload"][as="image"]');
        const drawsIt = (await stage.count()) > 0;
        const drawsItLater =
            (await page.locator('.scenery-stage--hero').count()) > 0;

        if (drawsIt) {
            // Wait until it is drawn, so that every request it causes has
            // been made.
            await expect
                .poll(() =>
                    stage
                        .first()
                        .evaluate(
                            (image: HTMLImageElement) =>
                                image.complete && image.naturalWidth > 0,
                        ),
                )
                .toBe(true);
        }

        await expect(link, path).toHaveCount(drawsIt ? 1 : 0);

        if (drawsIt) {
            const drawn = await stage
                .first()
                .evaluate((image: HTMLImageElement) => image.currentSrc);

            expect(await link.evaluate((el: HTMLLinkElement) => el.href)).toBe(
                drawn,
            );
            await expect(link).toHaveAttribute('fetchpriority', 'high');
            // One address, however many times the page draws from it.
            expect(new Set(heroRequests).size, path).toBe(1);
        } else if (!drawsItLater) {
            expect(heroRequests, path).toEqual([]);
        }

        page.off('request', listen);
    }
});

for (const theme of themes) {
    test(`${theme}: the painting asked for is this look's`, async ({
        page,
    }) => {
        const first = page.waitForRequest(/\/themes\/[^/]+\/hero\.webp/);

        await page.goto(themed('/', theme));

        expect(new URL((await first).url()).pathname).toBe(
            `/themes/${theme}/hero.webp`,
        );
        await expect(
            page.locator('link[rel="preload"][as="image"]'),
        ).toHaveAttribute('href', new RegExp(`/themes/${theme}/hero\\.webp$`));
    });
}

test('the painting is on its way before the page’s scripts have arrived', async ({
    page,
}) => {
    let heroAsked = 0;
    let lastScriptDone = 0;

    page.on('request', (request) => {
        if (/hero\.webp/.test(request.url()) && heroAsked === 0) {
            heroAsked = Date.now();
        }
    });
    page.on('requestfinished', (request) => {
        if (/\/build\/assets\/.*\.js/.test(request.url())) {
            lastScriptDone = Date.now();
        }
    });

    await page.goto('/');
    await expect(page.locator('.scenery-stage--hero')).toBeVisible();

    expect(heroAsked).toBeGreaterThan(0);
    expect(lastScriptDone).toBeGreaterThan(0);
    expect(heroAsked).toBeLessThanOrEqual(lastScriptDone);
});
