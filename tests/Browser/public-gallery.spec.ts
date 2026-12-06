import { expect, test } from '@playwright/test';
import type { Locator } from '@playwright/test';
import {
    findCroppedArtwork,
    loadEverything,
    settle,
    themed,
    watchForProblems,
} from './support';

/**
 * The gallery with the sample pieces (public.setup.ts): filters as links,
 * worked by keyboard; batches that load as she scrolls and by "More
 * pieces"; whole pictures. Other tests add pieces meanwhile, so counts are
 * read from the page rather than fixed.
 */

/** The number in the status line, "41 pieces · 24 shown". */
async function total(status: Locator): Promise<number> {
    const text = (await status.textContent()) ?? '';
    return Number(/(\d+) pieces?/.exec(text)?.[1] ?? NaN);
}

test('the filters are links, worked by keyboard, and say what is shown', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/gallery');
    await settle(page);

    const collections = page.getByRole('navigation', { name: 'Collections' });
    const subjects = page.getByRole('navigation', { name: 'Subjects' });
    const status = page.getByRole('status');

    await expect(
        collections.getByRole('link', { name: /^All/ }),
    ).toHaveAttribute('aria-current', /page|true/);
    const everything = await total(status);
    expect(everything).toBeGreaterThan(24);

    // Keyboard: reach the "Stones" pill and follow it.
    const stones = collections.getByRole('link', { name: /^Stones/ });
    await stones.focus();
    await expect(stones).toBeFocused();
    await page.keyboard.press('Enter');

    await expect(page).toHaveURL(/\/gallery\?collection=stones$/);
    await expect(status).toContainText('Stones');
    await expect(
        collections.getByRole('link', { name: /^Stones/ }),
    ).toHaveAttribute('aria-current', /page|true/);
    await expect(page).toHaveTitle('Stones · Gallery · Cornelia Hull');
    expect(await total(status)).toBeLessThan(everything);

    const wildlife = subjects.getByRole('link', { name: /^Wildlife/ });
    await wildlife.focus();
    await page.keyboard.press('Enter');

    await expect(page).toHaveURL(
        /\/gallery\?collection=stones&subject=wildlife$/,
    );
    await expect(status).toContainText('Stones, Wildlife');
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
        await more.focus();
        await page.keyboard.press('Enter');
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

    await page.goto(themed('/gallery', 'alpine-dusk'));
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
