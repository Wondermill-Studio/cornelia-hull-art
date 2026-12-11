import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import {
    animals,
    makeSeries,
    open,
    openShop,
    titleFor,
    watchShop,
} from './shop-support';
import { settle } from './support';

/**
 * The made-to-order list with the shop on (final refinement, package
 * B4a): how a series that is asked for is told from one that is bought
 * (AU-36), how many columns the list has at each width (AU-44), and the
 * footer under a list of only a few series (AU-41). Other tests add
 * series meanwhile, so counts are read from the page.
 */

test.beforeAll(async ({ request }) => {
    await openShop(request);
});

const cards = (page: Page) => page.locator('[data-test="series-card"]');
const price = '[data-test="series-card-price"]';

test('a series that is asked for says so quietly beside its price, and one that is bought says nothing more', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(120_000);
    const problems = watchShop(page);
    const bought = await makeSeries(
        request,
        titleFor(testInfo, 'Bought Stones'),
        { price: 3000 },
    );
    const styled = await animals(request, titleFor(testInfo, 'Bought Animals'));
    const asked = await makeSeries(
        request,
        titleFor(testInfo, 'Asked Portraits'),
        { price: 12000, direct: false },
    );

    await open(page, '/made-to-order');
    const card = (title: string) => cards(page).filter({ hasText: title });

    // Bought directly: the price alone, as before.
    await expect(card(bought.title).locator(price)).toHaveText('$30');
    await expect(card(styled.title).locator(price)).toHaveText('From $85');

    // Asked for: where prices start, then the note, in the same line.
    const note = card(asked.title).locator(price);
    await expect(note).toHaveText('From $120 · by request');

    // Lower in key than the amount: the line's quiet colour and weight,
    // not the amount's; no badge, no second label anywhere in the tile.
    const key = await note.evaluate((line) => {
        const amount = line.querySelector('span');
        const own = getComputedStyle(line);
        const loud = amount ? getComputedStyle(amount) : own;

        return {
            sameColour: own.color === loud.color,
            weight: Number(own.fontWeight),
            amountWeight: Number(loud.fontWeight),
            amount: amount?.textContent,
        };
    });
    expect(key.amount).toBe('$120');
    expect(key.sameColour).toBe(false);
    expect(key.weight).toBeLessThan(key.amountWeight);
    await expect(card(asked.title).getByText(/request/i)).toHaveCount(1);
    await expect(card(bought.title).getByText(/request/i)).toHaveCount(0);
    await expect(card(styled.title).getByText(/request/i)).toHaveCount(0);

    // With no price given (she may leave it out for a series she quotes),
    // the note stands in the price's place. The fixture always gives a
    // price, so the list is answered here as the server answers for such
    // a series: the same card without `price`
    // (MadeToOrderTest::test_with_the_shop_off… checks the server's part).
    await page.route(/\/made-to-order$/, async (route) => {
        if (!route.request().headers()['x-inertia']) {
            return route.continue();
        }

        const response = await route.fetch();
        const body = await response.json();

        for (const one of body.props.series) {
            if (one.title === asked.title) {
                delete one.price;
            }
        }

        await route.fulfill({ response, json: body });
    });
    await open(page, `/made-to-order/${bought.slug}`);
    await page
        .getByRole('navigation', { name: 'Footer' })
        .getByRole('link', { name: 'Made to order' })
        .click();
    await expect(card(asked.title).locator(price)).toHaveText(
        'Price by request',
    );
    await expect(card(bought.title).locator(price)).toHaveText('$30');
    await settle(page);

    expect(problems).toEqual([]);
});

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

// AU-41. A list of no more than a row of series is a sparse exhibition:
// the footer under it is its links, the theme dot and the copyright line,
// without the painting that would sit straight under the scenery at the
// page's head.
test('a list of one row of series has the plain footer, and a longer one the painting', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(120_000);
    await makeSeries(request, titleFor(testInfo, 'Footed'));
    await open(page, '/made-to-order');

    // A row of this list or less: one series on a phone, two on a tablet,
    // three on a wider screen (made-to-order.tsx).
    const count = await cards(page).count();
    const wide = page.viewportSize()?.width ?? 0;
    const here = wide < 640 ? 'phone' : wide < 1024 ? 'tablet' : 'desktop';
    const rows = { phone: 1, tablet: 2, desktop: 3 };
    const expected =
        (['phone', 'tablet', 'desktop'] as const)
            .filter((one) => count <= rows[one])
            .join(' ') || null;
    const plain = count <= rows[here];
    const footer = page.locator('footer[data-scenery]');

    expect(
        await page.evaluate(
            () =>
                document
                    .querySelector('[data-exhibition-sparse]')
                    ?.getAttribute('data-exhibition-sparse') ?? null,
        ),
    ).toBe(expected);
    expect(
        await page.evaluate(
            () => document.querySelector('[data-exhibition-changed]') !== null,
        ),
    ).toBe(false);
    await expect(footer.locator('.scenery-stage')).toHaveCSS(
        'opacity',
        plain ? '0' : '1',
    );

    const height = (await footer.boundingBox())?.height ?? 0;

    if (plain) {
        expect(height).toBeLessThan(220);
    } else {
        expect(height).toBeGreaterThanOrEqual(300);
    }

    // What the footer is for is there either way.
    await expect(
        footer
            .getByRole('navigation', { name: 'Footer' })
            .getByRole('link', { name: 'Made to order' }),
    ).toBeVisible();
    await expect(footer.getByRole('button', { name: /theme/i })).toBeVisible();
    await expect(footer.getByText(/^©/)).toBeVisible();
});
