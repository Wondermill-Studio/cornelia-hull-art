import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { pressMorePieces, whole } from './public-support';
import {
    findCroppedArtwork,
    loadEverything,
    settle,
    themed,
    watchForProblems,
} from './support';

/**
 * The gallery with the sample pieces (public.setup.ts): filters as icon
 * buttons that open menus of links, worked by keyboard and by pointer; batches that load as she scrolls and by "More
 * pieces"; whole pictures. Other tests add pieces meanwhile, so counts are
 * read from the page rather than fixed.
 */

/** The number in the status line, "41 pieces · 24 shown". */
async function total(status: Locator): Promise<number> {
    const text = (await status.textContent()) ?? '';
    return Number(/(\d+) pieces?/.exec(text)?.[1] ?? NaN);
}

test('the filters are menus of links, worked by keyboard, and say what is shown', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/gallery');
    await settle(page);

    // Three compact buttons beside the title, each opening a menu of links.
    const filters = page.getByRole('group', { name: 'Filter the gallery' });
    const collection = filters.getByRole('button', { name: /^Collection/ });
    const subject = filters.getByRole('button', { name: /^Subject/ });
    const status = page.getByRole('status');
    const clear = page.getByRole('link', { name: 'Clear filters' });

    await expect(collection).toHaveAccessibleName('Collection: All');
    await expect(subject).toHaveAccessibleName('Subject: All');
    // The shop is off: nothing can be bought, so no purchasing filter.
    await expect(filters.getByRole('button')).toHaveCount(2);
    await expect(clear).toHaveCount(0);
    // To a hundredth of a pixel: Firefox reports 44 as 43.99998.
    for (const button of [collection, subject]) {
        const box = await button.boundingBox();
        expect(
            Math.round((box?.width ?? 0) * 100) / 100,
        ).toBeGreaterThanOrEqual(44);
        expect(
            Math.round((box?.height ?? 0) * 100) / 100,
        ).toBeGreaterThanOrEqual(44);
    }
    const everything = await total(status);
    expect(everything).toBeGreaterThan(24);

    // The pointer resting on a button says what it filters and what is chosen.
    await collection.hover();
    await expect(page.getByRole('tooltip')).toHaveText('Collection: All');
    await page.mouse.move(0, 0);

    // Keyboard: open the menu, go down to "Stones" and follow it.
    await collection.focus();
    await page.keyboard.press('Enter');
    const menu = page.getByRole('menu');
    await expect(menu).toBeVisible();
    await expect(collection).toHaveAttribute('aria-expanded', 'true');
    await expect(
        menu.getByRole('menuitemradio', { name: /^All/ }),
    ).toBeChecked();
    const stones = menu.getByRole('menuitemradio', { name: /^Stones/ });
    await expect(stones).toHaveAttribute('href', '/gallery?collection=stones');
    await page.keyboard.press('ArrowDown');
    await expect(stones).toBeFocused();
    await page.keyboard.press('Enter');

    await expect(page).toHaveURL(/\/gallery\?collection=stones$/);
    await expect(menu).toHaveCount(0);
    await expect(status).toContainText('Stones');
    // The filter that is on is marked, and shows its choice in words.
    await expect(collection).toHaveAccessibleName('Collection: Stones');
    await expect(collection).toHaveAttribute('data-active', 'true');
    await expect(collection).toContainText('Stones');
    await expect(subject).not.toHaveAttribute('data-active');
    await expect(clear).toHaveAttribute('href', '/gallery');
    await expect(page).toHaveTitle('Stones · Gallery · Cornelia Hull');
    expect(await total(status)).toBeLessThan(everything);

    // Escape closes a menu and changes nothing.
    await subject.focus();
    await page.keyboard.press('Enter');
    await expect(menu).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(menu).toHaveCount(0);
    await expect(subject).toBeFocused();
    await expect(page).toHaveURL(/\/gallery\?collection=stones$/);

    // The subject by pointer; the collection stays chosen.
    await subject.click();
    await menu.getByRole('menuitemradio', { name: /^Wildlife/ }).click();

    await expect(page).toHaveURL(
        /\/gallery\?collection=stones&subject=wildlife$/,
    );
    await expect(status).toContainText('Stones, Wildlife');
    await expect(subject).toHaveAccessibleName('Subject: Wildlife');
    await expect(collection).toHaveAccessibleName('Collection: Stones');
    const cards = page.locator('main a[href^="/artwork/"]');
    await expect(cards.filter({ hasText: 'Heron at First Light' })).toHaveCount(
        1,
    );
    await expect(
        cards.filter({ hasText: 'Moose in the Morning Fog' }),
    ).toHaveCount(0);

    expect(problems).toEqual([]);

    // The filtered address works on its own, as a shared link would.
    // (Loading it cuts short the pictures still arriving, which is not a
    // fault: the problems were checked above.)
    await page.goto('/gallery?collection=stones&subject=wildlife');
    await expect(status).toContainText('Stones, Wildlife');
    await expect(collection).toHaveAccessibleName('Collection: Stones');

    // "Clear filters" takes them all off.
    await settle(page);
    await clear.click();
    await expect(page).toHaveURL(/\/gallery$/);
    await expect(collection).toHaveAccessibleName('Collection: All');
    await expect(clear).toHaveCount(0);
});

