import { expect, test } from '@playwright/test';
import {
    findCroppedArtwork,
    loadEverything,
    settle,
    themed,
    watchForProblems,
} from './support';

/**
 * The artwork page with the sample pieces (public.setup.ts): the views by
 * label, chosen by keyboard; zoom to the largest size; whole pictures of
 * every shape; details only when known; and "not found" for every piece
 * that is not on the site.
 */

test('the views are chosen by their labels, by keyboard', async ({ page }) => {
    const problems = watchForProblems(page);

    await page.goto('/artwork/heron-at-first-light');
    await settle(page);

    await expect(page).toHaveTitle('Heron at First Light · Cornelia Hull');
    await expect(
        page.getByRole('heading', { level: 1, name: 'Heron at First Light' }),
    ).toBeVisible();

    const views = page.getByRole('radiogroup', { name: 'Views of this piece' });
    const radios = views.getByRole('radio');
    await expect(radios).toHaveText(['Front', 'Reverse', 'Detail']);

    const viewer = page.locator('main article figure').first();
    const main = viewer.locator('img');
    const caption = viewer.locator('figcaption');
    await expect(caption).toContainText('Front · view 1 of 3');
    const frontSrc = await main.getAttribute('src');

    // Tab reaches the chosen view; the arrows, Home and End choose.
    await radios.first().focus();
    await page.keyboard.press('ArrowRight');
    await expect(radios.nth(1)).toBeFocused();
    await expect(radios.nth(1)).toHaveAttribute('aria-checked', 'true');
    await expect(caption).toContainText('Reverse · view 2 of 3');
    await expect(main).not.toHaveAttribute('src', frontSrc ?? '');
    await expect(main).toHaveAttribute('alt', /reverse/i);

    await page.keyboard.press('End');
    await expect(caption).toContainText('Detail · view 3 of 3');
    await page.keyboard.press('ArrowRight');
    await expect(caption).toContainText('Front · view 1 of 3');
    await page.keyboard.press('ArrowLeft');
    await expect(caption).toContainText('Detail');
    await page.keyboard.press('Home');
    await expect(radios.first()).toHaveAttribute('aria-checked', 'true');

    // Only one view is a tab stop.
    await expect(views.locator('[tabindex="0"]')).toHaveCount(1);

    expect(problems).toEqual([]);
});

test('zoom shows the largest size at its own size, and closes with Escape', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/artwork/heron-at-first-light');
    await settle(page);

    const zoom = page.getByRole('link', { name: /Zoom in/ });
    await expect(zoom).toHaveAttribute(
        'href',
        /\/storage\/photos\/[0-9a-f]+\/full\.webp$/,
    );
    await zoom.click();

    const dialog = page.getByRole('dialog', {
        name: /Heron at First Light, Front/,
    });
    await expect(dialog).toBeVisible();
    const picture = dialog.getByRole('img');
    await expect
        .poll(() =>
            picture.evaluate((image: HTMLImageElement) => image.naturalWidth),
        )
        .toBe(2400);
    // Drawn at its full width, to be scrolled around: never squeezed.
    const shown = await picture.evaluate(
        (image) => image.getBoundingClientRect().width,
    );
    expect(Math.round(shown)).toBe(2400);
    const region = dialog.getByRole('region');
    expect(
        await region.evaluate(
            (element) => element.scrollWidth > element.clientWidth,
        ),
    ).toBe(true);

    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(zoom).toBeFocused();

    expect(problems).toEqual([]);
});

for (const [title, slug] of [
    ['very wide', 'three-pebbles-one-tide'],
    ['very tall', 'tall-birch-stone'],
    ['tiny', 'tiny-ladybird'],
    ['four views', 'painted-ostrich-egg'],
] as const) {
    test(`a ${title} piece is shown whole and the page fits`, async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto(themed(`/artwork/${slug}`, 'birch-shore'));
        await settle(page);
        await loadEverything(page);

        const artwork = await findCroppedArtwork(page, 'main img');
        expect(artwork.count).toBeGreaterThan(0);
        expect(artwork.found).toEqual([]);

        // The main picture fits the window's height and is never enlarged.
        const main = page.locator('figure img').first();
        const box = await main.boundingBox();
        const natural = await main.evaluate(
            (image: HTMLImageElement) => image.naturalWidth,
        );
        const viewport = page.viewportSize();
        expect(box?.width ?? 0).toBeLessThanOrEqual(natural + 0.5);
        expect(box?.height ?? 0).toBeLessThanOrEqual(
            (viewport?.height ?? 0) * 0.7 + 1,
        );

        await expect(page.locator('h1')).toHaveCount(1);
        await expect(page.getByRole('main')).toHaveCount(1);
        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(0);
        expect(problems).toEqual([]);
    });
}

