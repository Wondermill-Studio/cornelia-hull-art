import { expect, test } from '@playwright/test';
import { themed, themes } from './support';

/**
 * The hero painting is asked for once by a page that opens on it, and not
 * at all by a page that does not draw it (the design audit's AU-32).
 *
 * The first response does not preload it, on purpose. The run serves
 * compiled assets, as the host will, where a page is drawn by its
 * scripts: measured there on a slow connection, a preload brought the
 * painting about a second sooner and the page's first words about a
 * second later (docs/theming.md). If a preload is ever tried again, this
 * is where a second request for the painting would show.
 */

/** Pages that are there on a site with nothing on it yet. */
const pages = [
    '/',
    '/gallery',
    '/styleguide/home',
    '/styleguide',
    '/an-address-nothing-lives-at',
];

test('a page asks for the hero painting once, and only if it draws it', async ({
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
        const opensOnIt = (await stage.count()) > 0;
        const drawsItLater =
            (await page.locator('.scenery-stage--hero').count()) > 0;

        // Nothing in the first response asks for scenery ahead of the page.
        await expect(
            page.locator('link[rel="preload"][as="image"][href*="/themes/"]'),
            path,
        ).toHaveCount(0);

        if (opensOnIt) {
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

            expect(heroRequests, path).toHaveLength(1);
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
    });
}