test('more pieces load near the end of the page, and by "More pieces"', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/gallery');
    await settle(page);

    const cards = page.locator('main a[href^="/artwork/"]');
    const more = page.getByRole('link', { name: 'More pieces' });
    await expect(cards).toHaveCount(24);
    await expect(more).toHaveAttribute('href', '/gallery?page=2');

    // Scrolling near the end brings the next batch, without leaving the
    // address or moving what is already there.
    const firstBox = await cards.first().boundingBox();
    await more.scrollIntoViewIfNeeded();
    // (Not exactly 48: a piece another test puts on the site meanwhile
    // moves the pages along by one, and is shown once.)
    await expect.poll(() => cards.count()).toBeGreaterThan(40);
    await expect(page).toHaveURL(/\/gallery$/);
    await expect(page.getByRole('status')).toContainText(/\d+ shown/);
    await page.evaluate(() => window.scrollTo(0, 0));
    expect(await cards.first().boundingBox()).toEqual(firstBox);

    // By keyboard: "More pieces" loads the next batch and goes on from its
    // first piece.
    const before = await cards.count();
    if (await more.count()) {
        // Focusing the link scrolls it into view, which starts the next
        // batch by itself. Hold that answer until Enter has been pressed:
        // otherwise, now and then, the batch is there before the key is,
        // and there is no link left to press (seen once in 15 runs).
        let release = () => {};
        const held = new Promise<void>((resolve) => {
            release = resolve;
        });
        await page.route(/\/gallery\?page=\d+$/, async (route) => {
            await held;
            await route.continue();
        });
        await more.focus();
        await page.keyboard.press('Enter');
        release();
        await expect(cards).not.toHaveCount(before);
        await expect(cards.nth(before)).toBeFocused();
    }

    // Each piece once.
    const hrefs = await cards.evaluateAll((links) =>
        links.map((link) => link.getAttribute('href')),
    );
    expect(new Set(hrefs).size).toBe(hrefs.length);

    expect(problems).toEqual([]);
});

// The next batch is asked for a window and a half ahead, not a fixed 600
// pixels: in a tall window the footer used to come into view and be pushed
// out again at every batch (AU-35). One batch only, and no sooner in a
// short window than before.
test('the next batch is asked for sooner in a tall window, and only once', async ({
    page,
}) => {
    const asked: string[] = [];
    page.on('request', (request) => {
        const address = new URL(request.url());

        if (
            address.pathname === '/gallery' &&
            address.searchParams.has('page')
        ) {
            asked.push(address.search);
        }
    });

    /** Scrolls until "More pieces" is this far below the foot of the window. */
    const leaveBelow = (distance: number) =>
        page.evaluate((distance) => {
            const link = Array.from(document.querySelectorAll('main a')).find(
                (one) => one.textContent?.trim() === 'More pieces',
            );

            if (!link) {
                throw new Error('No "More pieces" link.');
            }

            const top = link.getBoundingClientRect().top + window.scrollY;
            window.scrollTo(
                0,
                Math.max(0, top - window.innerHeight - distance),
            );
        }, distance);

    const cards = page.locator('main a[href^="/artwork/"]');

    // A short window: a window and a half is 750 pixels. A link 1,100
    // below the window is left alone; one 700 below is not.
    await page.setViewportSize({ width: 1366, height: 500 });
    await page.goto('/gallery');
    await settle(page);
    await expect(cards).toHaveCount(24);
    await leaveBelow(1100);
    await page.waitForTimeout(600);
    expect(asked).toEqual([]);
    await leaveBelow(700);
    await expect.poll(() => cards.count()).toBeGreaterThan(40);
    expect(asked).toEqual(['?page=2']);

    // A tall window: 1,500 pixels ahead is within its reach (it was not
    // within 600), and the batch that arrives does not call for another.
    asked.length = 0;
    await page.setViewportSize({ width: 1366, height: 1200 });
    await page.goto('/gallery');
    await settle(page);
    await expect(cards.first()).toBeVisible();
    await leaveBelow(1500);
    await expect.poll(() => cards.count()).toBeGreaterThan(40);
    await page.waitForTimeout(600);
    expect(asked).toEqual(['?page=2']);
});

