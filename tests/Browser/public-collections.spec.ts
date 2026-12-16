import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { settle, watchForProblems } from './support';

/**
 * The home page with any number of collections, and the links of "Turn it
 * over" to the very photograph (D-305).
 *
 * How many collections there are is one thing for the whole site, which
 * other tests use meanwhile, so the number is changed on its way to this
 * page alone: the visit from the gallery to the home page answers with the
 * site's own collections, repeated or left out. (Without ?theme=, which
 * makes that a whole new page.)
 */

const SECTION = 'section[aria-labelledby="collections-title"]';

type Props = {
    collections: { name: string; href: string; count: number }[];
};

/** Opens the home page from the gallery, with this many collections. */
async function homeWith(page: Page, count: number): Promise<void> {
    await page.route(
        (url) => url.pathname === '/',
        async (route) => {
            if (!route.request().headers()['x-inertia']) {
                await route.continue();

                return;
            }

            const response = await route.fetch();
            const body = (await response.json()) as { props: Props };
            const own = body.props.collections;
            body.props.collections = Array.from({ length: count }, (_, at) => ({
                ...own[at % own.length],
                name: `${own[at % own.length].name} ${at + 1}`,
                href: `/gallery?collection=c${at + 1}`,
            }));
            await route.fulfill({ response, json: body });
        },
    );
    await page.goto('/gallery');
    await page
        .getByRole('banner')
        .getByRole('link', { name: /Cornelia Hull/ })
        .first()
        .click();
    await expect(page).toHaveURL(/\/(\?.*)?$/);
    await settle(page);
}

type Box = { x: number; y: number; width: number; height: number };

/** The cards by rows, as they lie on the page. */
async function rowsOf(page: Page): Promise<Box[][]> {
    const boxes = await page.evaluate(
        (selector) =>
            Array.from(
                document.querySelectorAll(`${selector} li > *`),
                (card) => {
                    const { x, y, width, height } =
                        card.getBoundingClientRect();

                    return { x, y: y + window.scrollY, width, height };
                },
            ),
        SECTION,
    );
    const rows: Box[][] = [];

    for (const box of boxes) {
        const row = rows.at(-1);

        if (row && Math.abs(row[0].y - box.y) < 4) {
            row.push(box);
        } else {
            rows.push([box]);
        }
    }

    return rows;
}

/** How many cards lie in each row, for each number and window. */
const expected: Record<
    number,
    Record<'desktop' | 'tablet' | 'mobile', number[]>
> = {
    1: { desktop: [1], tablet: [1], mobile: [1] },
    2: { desktop: [2], tablet: [2], mobile: [1, 1] },
    3: { desktop: [3], tablet: [3], mobile: [1, 1, 1] },
    4: { desktop: [4], tablet: [2, 2], mobile: [2, 2] },
    5: { desktop: [3, 2], tablet: [3, 2], mobile: [2, 2, 1] },
    6: { desktop: [3, 3], tablet: [3, 3], mobile: [2, 2, 2] },
    7: { desktop: [4, 3], tablet: [3, 3, 1], mobile: [2, 2, 2, 1] },
    8: { desktop: [4, 4], tablet: [3, 3, 2], mobile: [2, 2, 2, 2] },
};

for (const [count, rows] of Object.entries(expected)) {
    test(`${count} collection${count === '1' ? '' : 's'} on the home page lie in centred rows`, async ({
        page,
    }, testInfo) => {
        const problems = watchForProblems(page);
        await homeWith(page, Number(count));

        const found = await rowsOf(page);
        const window = testInfo.project.name.replace('public-', '');
        expect(found.map((row) => row.length)).toEqual(
            rows[window as 'desktop' | 'tablet' | 'mobile'],
        );

        const middle = await page.evaluate(
            () => document.documentElement.clientWidth / 2,
        );
        const all = found.flat();

        for (const row of found) {
            const last = row[row.length - 1];
            // Each row about the middle of the page, full or not.
            expect(
                Math.abs((row[0].x + last.x + last.width) / 2 - middle),
            ).toBeLessThan(2);
        }

        for (const box of all) {
            // One size for all, never more than the established 300 pixels.
            expect(box.width).toBeLessThanOrEqual(300.5);
            expect(Math.abs(box.width - all[0].width)).toBeLessThan(1);
            expect(box.x).toBeGreaterThanOrEqual(0);
        }

        // Nothing is wider than the window.
        expect(
            await page.evaluate(
                () =>
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            ),
        ).toBeLessThanOrEqual(0);

        // The file asked for suits the place it is drawn in.
        for (const image of await page.locator(`${SECTION} li img`).all()) {
            await image.scrollIntoViewIfNeeded();
            await expect
                .poll(() =>
                    image.evaluate(
                        (element: HTMLImageElement) => element.naturalWidth,
                    ),
                )
                .toBeGreaterThan(0);
            const { said, place } = await image.evaluate(
                (element: HTMLImageElement) => ({
                    said: element.naturalWidth,
                    place:
                        (element
                            .closest('a')
                            ?.querySelector('svg')
                            ?.getBoundingClientRect().width ?? 0) * 0.66,
                }),
            );
            expect(said).toBeLessThanOrEqual(place + 10);
        }

        expect(problems).toEqual([]);
    });
}

