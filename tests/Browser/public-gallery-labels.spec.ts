import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { pressMorePieces } from './public-support';
import { settle, watchForProblems } from './support';

/**
 * The gallery without its labels: the toggle beside the filters, the "i" in
 * each piece's corner and the small card it opens. The pictures keep their
 * size, and nothing about the card opens a piece or turns a photograph.
 */

const toggle = (page: Page) =>
    page.getByRole('button', { name: 'Hide artwork labels' });
const infos = (page: Page) => page.getByRole('button', { name: /^About / });
const card = (page: Page) => page.locator('[data-test="tile-placard"]');
const tiles = (page: Page) => page.getByRole('main').locator('li');

async function pictureSizes(page: Page): Promise<string[]> {
    return tiles(page).evaluateAll((items) =>
        items.slice(0, 8).map((item) => {
            const box = item.querySelector('img')!.getBoundingClientRect();

            return `${box.width.toFixed(1)}x${box.height.toFixed(1)}`;
        }),
    );
}

async function captionSeen(tile: Locator): Promise<boolean> {
    return tile
        .locator('figcaption')
        .evaluate((caption) => caption.getBoundingClientRect().height > 2);
}

async function withoutLabels(page: Page): Promise<void> {
    await page.goto('/gallery');
    await settle(page);
    await toggle(page).click();
    await expect(infos(page).first()).toBeVisible();
}

test('the labels go and come back; the pictures keep their size', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/gallery');
    await settle(page);

    // As everyone finds it: labels on, nothing stored.
    await expect(toggle(page)).toHaveAttribute('aria-pressed', 'false');
    await expect(infos(page)).toHaveCount(0);
    expect(await captionSeen(tiles(page).first())).toBe(true);
    expect(await page.evaluate(() => localStorage.length)).toBe(0);

    // Right after the filters, in their line or under them, their size.
    const lastFilter = await page
        .getByRole('group', { name: 'Filter the gallery' })
        .getByRole('button')
        .last()
        .boundingBox();
    const box = await toggle(page).boundingBox();
    expect(box!.x).toBeGreaterThan(lastFilter!.x + lastFilter!.width);
    expect(Math.abs(box!.y - lastFilter!.y)).toBeLessThan(1);
    expect(Math.abs(box!.width - 44)).toBeLessThan(0.1);
    expect(Math.abs(box!.height - 44)).toBeLessThan(0.1);

    const sizes = await pictureSizes(page);
    const height = await page
        .getByRole('main')
        .getByRole('list')
        .first()
        .evaluate((list) => list.getBoundingClientRect().height);

    await toggle(page).click();
    await expect(toggle(page)).toHaveAttribute('aria-pressed', 'true');
    await expect(infos(page).first()).toBeVisible();
    expect(await captionSeen(tiles(page).first())).toBe(false);
    expect(await pictureSizes(page)).toEqual(sizes);
    await expect
        .poll(() =>
            page
                .getByRole('main')
                .getByRole('list')
                .first()
                .evaluate((list) => list.getBoundingClientRect().height),
        )
        .toBeLessThan(height - 40);

    // The link still says which piece it is.
    const title = (await infos(page)
        .first()
        .getAttribute('aria-label'))!.replace(/^About /, '');
    await expect(
        tiles(page).first().getByRole('link').first(),
    ).toHaveAccessibleName(new RegExp(title.replace(/[^\w ]/g, '.')));

    await toggle(page).click();
    await expect(infos(page)).toHaveCount(0);
    expect(await captionSeen(tiles(page).first())).toBe(true);
    expect(await pictureSizes(page)).toEqual(sizes);
    expect(await page.evaluate(() => localStorage.length)).toBe(0);
    expect(problems).toEqual([]);
});