test('a batch that does not come is asked for once, said beside "More pieces", and tried again when she chooses', async ({
    page,
}) => {
    let failing = true;
    let asked = 0;

    await page.route(/\/gallery\?page=2$/, async (route) => {
        if (failing) {
            asked += 1;
            await route.fulfill({
                status: 500,
                contentType: 'text/html',
                body: '<!DOCTYPE html><title>Server Error</title>',
            });

            return;
        }

        await route.continue();
    });

    await page.goto('/gallery');
    await settle(page);
    await expect(page.locator('main a[href^="/artwork/"]')).toHaveCount(24);

    const more = page.getByRole('link', { name: 'More pieces' });
    await more.scrollIntoViewIfNeeded();

    // Asked for once, with the link still in view. (Before, it was asked
    // for again every time the last answer came back: without end.)
    await expect.poll(() => asked).toBe(1);
    await page.waitForTimeout(3_000);
    await expect(more).toBeInViewport();
    expect(asked).toBe(1);

    const failed = page.locator('[data-test="gallery-more-failed"]');
    await expect(failed).toBeVisible();
    await expect(failed).toHaveText(
        'The next pieces could not be loaded. Choose “More pieces” to try again.',
    );
    await expect(failed).toHaveAttribute('role', 'alert');
    // Said here, not by the notice for a page she asked for; and the
    // pieces already shown are untouched.
    await expect(page.locator('[data-test="visit-problem"]')).toHaveCount(0);
    await expect(page.locator('dialog, body > iframe')).toHaveCount(0);
    await expect(page.locator('main a[href^="/artwork/"]')).toHaveCount(24);
    await expect(more).toHaveAttribute('href', '/gallery?page=2');

    // Chosen again while it still fails: once more, and no more.
    await more.click();
    await expect.poll(() => asked).toBe(2);
    await expect(
        page.locator('[data-test="gallery-more-failed"]'),
    ).toBeVisible();
    await page.waitForTimeout(1_500);
    expect(asked).toBe(2);

    // And when it works, the pieces arrive and the words go.
    failing = false;
    await more.click();
    await expect
        .poll(() => page.locator('main a[href^="/artwork/"]').count())
        .toBeGreaterThan(40);
    await expect(page.locator('[data-test="gallery-more-failed"]')).toHaveCount(
        0,
    );
});

test('a choice nothing matches offers no "Earlier pieces"', async ({
    page,
}) => {
    // The sample pieces leave no pair of choices without a piece, so
    // the page is given none: as when the last matching piece has
    // gone and someone follows a kept address.
    await page.route(
        (url) => url.pathname === '/gallery',
        async (route) => {
            if (route.request().resourceType() !== 'document') {
                await route.continue();

                return;
            }

            const response = await route.fetch();
            const html = await response.text();
            const emptied = html.replace(
                /(<script[^>]*data-page[^>]*>)([\s\S]*?)(<\/script>)/,
                (_whole, open: string, data: string, close: string) => {
                    const held = JSON.parse(data);
                    held.props.pieces = [];
                    held.props.pagination = {
                        ...held.props.pagination,
                        total: 0,
                        nextHref: null,
                        previousHref: null,
                    };

                    return (
                        open +
                        JSON.stringify(held).replace(/</g, '\\u003c') +
                        close
                    );
                },
            );
            expect(emptied).not.toBe(html);
            await route.fulfill({ response, body: emptied });
        },
    );

    await page.goto('/gallery?collection=stones&subject=wildlife');
    await settle(page);

    await expect(page.getByText('No pieces match this choice.')).toBeVisible();
    await expect(
        page.getByRole('link', { name: 'Clear filters' }),
    ).toBeVisible();
    await expect(
        page.getByRole('link', { name: /Earlier pieces/ }),
    ).toHaveCount(0);
});