test('with no collection on the home page its part is left out whole', async ({
    page,
}) => {
    await homeWith(page, 0);

    await expect(page.locator(SECTION)).toHaveCount(0);
    await expect(
        page.getByRole('heading', { name: 'Find your way in' }),
    ).toHaveCount(0);
    await expect(
        page.getByRole('heading', { level: 2, name: 'Turn it over' }),
    ).toBeVisible();
});

/** The folder of a photograph's public files, which names the photograph. */
const folder = (source: string) => source.split('/').at(-2);

test('each photo of Turn it over opens the piece at that photo, also after a reload', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    for (const side of ['front', 'reverse'] as const) {
        await page.goto('/');
        await settle(page);
        const section = page.locator('section[aria-labelledby="turn-title"]');
        await section.scrollIntoViewIfNeeded();
        const pill = section.getByRole('radio', {
            name: new RegExp(`^${side}$`, 'i'),
        });

        // One at a time where there is no room for both.
        if (await pill.isVisible()) {
            await pill.click();
        }

        const link = section.getByRole('link', {
            name: new RegExp(`^See the ${side} of `),
        });
        const wanted = folder(
            (await link.locator('img').first().getAttribute('src')) ?? '',
        );
        expect(wanted).toBeTruthy();

        // By the keyboard once, by the pointer once.
        if (side === 'front') {
            await link.focus();
            await page.keyboard.press('Enter');
        } else {
            await link.click();
        }

        await expect(page).toHaveURL(/\/artwork\/[^?]+\?photo=[0-9a-f]{12}$/);

        const shows = async () => {
            const picture = page
                .locator('[data-viewer-frame] [data-photo-view] img')
                .first();
            await expect(picture).toBeVisible();
            await expect
                .poll(async () =>
                    folder((await picture.getAttribute('src')) ?? ''),
                )
                .toBe(wanted);
        };
        await shows();
        const chosen = page
            .getByRole('radiogroup', { name: 'Views of this piece' })
            .getByRole('radio', { checked: true });
        const place = (await chosen.textContent())?.trim();
        expect(place).toMatch(/^View \d/);

        await page.reload();
        await settle(page);
        await shows();
        await expect(chosen).toContainText(place ?? '');

        // The other views are still there to be chosen, the first included.
        const views = page
            .getByRole('radiogroup', { name: 'Views of this piece' })
            .getByRole('radio');
        for (const at of [0, 1]) {
            await views.nth(at).click();
            await expect(views.nth(at)).toBeChecked();
        }

        await page.goBack();
        await expect(page).toHaveURL(/\/(\?.*)?$/);
    }

    expect(problems).toEqual([]);
});

test('a link to a photo that is not there opens the piece as any link does', async ({
    page,
}) => {
    await page.goto('/');
    const href = await page
        .locator('section[aria-labelledby="turn-title"]')
        .getByRole('link', { name: /^See the front of / })
        .getAttribute('href');
    const piece = (href ?? '').split('?')[0];

    for (const query of ['', '?photo=000000000000', '?photo=']) {
        await page.goto(piece + query);
        await expect(
            page
                .getByRole('radiogroup', { name: 'Views of this piece' })
                .getByRole('radio')
                .first(),
        ).toBeChecked();
    }
});
