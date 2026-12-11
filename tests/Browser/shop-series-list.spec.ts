import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { makeSeries, open, openShop, titleFor } from './shop-support';

/**
 * The made-to-order list with the shop on (final refinement, package
 * B4a): how many columns the list has at each width (AU-44). Other tests
 * add series meanwhile, so counts are read from the page.
 */

test.beforeAll(async ({ request }) => {
    await openShop(request);
});

const cards = (page: Page) => page.locator('[data-test="series-card"]');

// AU-44. A series' tile carries a sentence and a price under its picture,
// so a phone shows one to a row; from a tablet they sit side by side.
test('made to order has one column on a phone, two on a tablet and three wider, and every name whole', async ({
    page,
    request,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'shop-desktop', 'sets its own width');
    test.setTimeout(180_000);

    // Three at least, one with a long name: fewer are laid out beside
    // the page's words (made-to-order.tsx), which is another layout.
    await makeSeries(
        request,
        titleFor(
            testInfo,
            'Hand-painted River Stones with Wildflowers and Small Birds',
        ),
    );
    await makeSeries(request, titleFor(testInfo, 'Second'));
    await makeSeries(request, titleFor(testInfo, 'Third'));

    for (const { width, columns } of [
        { width: 320, columns: 1 },
        { width: 360, columns: 1 },
        { width: 375, columns: 1 },
        { width: 390, columns: 1 },
        { width: 414, columns: 1 },
        { width: 768, columns: 2 },
        { width: 1366, columns: 3 },
    ]) {
        await page.setViewportSize({ width, height: 844 });
        await open(page, '/made-to-order');
        expect(await cards(page).count()).toBeGreaterThanOrEqual(3);

        const grid = await page.evaluate(() => {
            const tiles = Array.from(
                document.querySelectorAll<HTMLElement>(
                    '[data-test="series-card"]',
                ),
            );
            const titles = Array.from(
                document.querySelectorAll<HTMLElement>(
                    'main [data-tile-title]',
                ),
            );

            return {
                lefts: new Set(
                    tiles.map((tile) =>
                        Math.round(tile.getBoundingClientRect().left),
                    ),
                ).size,
                sizes: Array.from(
                    new Set(
                        titles.map((one) =>
                            Math.round(
                                parseFloat(getComputedStyle(one).fontSize),
                            ),
                        ),
                    ),
                ),
                cut: titles
                    .filter((one) => {
                        const style = getComputedStyle(one);

                        return (
                            one.scrollWidth > one.clientWidth + 1 ||
                            one.scrollHeight > one.clientHeight + 1 ||
                            style.textOverflow === 'ellipsis' ||
                            style.whiteSpace === 'nowrap' ||
                            style.webkitLineClamp !== 'none'
                        );
                    })
                    .map((one) => one.textContent),
                sideways:
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
                // What the picture's `sizes` says against what is drawn.
                pictures: Array.from(
                    document.querySelectorAll<HTMLImageElement>(
                        '[data-test="series-card"] img',
                    ),
                )
                    .filter((image) => image.complete && image.srcset !== '')
                    .map((image) => ({
                        said: image.naturalWidth,
                        drawn: image.getBoundingClientRect().width,
                    })),
            };
        });

        expect(grid.lefts, `${width} pixels`).toBe(columns);
        // The names keep their size here: the quieter step is for two
        // tiles sharing a phone's width, which this list never has.
        expect(grid.sizes).toEqual([19]);
        expect(grid.cut).toEqual([]);
        expect(grid.sideways).toBeLessThanOrEqual(0);

        // Only the pictures that fill their column can be compared: a
        // small file is drawn at its own width.
        const column = Math.max(...grid.pictures.map(({ drawn }) => drawn));
        const filling = grid.pictures.filter(({ drawn }) => drawn > column - 1);
        expect(filling.length).toBeGreaterThan(0);

        for (const { said, drawn } of filling) {
            expect(Math.abs(said - drawn)).toBeLessThanOrEqual(10);
        }
    }
});