test('a later page is an address of its own, with a way back', async ({
    page,
}) => {
    await page.goto('/gallery?page=2');

    await expect(
        page.getByRole('link', { name: /Earlier pieces/ }),
    ).toHaveAttribute('href', '/gallery');
    await expect(
        page
            .getByRole('region', { name: /Pieces 25 to/ })
            .or(page.locator('[aria-label^="Pieces 25 to"]')),
    ).toHaveCount(1);
});

test('every picture in the gallery is whole and the page fits', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto(themed('/gallery', 'blue-hour'));
    await settle(page);
    await loadEverything(page);

    const artwork = await findCroppedArtwork(page, 'main img');
    expect(artwork.count).toBeGreaterThanOrEqual(20);
    expect(artwork.found).toEqual([]);

    // The tiny sample is never drawn larger than its 240 pixels.
    const tiny = page.getByRole('img', { name: /Tiny Ladybird/ });
    if (await tiny.count()) {
        expect((await tiny.boundingBox())?.width ?? 0).toBeLessThanOrEqual(
            240.5,
        );
    }

    await expect(page.locator('h1')).toHaveCount(1);
    const overflow = await page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
    expect(overflow).toBeLessThanOrEqual(0);
    expect(problems).toEqual([]);
});

test('every picture is waited for when a batch of pieces lands late', async ({
    page,
}) => {
    // Of loadEverything (support.ts), which most tests of pictures lean on.
    // The order of events of a failure seen on 8 December 2026: the third
    // batch arrives after the scrolling is over, while pictures of the
    // second are still on their way. Without the delays this order is rare.
    await page.route(/\/gallery\?.*page=3/, async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 600));
        await route.continue();
    });
    await page.route(/\/storage\/photos\//, async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 1200));
        await route.continue();
    });
    await page.goto('/gallery');
    await settle(page);
    await loadEverything(page);

    const pictures = await page.evaluate(() =>
        Array.from(
            document.querySelectorAll<HTMLImageElement>(
                'main ul[aria-label^="Pieces"] img',
            ),
            (image) => image.complete && image.naturalWidth > 0,
        ),
    );
    // All three batches: the late one was not left behind.
    expect(pictures.length).toBeGreaterThan(2 * 24);
    expect(pictures).not.toContain(false);
    expect(await page.evaluate(() => window.scrollY)).toBe(0);
});

test('the grid tells the browser the width its pictures are really drawn at', async ({
    page,
}) => {
    // The browser picks which file to fetch from `sizes`, before layout.
    // Measured with the whole collection on 7 December 2026: `sizes` said
    // half the window on a phone, where a picture is about a third of it,
    // and a phone fetched files of 1200 pixels for a place of 383: seven
    // times the bytes. On a very wide screen it said too little, and a
    // small file was stretched.
    await page.goto('/gallery');
    await settle(page);
    await loadEverything(page);

    const pictures = await page.evaluate(() =>
        Array.from(
            document.querySelectorAll<HTMLImageElement>(
                'main ul[aria-label^="Pieces"] img',
            ),
            (image) => ({
                drawn: image.getBoundingClientRect().width,
                // Of a file chosen by its width, this is the width `sizes`
                // gave for the place, in CSS pixels.
                said: image.naturalWidth,
            }),
        ),
    );
    expect(pictures.length).toBeGreaterThanOrEqual(20);

    // A piece smaller than its place is drawn at its own width (never
    // enlarged), so only the pictures that fill their column can be
    // compared: those as wide as the widest.
    const column = Math.max(...pictures.map(({ drawn }) => drawn));
    const filling = pictures.filter(({ drawn }) => drawn > column - 1);
    expect(filling.length).toBeGreaterThanOrEqual(10);

    for (const { drawn, said } of filling) {
        // A scrollbar that takes room is in 100vw but not in the page:
        // at most its width shared between the columns.
        expect(Math.abs(said - drawn)).toBeLessThanOrEqual(10);
    }
});