test('the tooltips say what the toggle does and what the piece is called', async ({
    page,
}) => {
    test.skip(test.info().project.name !== 'public-desktop', 'hovering');

    await page.goto('/gallery');
    await settle(page);

    const tooltip = page.getByRole('tooltip');
    await toggle(page).hover();
    await expect(tooltip).toHaveText('Hide artwork labels');
    await toggle(page).click();
    await page.mouse.move(0, 0, { steps: 5 });
    await expect(tooltip).toHaveCount(0);
    await toggle(page).hover();
    await expect(tooltip).toHaveText('Show artwork labels');
    await page.mouse.move(0, 0, { steps: 5 });
    await expect(tooltip).toHaveCount(0);

    const info = infos(page).first();
    const name = (await info.getAttribute('aria-label'))!.slice(6);
    await info.hover();
    await expect(tooltip).toHaveText(name);

    // Opened, the card says it; the tooltip does not come back with the focus.
    await info.click();
    await expect(card(page)).toContainText(name);
    await expect(tooltip).toHaveCount(0);
});

test('the card has the piece’s words, stays in the window, and a press outside only closes it @gate', async ({
    page,
}) => {
    const problems = watchForProblems(page);
    const asked: string[] = [];

    await withoutLabels(page);
    page.on('request', (request) => {
        if (['xhr', 'fetch', 'document'].includes(request.resourceType())) {
            asked.push(request.url());
        }
    });

    const count = Math.min(await infos(page).count(), 6);

    for (let index = 0; index < count; index++) {
        const info = infos(page).nth(index);
        const tile = tiles(page).nth(index);
        await info.scrollIntoViewIfNeeded();
        await info.click();
        await expect(card(page)).toHaveCount(1);
        await expect(card(page)).toBeVisible();

        const words = (await tile.locator('figcaption').innerText())
            .replace(/\s+/g, '')
            .toLowerCase();
        expect(
            (await card(page).locator('> div').innerText())
                .replace(/\s+/g, '')
                .toLowerCase(),
        ).toBe(words);

        const box = (await card(page).boundingBox())!;
        const window = page.viewportSize()!;
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.y).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(window.width);
        expect(box.y + box.height).toBeLessThanOrEqual(window.height);

        // On the picture itself, which is a link: it only closes the card.
        // (Not where the card lies over it, on a small picture.)
        const picture = (await tile.locator('img').first().boundingBox())!;
        const [x, y] = [
            [picture.x + 8, picture.y + 8],
            [picture.x + 8, picture.y + picture.height - 30],
        ].find(
            ([left, top]) =>
                left < box.x || top < box.y || top > box.y + box.height,
        )!;
        await page.mouse.click(x, y);
        await expect(card(page)).toHaveCount(0);
        await expect(info).toBeFocused();
    }

    expect(new URL(page.url()).pathname).toBe('/gallery');
    expect(asked).toEqual([]);
    expect(problems).toEqual([]);
});

test('a press on another piece’s “i” goes straight to that one', async ({
    page,
}) => {
    await withoutLabels(page);

    const [first, second] = [infos(page).nth(0), infos(page).nth(1)];
    const name = (await second.getAttribute('aria-label'))!.slice(6);
    await first.click();
    await expect(card(page)).toBeVisible();

    // On a phone the first card may lie over it; then it is not there to press.
    const at = (await second.boundingBox())!;
    const covers = (await card(page).boundingBox())!;
    const [x, y] = [at.x + at.width / 2, at.y + at.height / 2];
    test.skip(
        x > covers.x &&
            x < covers.x + covers.width &&
            y > covers.y &&
            y < covers.y + covers.height,
        'covered by the first card',
    );
    await page.mouse.click(x, y);
    await expect(card(page)).toHaveCount(1);
    await expect(card(page)).toContainText(name);
});

