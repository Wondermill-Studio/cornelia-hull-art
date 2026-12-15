import { mkdirSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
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

test('the views are chosen by keyboard and named by their place; a caption is shown and read out, her labels never', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/artwork/heron-at-first-light');
    await settle(page);

    await expect(page).toHaveTitle('Heron at First Light · Cornelia Hull');
    await expect(
        page.getByRole('heading', { level: 1, name: 'Heron at First Light' }),
    ).toBeVisible();

    const views = page.getByRole('radiogroup', { name: 'Views of this piece' });
    const radios = views.getByRole('radio');
    // Her working labels for these photographs ("Front", "Reverse",
    // "Detail") stay in the studio. A view is named by its place; the
    // second has a caption she wrote for visitors, read out with it.
    await expect(radios).toHaveText(['View 1', 'View 2', 'View 3']);
    await expect(radios.nth(1)).toHaveAccessibleName(
        'View 2: The reeds on the back',
    );
    await expect(page.locator('main')).not.toContainText('Reverse');

    const viewer = page.locator('main article figure').first();
    // The view on show; one coming in over it says nothing until it is.
    const main = viewer.locator(
        '[data-viewer-frame] > :not([aria-hidden]) img',
    );
    const caption = viewer.locator('figcaption');
    // Without a caption the line says only which view this is, once.
    await expect(caption.locator('span').first()).toHaveText('View 1 of 3');
    const frontSrc = await main.getAttribute('src');

    // Tab reaches the chosen view; the arrows, Home and End choose.
    await radios.first().focus();
    await page.keyboard.press('ArrowRight');
    await expect(radios.nth(1)).toBeFocused();
    await expect(radios.nth(1)).toHaveAttribute('aria-checked', 'true');
    await expect(caption.locator('span').first()).toHaveText(
        'The reeds on the back · view 2 of 3',
    );
    await expect(main).not.toHaveAttribute('src', frontSrc ?? '');
    await expect(main).toHaveAttribute('alt', /reverse/i);

    await page.keyboard.press('End');
    await expect(caption.locator('span').first()).toHaveText('View 3 of 3');
    await page.keyboard.press('ArrowRight');
    await expect(caption.locator('span').first()).toHaveText('View 1 of 3');
    await page.keyboard.press('ArrowLeft');
    await expect(caption).toContainText('View 3 of 3');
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
    // Named by the piece and which view it is: this one has no caption.
    await expect(zoom).toHaveAccessibleName('Zoom in: view 1 of 3');
    await zoom.click();

    const dialog = page.getByRole('dialog', {
        name: 'Heron at First Light, view 1 of 3',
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

test('a press anywhere in the zoom closes it, the picture included; a drag, a swipe and a control do not', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/artwork/heron-at-first-light');
    await settle(page);

    const zoom = page.getByRole('link', { name: /Zoom in/ });
    const dialog = page.getByRole('dialog');
    const region = dialog.getByRole('region');
    const open = async () => {
        await zoom.click();
        await expect(dialog).toBeVisible();
        await page.waitForTimeout(350);
    };

    // On the picture.
    await open();
    const box = (await region.boundingBox())!;
    const [x, y] = [box.x + box.width / 2, box.y + box.height / 2];
    await page.mouse.click(x, y);
    await expect(dialog).toHaveCount(0);
    await expect(zoom).toBeFocused();

    // The picture is not picked up by the mouse: no drag begins, and the
    // end of one is not a press.
    await open();
    await page.evaluate(() => {
        const state = window as unknown as { __dragged: number };
        state.__dragged = 0;
        document.addEventListener('dragstart', (event) => {
            if (!event.defaultPrevented) {
                state.__dragged += 1;
            }
        });
    });
    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.mouse.move(x - 90, y + 20, { steps: 8 });
    await page.mouse.up();
    await page.waitForTimeout(300);
    await expect(dialog).toBeVisible();
    expect(
        await page.evaluate(
            () => (window as unknown as { __dragged: number }).__dragged,
        ),
    ).toBe(0);
    await expect(dialog).toHaveAccessibleName(
        'Heron at First Light, view 1 of 3',
    );

    // The arrows still turn it, and "Close" is its own control.
    await page.keyboard.press('ArrowRight');
    await expect(dialog).toHaveAccessibleName(/The reeds on the back$/);
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Close' }).click();
    await expect(dialog).toHaveCount(0);
    await expect(zoom).toBeFocused();

    // A double press on the page's picture opens it and leaves it open.
    const frame = (await page.locator('[data-viewer-frame]').boundingBox())!;
    await page.mouse.dblclick(
        frame.x + frame.width / 2,
        frame.y + Math.min(frame.height / 2, 200),
    );
    await page.waitForTimeout(500);
    await expect(dialog).toBeVisible();

    expect(problems).toEqual([]);
});

test('a tap on the full-size picture closes it', async ({ page }, testInfo) => {
    test.skip(
        testInfo.project.name !== 'public-mobile',
        'a finger, checked on the phone',
    );

    await page.goto('/artwork/heron-at-first-light');
    await settle(page);
    await page.getByRole('link', { name: /Zoom in/ }).tap();

    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await page.waitForTimeout(350);

    const box = (await dialog.getByRole('region').boundingBox())!;
    await page.touchscreen.tap(box.x + box.width / 2, box.y + box.height / 2);
    await expect(dialog).toHaveCount(0);
});

const SHOTS = 'storage/app/browser/screenshots/viewer';

/** The viewer's frame as it is now. */
function frameState(frame: Locator): Promise<{
    shown: string | null;
    coming: string | null;
    side: string | null;
    amount: number;
    height: number;
    styled: string;
    pictures: number;
    saidNothing: boolean;
}> {
    return frame.evaluate((element: HTMLElement) => {
        const coming = element.querySelector<HTMLElement>(
            '[data-photo-reveal]',
        );

        return {
            shown: element.getAttribute('data-photo-shown'),
            coming: element.getAttribute('data-photo-coming'),
            side: coming?.getAttribute('data-photo-reveal') ?? null,
            amount: Number(
                element.style.getPropertyValue('--photo-reveal') || '0',
            ),
            height: element.getBoundingClientRect().height,
            styled: element.style.height,
            pictures: element.querySelectorAll('img').length,
            saidNothing:
                coming?.querySelector('img')?.getAttribute('alt') === '',
        };
    });
}

/** Presses on the frame and drags across it, the button still down. */
async function dragViewer(
    page: Page,
    frame: Locator,
    from: number,
    to: number,
): Promise<void> {
    const box = (await frame.boundingBox())!;
    const y = box.y + box.height / 2;

    await page.mouse.move(box.x + box.width * from, y);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * to, y + 4, { steps: 8 });
}

test('a drag across the picture sweeps the next view in whole, the frame takes its shape as it comes, and a drag is not a press', async ({
    page,
}, testInfo) => {
    test.skip(
        testInfo.project.name !== 'public-desktop',
        'a drag with the mouse, checked once; the phone has its own test below',
    );
    const problems = watchForProblems(page);

    // An upright photograph first, then one on its side: two shapes.
    await page.goto('/artwork/moose-in-the-morning-fog');
    await settle(page);
    mkdirSync(SHOTS, { recursive: true });

    const frame = page.locator('[data-viewer-frame]');
    const radios = page
        .getByRole('radiogroup', { name: 'Views of this piece' })
        .getByRole('radio');
    const caption = page.locator('main article figure figcaption span').first();
    const dialog = page.getByRole('dialog');
    const atRest = await frameState(frame);

    expect(atRest).toMatchObject({
        shown: '1',
        coming: null,
        styled: '',
        pictures: 1,
    });

    // Held part of the way: the second view lies over the first from the
    // right, as far as the pointer has gone, and says nothing yet. The
    // frame is between the two heights.
    await dragViewer(page, frame, 0.8, 0.4);
    await expect(frame).toHaveAttribute('data-photo-coming', '2');
    const held = await frameState(frame);

    expect(held).toMatchObject({
        shown: '1',
        side: 'next',
        pictures: 2,
        saidNothing: true,
    });
    expect(held.amount).toBeGreaterThan(0.3);
    expect(held.amount).toBeLessThan(0.5);
    expect(held.height).toBeLessThan(atRest.height - 20);
    await page.screenshot({ path: `${SHOTS}/1-held.png` });

    // Let go past the threshold: it comes the rest of the way and is the
    // view on show, at the height the frame had been coming to. The
    // press that ended the drag opened nothing.
    await page.waitForTimeout(200);
    const target = await frame.evaluate((element: HTMLElement) =>
        parseFloat(element.style.getPropertyValue('--viewer-to')),
    );
    await page.mouse.up();
    await expect(frame).toHaveAttribute('data-photo-shown', '2');
    await expect(frame).not.toHaveAttribute('data-photo-coming', /./);
    const second = await frameState(frame);

    expect(second).toMatchObject({ styled: '', pictures: 1 });
    expect(Math.abs(second.height - target)).toBeLessThanOrEqual(1);
    expect(second.height).toBeLessThan(atRest.height - 100);
    await expect(radios.nth(1)).toHaveAttribute('aria-checked', 'true');
    await expect(caption).toHaveText('View 2 of 2');
    await expect(dialog).toHaveCount(0);
    await page.screenshot({ path: `${SHOTS}/2-second.png` });

    // The picture is whole in its frame: not cut, not stretched.
    const fit = await frame
        .locator('img')
        .evaluate((image: HTMLImageElement) => {
            const box = image.getBoundingClientRect();
            const around = image
                .closest('[data-viewer-frame]')!
                .getBoundingClientRect();

            return {
                ratio: box.width / box.height,
                own: image.naturalWidth / image.naturalHeight,
                inside:
                    box.left >= around.left &&
                    box.right <= around.right &&
                    box.top >= around.top &&
                    box.bottom <= around.bottom,
            };
        });
    expect(Math.abs(fit.ratio - fit.own)).toBeLessThan(0.02);
    expect(fit.inside).toBe(true);

    // A short drag let go at rest is taken back.
    await dragViewer(page, frame, 0.6, 0.45);
    await page.waitForTimeout(200);
    await page.mouse.up();
    await expect(frame).not.toHaveAttribute('data-photo-coming', /./);
    await expect(frame).toHaveAttribute('data-photo-shown', '2');
    await expect(dialog).toHaveCount(0);

    // To the right: the previous view, from the left.
    await dragViewer(page, frame, 0.2, 0.7);
    await expect(frame).toHaveAttribute('data-photo-coming', '1');
    expect((await frameState(frame)).side).toBe('previous');
    await page.waitForTimeout(200);
    await page.mouse.up();
    await expect(frame).toHaveAttribute('data-photo-shown', '1');
    await expect(frame).not.toHaveAttribute('data-photo-coming', /./);
    expect(
        Math.abs((await frameState(frame)).height - atRest.height),
    ).toBeLessThanOrEqual(1);
    await expect(radios.first()).toHaveAttribute('aria-checked', 'true');

    // A press on the picture, with no drag, is "Zoom in".
    await frame.click();
    await expect(
        page.getByRole('dialog', {
            name: 'Moose in the Morning Fog, view 1 of 2',
        }),
    ).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(page.getByRole('link', { name: /Zoom in/ })).toBeFocused();

    expect(problems).toEqual([]);
});

test('at full size the left and right arrows go to the other views, and Shift with them moves the picture', async ({
    page,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'public-desktop', 'keys, checked once');
    const problems = watchForProblems(page);

    await page.goto('/artwork/heron-at-first-light');
    await settle(page);
    await page.locator('[data-viewer-frame]').click();

    const dialog = page.getByRole('dialog');
    const region = dialog.getByRole('region');
    const picture = dialog.getByRole('img');
    const naturalWidth = () =>
        picture.evaluate((image: HTMLImageElement) => image.naturalWidth);
    const onItsMiddle = () =>
        region.evaluate(
            (element) =>
                Math.abs(
                    element.scrollLeft -
                        (element.scrollWidth - element.clientWidth) / 2,
                ) <= 1,
        );

    await expect(dialog).toHaveAccessibleName(
        'Heron at First Light, view 1 of 3',
    );
    await expect(region).toHaveAccessibleName(/left and right arrow keys/);
    await expect.poll(naturalWidth).toBe(2400);

    // Right: the second view, named by her caption, on its own middle.
    await page.keyboard.press('ArrowRight');
    await expect(dialog).toHaveAccessibleName(
        'Heron at First Light, The reeds on the back',
    );
    await expect.poll(naturalWidth).toBe(2200);
    await expect.poll(onItsMiddle).toBe(true);

    // Shift with an arrow moves the picture, and the view stays.
    const before = await region.evaluate((element) => element.scrollLeft);
    await page.keyboard.press('Shift+ArrowRight');
    await expect
        .poll(() => region.evaluate((element) => element.scrollLeft))
        .toBeGreaterThan(before + 100);
    await expect(dialog).toHaveAccessibleName(
        'Heron at First Light, The reeds on the back',
    );

    // Left twice: back to the first, then round to the last.
    await page.keyboard.press('ArrowLeft');
    await expect(dialog).toHaveAccessibleName(
        'Heron at First Light, view 1 of 3',
    );
    await page.keyboard.press('ArrowLeft');
    await expect(dialog).toHaveAccessibleName(
        'Heron at First Light, view 3 of 3',
    );
    await expect.poll(naturalWidth).toBe(1500);

    // Closed: the page is on the view she ended on.
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(
        page
            .getByRole('radiogroup', { name: 'Views of this piece' })
            .getByRole('radio')
            .nth(2),
    ).toHaveAttribute('aria-checked', 'true');
    await expect(page.locator('[data-viewer-frame]')).toHaveAttribute(
        'data-photo-shown',
        '3',
    );

    expect(problems).toEqual([]);
});

test('at full size a swipe from the picture’s edge is the next view; one that pans the picture is not', async ({
    page,
    browserName,
}, testInfo) => {
    test.skip(
        testInfo.project.name !== 'public-mobile',
        'a finger, checked on the phone',
    );
    test.skip(
        browserName === 'webkit',
        'WebKit lets no script make a Touch, and the test is made of them',
    );

    await page.goto('/artwork/heron-at-first-light');
    await settle(page);
    await page.getByRole('link', { name: /Zoom in/ }).click();

    const dialog = page.getByRole('dialog');
    const region = dialog.getByRole('region');
    /** A finger put down at `from` and lifted at `to`, across the region. */
    const swipe = (from: number, to: number) =>
        region.evaluate(
            (element, [start, end]) => {
                const box = element.getBoundingClientRect();
                const y = box.top + box.height / 2;
                const finger = (x: number) =>
                    new Touch({
                        identifier: 1,
                        target: element,
                        clientX: box.left + box.width * x,
                        clientY: y,
                    });

                element.dispatchEvent(
                    new TouchEvent('touchstart', {
                        bubbles: true,
                        touches: [finger(start)],
                        changedTouches: [finger(start)],
                    }),
                );
                element.dispatchEvent(
                    new TouchEvent('touchend', {
                        bubbles: true,
                        touches: [],
                        changedTouches: [finger(end)],
                    }),
                );
            },
            [from, to] as const,
        );

    await expect(dialog).toHaveAccessibleName(
        'Heron at First Light, view 1 of 3',
    );
    await expect
        .poll(() =>
            region.evaluate(
                (element) => element.scrollWidth > element.clientWidth + 200,
            ),
        )
        .toBe(true);

    // In the middle of the picture there is more of it to the right: the
    // swipe is the browser's, to pan it.
    await swipe(0.8, 0.2);
    await expect(dialog).toHaveAccessibleName(
        'Heron at First Light, view 1 of 3',
    );

    // At its right edge, the same swipe is the next view.
    await region.evaluate((element) => {
        element.scrollLeft = element.scrollWidth;
    });
    await swipe(0.8, 0.2);
    await expect(dialog).toHaveAccessibleName(
        'Heron at First Light, The reeds on the back',
    );

    // And at the left edge, a swipe to the right is the one before.
    await expect
        .poll(() =>
            dialog
                .getByRole('img')
                .evaluate((image: HTMLImageElement) => image.complete),
        )
        .toBe(true);
    await region.evaluate((element) => {
        element.scrollLeft = 0;
    });
    await swipe(0.2, 0.8);
    await expect(dialog).toHaveAccessibleName(
        'Heron at First Light, view 1 of 3',
    );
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

for (const size of [
    { width: 390, height: 844 },
    { width: 1366, height: 768 },
]) {
    test(`the full-size picture opens on its middle, and stays where she scrolls it (${size.width} wide)`, async ({
        page,
    }) => {
        await page.setViewportSize(size);
        await page.goto('/artwork/heron-at-first-light');
        await settle(page);
        await page.getByRole('link', { name: /Zoom in/ }).click();

        const dialog = page.getByRole('dialog', {
            name: 'Heron at First Light, view 1 of 3',
        });
        const region = dialog.getByRole('region');
        const place = () =>
            region.evaluate((element) => ({
                left: element.scrollLeft,
                top: element.scrollTop,
                middleLeft: (element.scrollWidth - element.clientWidth) / 2,
                middleTop: (element.scrollHeight - element.clientHeight) / 2,
            }));

        // Larger than the window both ways, and opened on its middle:
        // not on its top left corner.
        await expect
            .poll(async () => {
                const at = await place();

                return (
                    at.middleLeft > 100 &&
                    at.middleTop > 100 &&
                    Math.abs(at.left - at.middleLeft) <= 1 &&
                    Math.abs(at.top - at.middleTop) <= 1
                );
            })
            .toBe(true);

        // Once the file has arrived, a place she scrolls to is kept.
        await expect
            .poll(() =>
                dialog
                    .getByRole('img')
                    .evaluate((image: HTMLImageElement) => image.complete),
            )
            .toBe(true);
        await region.evaluate((element) => element.scrollTo(40, 30));
        await page.waitForTimeout(300);
        expect(await place()).toMatchObject({ left: 40, top: 30 });

        // Opened again, it is on its middle again.
        await page.keyboard.press('Escape');
        await expect(dialog).toHaveCount(0);
        await page.getByRole('link', { name: /Zoom in/ }).click();
        await expect
            .poll(async () => {
                const at = await place();

                return Math.abs(at.left - at.middleLeft) <= 1;
            })
            .toBe(true);
    });
}

test('on a very wide screen the page keeps the header’s measure; up to an ordinary desktop it fills the window as before', async ({
    page,
}) => {
    const boxes = () =>
        page.evaluate(() => {
            const inner = (element: Element | null) => {
                const box = element!.getBoundingClientRect();
                const style = getComputedStyle(element!);

                return {
                    left: box.left + parseFloat(style.paddingLeft),
                    right: box.right - parseFloat(style.paddingRight),
                };
            };
            const signature = document
                .querySelector('header a')!
                .getBoundingClientRect();
            const row = document
                .querySelector('header > div')!
                .getBoundingClientRect();

            return {
                header: { left: signature.left, right: row.right },
                crumb: inner(
                    document.querySelector('nav[aria-label="Breadcrumb"]'),
                ),
                article: inner(document.querySelector('main article')),
                related: inner(
                    document.querySelector(
                        'section[aria-labelledby="related-title"]',
                    ),
                ),
                sideways:
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            };
        });

    // An ordinary desktop: the page's own padding from each edge, as ever.
    for (const width of [1366, 1680]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto('/artwork/heron-at-first-light');
        await settle(page);
        const at = await boxes();

        for (const part of [at.crumb, at.article, at.related]) {
            expect(part).toEqual({ left: 80, right: width - 80 });
        }
    }

    // Very wide: breadcrumb, piece and related pieces start under the
    // signature and end under the header's last link.
    for (const width of [2560, 3440]) {
        await page.setViewportSize({ width, height: 1200 });
        await page.goto('/artwork/heron-at-first-light');
        await settle(page);
        const at = await boxes();

        expect(at.sideways).toBe(0);
        expect(at.header.right - at.header.left).toBeCloseTo(1664, 0);

        for (const part of [at.crumb, at.article, at.related]) {
            expect(part.left).toBeCloseTo(at.header.left, 0);
            expect(part.right).toBeCloseTo(at.header.right, 0);
        }
    }
});

test('on a phone four views share one line; in the line of related pieces the pictures stand on one line', async ({
    page,
}) => {
    for (const width of [320, 390]) {
        await page.setViewportSize({ width, height: 800 });
        await page.goto('/artwork/painted-ostrich-egg');
        await settle(page);
        const views = page
            .getByRole('radiogroup', { name: 'Views of this piece' })
            .getByRole('radio');
        await expect(views).toHaveCount(4);
        const places = await views.evaluateAll((buttons) =>
            buttons.map((button) => {
                const box = button.getBoundingClientRect();

                return { top: Math.round(box.top), right: box.right };
            }),
        );

        expect(new Set(places.map((at) => at.top)).size).toBe(1);
        expect(Math.max(...places.map((at) => at.right))).toBeLessThanOrEqual(
            width,
        );
    }

    // Four related pieces in a line: whatever their shapes and however
    // far a title runs, the pictures' lower edges are level and so are the
    // first lines of the titles.
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/artwork/heron-at-first-light');
    await settle(page);
    const cards = page.locator('section[aria-labelledby="related-title"] li');
    await expect(cards).toHaveCount(4);
    await cards.last().scrollIntoViewIfNeeded();
    await settle(page);
    // One title made to run to a second line.
    await cards
        .first()
        .locator('figcaption span')
        .first()
        .evaluate((title) => {
            title.textContent =
                'A title long enough to run on to a second line of its card';
        });
    const edges = await cards.evaluateAll((items) =>
        items.map((item) => ({
            picture: Math.round(
                item.querySelector('img')!.getBoundingClientRect().bottom,
            ),
            words: Math.round(
                item.querySelector('figcaption')!.getBoundingClientRect().top,
            ),
            height: Math.round(
                item.querySelector('img')!.getBoundingClientRect().height,
            ),
        })),
    );

    // The sample stones are of several shapes: the test means something.
    expect(new Set(edges.map((edge) => edge.height)).size).toBeGreaterThan(1);
    expect(new Set(edges.map((edge) => edge.picture)).size).toBe(1);
    expect(new Set(edges.map((edge) => edge.words)).size).toBe(1);
});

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
    await expect(page.getByRole('radio')).toHaveText(['View 1', 'View 2']);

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