// A window wider than the panel (88rem, reached at 1552 pixels): the place
// stops growing there, and `sizes` has to say so. On 10 December 2026 a
// 1920-pixel window fetched the 1,200-pixel file for a place of 386 (AU-33).
// On a dense screen the file is still at least as wide as the place in
// the screen's own pixels, or the widest there is.
for (const { width, height, dpr } of [
    { width: 1920, height: 1080, dpr: 1 },
    { width: 2560, height: 1440, dpr: 1 },
    { width: 1920, height: 1080, dpr: 2 },
    { width: 390, height: 844, dpr: 3 },
]) {
    test(`the grid's pictures are sized for their place in a ${width}-pixel window at ${dpr}x`, async ({
        browser,
    }) => {
        const context = await browser.newContext({
            viewport: { width, height },
            deviceScaleFactor: dpr,
        });
        const page = await context.newPage();

        try {
            await page.goto('/gallery');
            await settle(page);
            await expect
                .poll(() =>
                    page.evaluate(() =>
                        Array.from(
                            document.querySelectorAll<HTMLImageElement>(
                                'main ul[aria-label^="Pieces"] img',
                            ),
                        )
                            .slice(0, 6)
                            .every(
                                (image) =>
                                    image.complete && image.naturalWidth > 0,
                            ),
                    ),
                )
                .toBe(true);

            const pictures = await page.evaluate(() =>
                Array.from(
                    document.querySelectorAll<HTMLImageElement>(
                        'main ul[aria-label^="Pieces"] img',
                    ),
                )
                    .filter((image) => image.complete && image.naturalWidth > 0)
                    .map((image) => {
                        const files = (image.getAttribute('srcset') ?? '')
                            .split(',')
                            .map((entry) => entry.trim().split(/\s+/))
                            .map(([address, wide]) => ({
                                address: new URL(address, location.href).href,
                                wide: Number.parseInt(wide, 10),
                            }));

                        return {
                            drawn: image.getBoundingClientRect().width,
                            said: image.naturalWidth,
                            chosen:
                                files.find(
                                    ({ address }) =>
                                        address === image.currentSrc,
                                )?.wide ?? 0,
                            widest: Math.max(...files.map(({ wide }) => wide)),
                            narrower: files
                                .map(({ wide }) => wide)
                                .filter((wide) => wide > 0),
                        };
                    }),
            );
            expect(pictures.length).toBeGreaterThanOrEqual(6);

            const column = Math.max(...pictures.map(({ drawn }) => drawn));
            const filling = pictures.filter(({ drawn }) => drawn > column - 1);
            expect(filling.length).toBeGreaterThanOrEqual(3);

            for (const { drawn, said, chosen, widest, narrower } of filling) {
                expect(Math.abs(said - drawn)).toBeLessThanOrEqual(10);
                // Sharp: as many pixels as the place has on this screen,
                // unless no file is that wide.
                expect(chosen).toBeGreaterThanOrEqual(
                    Math.min(Math.floor(drawn * dpr) - 10 * dpr, widest),
                );
                // And not wastefully large: no narrower file would also
                // have been enough.
                const enough = narrower
                    .filter((wide) => wide >= (drawn + 10) * dpr)
                    .sort((a, b) => a - b)[0];
                expect(chosen).toBeLessThanOrEqual(enough ?? widest);
            }
        } finally {
            await context.close();
        }
    });
}