test('by keyboard: opened, closed and gone on from', async ({ page }) => {
    await withoutLabels(page);

    const info = infos(page).first();
    await info.focus();
    await page.keyboard.press('Enter');
    await expect(card(page)).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(card(page)).toHaveCount(0);
    await expect(info).toBeFocused();

    // Tab: the card's own "Close", then back to the piece it belongs to.
    await page.keyboard.press('Space');
    await expect(card(page)).toBeFocused();
    await page.keyboard.press('Tab');
    const close = card(page).getByRole('button', { name: 'Close' });
    await expect(close).toBeFocused();
    expect((await close.boundingBox())!.width).toBeGreaterThanOrEqual(24);
    await page.keyboard.press('Tab');
    await expect(card(page)).toHaveCount(0);
    await expect(info).toBeFocused();

    await page.keyboard.press('Enter');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Enter');
    await expect(card(page)).toHaveCount(0);
    await expect(info).toBeFocused();
});

test('the photographs are still gone through, and the “i” does not turn them', async ({
    page,
}) => {
    await withoutLabels(page);

    const tile = tiles(page)
        .filter({ has: page.locator('.photo-dots') })
        .first();
    await tile.scrollIntoViewIfNeeded();
    const frame = tile.locator('[data-photo-frame]');
    await expect(frame).toHaveAttribute('data-photo-shown', '1');

    // A drag that begins on the "i" is not one across the picture.
    const info = (await infos(page)
        .and(tile.getByRole('button'))
        .boundingBox())!;
    await page.mouse.move(info.x + 22, info.y + 22);
    await page.mouse.down();
    await page.mouse.move(info.x - 80, info.y + 22, { steps: 6 });
    await page.mouse.up();
    await page.waitForTimeout(500);
    await expect(frame).toHaveAttribute('data-photo-shown', '1');
    expect(new URL(page.url()).pathname).toBe('/gallery');

    const box = (await frame.boundingBox())!;
    const y = box.y + box.height / 2;
    await page.mouse.move(box.x + box.width * 0.8, y);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.1, y, { steps: 8 });
    await page.mouse.up();
    await expect(frame).toHaveAttribute('data-photo-shown', '2');
    await tile.getByRole('button', { name: /^Photo 1/ }).click();
    await expect(frame).toHaveAttribute('data-photo-shown', '1');
});

test('it holds across filters, more pieces, a piece and back, and a new visit', async ({
    page,
}) => {
    await withoutLabels(page);

    await page
        .getByRole('group', { name: 'Filter the gallery' })
        .getByRole('button', { name: /^Collection/ })
        .click();
    await page.getByRole('menuitemradio', { name: /^Stones/ }).click();
    await expect(page).toHaveURL(/collection=stones/);
    await expect(toggle(page)).toHaveAttribute('aria-pressed', 'true');
    await expect(infos(page).first()).toBeVisible();

    await page.getByRole('link', { name: 'Clear filters' }).click();
    await expect(page).toHaveURL(/\/gallery$/);
    const before = await tiles(page).count();
    await pressMorePieces(page);
    await expect.poll(() => tiles(page).count()).toBeGreaterThan(before);
    await expect
        .poll(
            async () =>
                (await infos(page).count()) === (await tiles(page).count()),
        )
        .toBe(true);

    await page.evaluate(() => window.scrollTo(0, 0));
    await tiles(page).first().getByRole('link').first().click();
    await expect(page).toHaveURL(/\/artwork\//);
    await page.goBack();
    await expect(page).toHaveURL(/\/gallery$/);
    await expect(toggle(page)).toHaveAttribute('aria-pressed', 'true');

    await page.goto('/gallery');
    await settle(page);
    await expect(toggle(page)).toHaveAttribute('aria-pressed', 'true');
    await expect(infos(page).first()).toBeVisible();
});

test('Back with a card open takes the card along', async ({ page }) => {
    await page.goto('/');
    await settle(page);
    await page.getByRole('link', { name: 'Enter the gallery' }).click();
    await expect(page).toHaveURL(/\/gallery$/);
    await toggle(page).click();
    await infos(page).first().click();
    await expect(card(page)).toBeVisible();
    await page.goBack();
    await expect(page).toHaveURL(/\/$/);
    await expect(card(page)).toHaveCount(0);
    await expect(page.locator('[data-placard-sheet]')).toHaveCount(0);
});