test('details appear only when known; prices are not shown', async ({
    page,
}) => {
    await page.goto('/artwork/heron-at-first-light');

    const details = page.locator('dl');
    await expect(details).toContainText('Year');
    await expect(details).toContainText('2025');
    await expect(details).toContainText('River stone');
    // With the shop off: that the original can be had, without its price,
    // and the print sizes as a plain list with nothing to press.
    await expect(
        page.locator('main article [data-flag="original"]'),
    ).toHaveText('Original available');
    await expect(page.locator('main article [data-flag="print"]')).toHaveCount(
        0,
    );
    await expect(page.getByRole('button', { name: 'Buy a print' })).toHaveCount(
        0,
    );
    await expect(page.getByRole('heading', { name: 'Prints' })).toBeVisible();
    await expect(page.getByText('A4 giclée print')).toBeVisible();
    await expect(page.getByText('Sold out')).toBeVisible();
    // An inactive print is not offered; prices stay hidden by default.
    await expect(page.getByText('Old poster')).toHaveCount(0);
    await expect(page.locator('main')).not.toContainText('$');

    await page.goto('/artwork/three-pebbles-one-tide');
    await expect(page.locator('dl')).not.toContainText('Year');
    await expect(page.locator('dl')).not.toContainText('Medium');
    // Not for sale: nothing is said about buying the original.
    await expect(page.locator('[data-test="commerce-flags"]')).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Prints' })).toHaveCount(0);
    // One view: no choice of views.
    await expect(page.getByRole('radiogroup')).toHaveCount(0);

    // Related pieces from the same collection, leading to the gallery.
    await page.goto('/artwork/heron-at-first-light');
    await expect(
        page.getByRole('heading', { name: 'More from Stones' }),
    ).toBeVisible();
    await expect(
        page.getByRole('link', { name: /See them all/ }),
    ).toHaveAttribute('href', '/gallery?collection=stones');
});

test('a staged or removed photograph is never offered as a view', async ({
    page,
}) => {
    await page.goto('/artwork/sleeping-fox');
    await expect(page.getByRole('radio')).toHaveText(['Front', 'Reverse']);

    await page.goto('/artwork/lighthouse-path');
    await expect(page.getByRole('radiogroup')).toHaveCount(0);
    await expect(page.locator('main')).not.toContainText('Removed view');
});

for (const [what, slug] of [
    ['a draft', 'draft-otter'],
    ['a hidden piece', 'hidden-hedgehog'],
    ['a piece in the trash', 'trashed-teacup'],
    ['a piece that never was', 'never-was'],
] as const) {
    test(`${what} is "not found", in the site's own look`, async ({ page }) => {
        const problems = watchForProblems(page, {
            expected: [{ status: 404, path: `/artwork/${slug}` }],
        });

        const response = await page.goto(
            themed(`/artwork/${slug}`, 'blue-hour'),
        );
        expect(response?.status()).toBe(404);

        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            'This page is not here',
        );
        await expect(page).toHaveTitle('Not found · Cornelia Hull');
        await expect(
            page.getByRole('link', { name: 'Go to the gallery' }),
        ).toBeVisible();
        expect(problems).toEqual([]);
    });
}

test('her pages are served at their own address', async ({ page }) => {
    const problems = watchForProblems(page);

    await page.goto('/sample-workshops-page');
    await settle(page);

    await expect(
        page.getByRole('heading', { level: 1, name: 'Sample workshops page' }),
    ).toBeVisible();
    await expect(page).toHaveTitle('Sample workshops page · Cornelia Hull');
    await expect(page.locator('form')).toHaveCount(0);
    expect(problems).toEqual([]);
});

test('a word too long for its line in the title or the breadcrumb breaks, and the page does not move sideways', async ({
    page,
}) => {
    await page.setViewportSize({ width: 320, height: 700 });
    await page.goto('/artwork/heron-at-first-light');
    await settle(page);
    const sideways = () =>
        page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
    const long = 'Llanfairpwllgwyngyllgogerychwyrndrobwll';

    expect(await sideways()).toBe(0);
    // The title as it is breaks only between its words.
    const title = page.getByRole('heading', { level: 1 });
    expect(
        await title.evaluate((heading) => {
            const before = heading.getBoundingClientRect().height;
            (heading as HTMLElement).style.overflowWrap = 'normal';
            const after = heading.getBoundingClientRect().height;
            (heading as HTMLElement).style.overflowWrap = '';

            return before === after;
        }),
    ).toBe(true);

    await title.evaluate((heading, word) => {
        heading.textContent = `Heron of ${word}`;
    }, long);
    expect(await sideways()).toBe(0);

    await page
        .getByRole('navigation', { name: 'Breadcrumb' })
        .locator('li')
        .last()
        .evaluate((crumb, word) => {
            const text = Array.from(crumb.querySelectorAll('*'))
                .concat(crumb)
                .find(
                    (node) =>
                        node.childElementCount === 0 &&
                        (node.textContent ?? '').trim() !== '',
                )!;
            text.textContent = `Heron of ${word}${word}`;
        }, long);
    expect(await sideways()).toBe(0);
});