test('the grid has no hole where one batch of pieces meets the next', async ({
    page,
}) => {
    await page.goto('/gallery');
    await settle(page);

    const cards = page.locator('main a[href^="/artwork/"]');
    await expect(cards).toHaveCount(24);
    await pressMorePieces(page);
    await expect.poll(() => cards.count()).toBeGreaterThan(40);
    await expect(
        page.locator('main ul[aria-label^="Pieces 1 to"]'),
    ).toHaveCount(1);

    // In every column each piece sits one gap below the piece above it,
    // and no column stops short of the others by more than its last
    // piece could fill.
    const columns = await page.evaluate(() => {
        const items = Array.from(
            document.querySelectorAll<HTMLElement>(
                'main ul[aria-label^="Pieces"] > li',
            ),
            (item) => item.getBoundingClientRect(),
        );
        const lefts = [...new Set(items.map((box) => Math.round(box.left)))];

        return lefts.map((left) => {
            const column = items
                .filter((box) => Math.round(box.left) === left)
                .sort((a, b) => a.top - b.top);

            return {
                gaps: column
                    .slice(1)
                    .map((box, index) =>
                        Math.round(box.top - column[index].bottom),
                    ),
                bottom: column[column.length - 1].bottom,
                tallest: Math.max(...column.map((box) => box.height)),
            };
        });
    });

    expect(columns.length).toBeGreaterThan(1);
    const gap = columns[0].gaps[0];
    expect(gap).toBeGreaterThan(0);
    for (const column of columns) {
        // (Heights are whole pixels to the layout, so within one.)
        for (const between of column.gaps) {
            expect(Math.abs(between - gap)).toBeLessThanOrEqual(1);
        }
    }
    const lowest = Math.max(...columns.map((column) => column.bottom));
    const tallest = Math.max(...columns.map((column) => column.tallest));
    for (const column of columns) {
        expect(lowest - column.bottom).toBeLessThanOrEqual(tallest + gap);
    }
});

/*
 * What follows is about behaviour, or sets its own width: on the desktop
 * project only.
 */
test.describe('her place in the gallery', () => {
    test.beforeEach(async ({ page: _page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'public-desktop',
            'behaviour, not layout',
        );
    });

    test('Back from a piece restores the batches that were loaded and her place', async ({
        page,
    }) => {
        await page.goto('/gallery');
        await settle(page);

        const cards = page.locator('main a[href^="/artwork/"]');
        await expect(cards).toHaveCount(24);
        await pressMorePieces(page);
        await expect.poll(() => cards.count()).toBeGreaterThan(40);
        const loaded = await cards.count();

        const card = cards.nth(30);
        await card.scrollIntoViewIfNeeded();
        const place = await page.evaluate(() => window.scrollY);
        await expect
            .poll(() =>
                page.evaluate(
                    () =>
                        (
                            window.history.state as {
                                documentScrollPosition?: { top: number };
                            } | null
                        )?.documentScrollPosition?.top ?? 0,
                ),
            )
            .toBe(place);
        await card.click();
        await page.waitForURL(/\/artwork\//);
        await whole(page);

        // The batches come back from the browser's history: the gallery is
        // not asked for again, from the start or for the batch she had.
        const asked: string[] = [];
        page.on('request', (request) => {
            const address = new URL(request.url());

            if (address.pathname === '/gallery') {
                asked.push(address.search || '(none)');
            }
        });
        await page.goBack();
        await expect(page).toHaveURL(/\/gallery$/);
        await whole(page);
        expect(await cards.count()).toBeGreaterThanOrEqual(loaded);
        expect(
            asked.filter((query) => /^(\(none\)|\?page=2)$/.test(query)),
        ).toEqual([]);
        await expect
            .poll(() => page.evaluate(() => window.scrollY))
            .toBeGreaterThan(place - 4);
        expect(await page.evaluate(() => window.scrollY)).toBeLessThan(
            place + 4,
        );
    });

    test('a piece chosen while more pieces are on their way still opens', async ({
        page,
    }) => {
        let release = () => {};
        const held = new Promise<void>((resolve) => {
            release = resolve;
        });
        await page.route(/\/gallery\?page=\d+$/, async (route) => {
            await held;
            await route.continue();
        });

        await page.goto('/gallery');
        await settle(page);
        const cards = page.locator('main a[href^="/artwork/"]');
        await expect(cards).toHaveCount(24);

        // Near the end the next batch is asked for, and is slow.
        const more = page.getByRole('link', { name: /[Mm]ore pieces/ });
        await more.scrollIntoViewIfNeeded();
        await expect(more).toHaveAttribute('aria-busy', 'true');

        // She does not wait for it.
        const card = cards.nth(22);
        const href = await card.getAttribute('href');
        await card.click();
        await expect(page).toHaveURL(new RegExp(`${href}$`));
        await whole(page);

        // The batch arriving late changes nothing on the page she is on now.
        release();
        await page.waitForTimeout(500);
        await expect(page).toHaveURL(new RegExp(`${href}$`));
        const now = await whole(page);
        expect(now.title).not.toContain('Gallery');
    });
});

type Tile = {
    index: number;
    left: number;
    top: number;
    right: number;
    bottom: number;
};

function tiles(page: Page): Promise<Tile[]> {
    return page.evaluate(() =>
        Array.from(
            document.querySelectorAll<HTMLElement>(
                'main ul[aria-label^="Pieces"] > li',
            ),
            (item, index) => {
                const box = item.getBoundingClientRect();

                return {
                    index,
                    left: Math.round(box.left),
                    top: Math.round(box.top + window.scrollY),
                    right: Math.round(box.right),
                    bottom: Math.round(box.bottom + window.scrollY),
                };
            },
        ),
    );
}

/** Tiles that are not where they were, give or take whole-pixel rounding. */
function moved(now: Tile[], before: Tile[], within: number): string[] {
    return now
        .filter((tile, index) => {
            const was = before[index];

            return (
                !was ||
                tile.left !== was.left ||
                Math.abs(tile.top - was.top) > within ||
                Math.abs(tile.bottom - was.bottom) > within
            );
        })
        .map(
            (tile) =>
                `piece ${tile.index}: top ${before[tile.index]?.top} to ${tile.top}, bottom ${before[tile.index]?.bottom} to ${tile.bottom}`,
        );
}

function overlaps(all: Tile[]): string[] {
    const found: string[] = [];

    for (const a of all) {
        for (const b of all) {
            if (
                a.index < b.index &&
                a.left < b.right - 1 &&
                b.left < a.right - 1 &&
                a.top < b.bottom - 1 &&
                b.top < a.bottom - 1
            ) {
                found.push(`${a.index} and ${b.index}`);
            }
        }
    }

    return found;
}

test.describe('the places of the pieces', () => {
    test.beforeEach(async ({ page: _page }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'public-desktop',
            'sets its own width, or does not depend on it',
        );
    });

    test('the gallery grid at 320 pixels: whole pictures, no overlap, no sideways scroll, and the same places after turning the screen', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 320, height: 640 });
        await page.goto('/gallery');
        await settle(page);
        const cards = page.locator('main a[href^="/artwork/"]');
        await expect(cards).toHaveCount(24);
        // Every picture first, also those further down that would load
        // as she scrolls: a picture's own proportions can differ from the
        // stated ones by a pixel, which is not what is measured here.
        await page.evaluate(() => {
            for (const image of document.querySelectorAll<HTMLImageElement>(
                'main img',
            )) {
                image.loading = 'eager';
            }
        });
        await page.waitForFunction(() =>
            Array.from(
                document.querySelectorAll<HTMLImageElement>('main img'),
            ).every((image) => image.complete),
        );

        const first = await tiles(page);
        expect(overlaps(first)).toEqual([]);
        expect(
            await page.evaluate(
                () =>
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            ),
        ).toBeLessThanOrEqual(0);

        // Proportions: what is drawn against the file itself.
        const distorted = await page.evaluate(() =>
            Array.from(
                document.querySelectorAll<HTMLImageElement>(
                    'main ul[aria-label^="Pieces"] img',
                ),
            )
                .filter((image) => image.complete && image.naturalWidth > 0)
                .map((image) => {
                    const box = image.getBoundingClientRect();
                    const fit = getComputedStyle(image).objectFit;

                    return {
                        name: image.alt,
                        fit,
                        drawn: box.width / box.height,
                        natural: image.naturalWidth / image.naturalHeight,
                    };
                })
                .filter(
                    (image) =>
                        image.fit !== 'contain' &&
                        Math.abs(image.drawn / image.natural - 1) > 0.03,
                ),
        );
        expect(distorted).toEqual([]);

        // Turned on its side and back: the same places as before.
        await page.setViewportSize({ width: 640, height: 320 });
        await page.waitForTimeout(400);
        expect(overlaps(await tiles(page))).toEqual([]);
        await page.setViewportSize({ width: 1024, height: 700 });
        await page.waitForTimeout(400);
        expect(overlaps(await tiles(page))).toEqual([]);
        await page.setViewportSize({ width: 320, height: 640 });
        // (Within a pixel: the places are rounded to whole pixels here. The
        // grid adds up the heights with their fractions, so they do not
        // drift apart down a column.)
        await expect
            .poll(async () => moved(await tiles(page), first, 1))
            .toEqual([]);
    });

    // AU-44. Two pieces side by side from a 360-pixel phone, where a tile
    // is still wide enough for its picture and its name; one below that.
    // Where two share a phone's width the names take a quieter step, and
    // no name is ever cut short to make them fit.
    for (const { width, columns, title } of [
        { width: 320, columns: 1, title: 19 },
        { width: 360, columns: 2, title: 16 },
        { width: 375, columns: 2, title: 16 },
        { width: 390, columns: 2, title: 16 },
        { width: 414, columns: 2, title: 16 },
        { width: 768, columns: 2, title: 19 },
        { width: 1366, columns: 3, title: 19 },
    ]) {
        test(`the gallery has ${columns} column${columns === 1 ? '' : 's'} in a ${width}-pixel window, and every name whole`, async ({
            page,
        }) => {
            await page.setViewportSize({ width, height: 844 });
            await page.goto('/gallery');
            await settle(page);
            await expect(page.locator('main a[href^="/artwork/"]')).toHaveCount(
                24,
            );

            const grid = await page.evaluate(() => {
                const cards = Array.from(
                    document.querySelectorAll<HTMLElement>(
                        'main a[href^="/artwork/"]',
                    ),
                );
                const titles = Array.from(
                    document.querySelectorAll<HTMLElement>(
                        'main [data-tile-title]',
                    ),
                );

                return {
                    lefts: new Set(
                        cards.map((card) =>
                            Math.round(card.getBoundingClientRect().left),
                        ),
                    ).size,
                    narrowest: Math.min(
                        ...cards.map(
                            (card) => card.getBoundingClientRect().width,
                        ),
                    ),
                    names: titles.length,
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
                };
            });

            expect(grid.lefts).toBe(columns);
            expect(grid.names).toBe(24);
            expect(grid.sizes).toEqual([title]);
            expect(grid.cut).toEqual([]);
            expect(grid.sideways).toBeLessThanOrEqual(0);
            // A tile never narrower than is comfortable for its picture.
            expect(grid.narrowest).toBeGreaterThanOrEqual(140);
        });
    }

    test('the grid: reading order against what the eye sees', async ({
        page,
    }) => {
        await page.goto('/gallery');
        await settle(page);
        await expect(page.locator('main a[href^="/artwork/"]')).toHaveCount(24);

        const all = await tiles(page);
        // The next piece in reading (and Tab) order should never be far above
        // the one before it: at most one tile's height up the page.
        const heights = all.map((tile) => tile.bottom - tile.top);
        const tallest = Math.max(...heights);
        const jumps = all
            .slice(1)
            .map((tile, index) => ({
                from: index,
                to: index + 1,
                up: all[index].top - tile.top,
            }))
            .filter((jump) => jump.up > tallest);

        expect(jumps).toEqual([]);
    });

    test('pictures that arrive slowly do not move the pieces already placed', async ({
        page,
    }) => {
        let release = () => {};
        const held = new Promise<void>((resolve) => {
            release = resolve;
        });
        await page.route(/\/storage\/photos\//, async (route) => {
            await held;
            await route.continue();
        });

        // Not until "load": where the page is drawn before that event
        // (Firefox), it waits for the first pictures, which are held.
        await page.goto('/gallery', { waitUntil: 'commit' });
        const cards = page.locator('main a[href^="/artwork/"]');
        await expect(cards).toHaveCount(24);
        await page.waitForTimeout(500);
        const before = await tiles(page);
        expect(overlaps(before)).toEqual([]);
        expect(before.every((tile) => tile.bottom - tile.top > 40)).toBe(true);

        release();
        // The pictures in the window: how far below it a browser fetches
        // a picture ahead of time differs (Chromium far, Firefox hardly).
        await page.waitForFunction(() =>
            Array.from(document.querySelectorAll<HTMLImageElement>('main img'))
                .filter(
                    (image) =>
                        image.getBoundingClientRect().top < window.innerHeight,
                )
                .every((image) => image.complete && image.naturalWidth > 0),
        );
        await page.waitForTimeout(400);
        expect(moved(await tiles(page), before, 2)).toEqual([]);
    });
});
