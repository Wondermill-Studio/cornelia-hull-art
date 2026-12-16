import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { accessibilityFindings } from './a11y-support';
import { pressMorePieces, whole } from './public-support';
import { settle, themed, themes, watchForProblems } from './support';

/**
 * A piece's photographs inside its gallery tile (tile-photos.tsx), with
 * the sample pieces (public.setup.ts). Among the painted objects:
 * "Painted Ostrich Egg" has four photographs (Front, Reverse, Top,
 * Detail), "Garden Gnome Teapot" two without names, "Sand Dollar Sea" one.
 * "Sleeping Fox", a stone, has two and a third that is only staged.
 */

const objects = '/gallery?collection=painted-objects';
const egg = 'Painted Ostrich Egg';
const teapot = 'Garden Gnome Teapot';

type Tile = {
    tile: Locator;
    link: Locator;
    frame: Locator;
    dots: Locator;
    dot: (position: number) => Locator;
};

function tileOf(page: Page, title: string): Tile {
    const dots = page.getByRole('group', { name: `Photos of ${title}` });
    const tile = page
        .locator('main ul[aria-label^="Pieces"] > li')
        .filter({ has: dots });

    return {
        tile,
        link: tile.getByRole('link'),
        frame: tile.locator('[data-photo-frame]'),
        dots,
        dot: (position) =>
            dots.getByRole('button', {
                name: new RegExp(`^Photo ${position} of \\d+`),
            }),
    };
}

/** Which photograph the tile shows, from 1. */
async function expectShown(tile: Tile, position: number): Promise<void> {
    await expect(tile.frame).toHaveAttribute(
        'data-photo-shown',
        String(position),
    );
    await expect(tile.dots.locator('[aria-current="true"]')).toHaveCount(1);
    await expect(tile.dot(position)).toHaveAttribute('aria-current', 'true');
}

/** The folder of a photograph's public files, from one of their addresses. */
function photoOf(url: string): string | null {
    return /\/photos\/([^/]+)\/[^/]+$/.exec(url)?.[1] ?? null;
}

/** Every photograph asked for from now on, by its folder. */
function watchPhotos(page: Page): { asked: string[] } {
    const seen = { asked: [] as string[] };

    page.on('request', (request) => {
        const photo = photoOf(request.url());

        if (photo !== null) {
            seen.asked.push(photo);
        }
    });

    return seen;
}

/** The photographs the tiles show at rest: each tile's own first. */
function firstPhotos(page: Page): Promise<string[]> {
    return page.evaluate(() =>
        Array.from(
            document.querySelectorAll<HTMLImageElement>(
                'main ul[aria-label^="Pieces"] > li img',
            ),
            (image) =>
                /\/photos\/([^/]+)\/[^/]+$/.exec(
                    image.currentSrc || image.src,
                )?.[1] ?? '',
        ),
    );
}

async function open(page: Page, path = objects): Promise<void> {
    await page.goto(path);
    await settle(page);
    await whole(page);
}

/**
 * Longer than a pointer may rest before it is let go and still count as
 * flicked (`flickWithin` in tile-photos.tsx): after it, only how far the
 * drag went decides.
 */
const rested = 200;

/**
 * A drag with the mouse from one part of the frame's width to another (0
 * the left edge, 1 the right), through any places between, let go after a
 * rest so that its distance decides and not its speed.
 */
async function dragAcross(
    page: Page,
    frame: Locator,
    from: number,
    ...to: number[]
): Promise<void> {
    await dragTo(page, frame, from, ...to);
    await page.waitForTimeout(rested);
    await page.mouse.up();
}

/** The same drag, with the button still down at the end of it. */
async function dragTo(
    page: Page,
    frame: Locator,
    from: number,
    ...to: number[]
): Promise<void> {
    const box = (await frame.boundingBox())!;
    const y = box.y + box.height / 2;

    await page.mouse.move(box.x + box.width * from, y);
    await page.mouse.down();

    for (const place of to) {
        await page.mouse.move(box.x + box.width * place, y + 4, { steps: 6 });
    }
}

/**
 * The photograph coming in over the one on show, if any: which it is
 * (from 1), the side it comes from, how far it has crossed the frame (0
 * to 1), and how many pictures the frame holds.
 */
function reveal(frame: Locator): Promise<{
    coming: number | null;
    side: string | null;
    crossed: number;
    pictures: number;
    layers: number;
}> {
    return frame.evaluate((element: HTMLElement) => {
        const layers = element.querySelectorAll<HTMLElement>('.photo-reveal');

        return {
            coming: element.dataset.photoComing
                ? Number(element.dataset.photoComing)
                : null,
            side: layers[0]?.dataset.photoReveal ?? null,
            crossed: Number(
                element.style.getPropertyValue('--photo-reveal') || 0,
            ),
            pictures: element.querySelectorAll('img').length,
            layers: layers.length,
        };
    });
}

/** Nothing is coming in, and nothing is left over from a sweep. */
async function expectAtRest(tile: Tile, pictures: number): Promise<void> {
    await expect
        .poll(() => reveal(tile.frame))
        .toEqual({
            coming: null,
            side: null,
            crossed: 0,
            pictures,
            layers: 0,
        });
}

/**
 * A finger drawn across the page, as the browser's own touch input. It is
 * lifted at the end (after a rest, so that distance decides and not
 * speed), or the browser takes the touch away (`cancel`).
 */
async function swipe(
    page: Page,
    from: { x: number; y: number },
    to: { x: number; y: number },
    end: 'lift' | 'cancel' = 'lift',
): Promise<void> {
    const client = await page.context().newCDPSession(page);
    const steps = 8;

    await client.send('Input.dispatchTouchEvent', {
        type: 'touchStart',
        touchPoints: [from],
    });

    for (let step = 1; step <= steps; step++) {
        await client.send('Input.dispatchTouchEvent', {
            type: 'touchMove',
            touchPoints: [
                {
                    x: from.x + ((to.x - from.x) * step) / steps,
                    y: from.y + ((to.y - from.y) * step) / steps,
                },
            ],
        });
        await page.waitForTimeout(16);
    }

    await page.waitForTimeout(rested);
    await client.send('Input.dispatchTouchEvent', {
        type: end === 'lift' ? 'touchEnd' : 'touchCancel',
        touchPoints: [],
    });
    await client.detach();
}

test('only a piece with several photographs has dots, small ones with room to press', async ({
    page,
}) => {
    const problems = watchForProblems(page);
    await open(page);

    const four = tileOf(page, egg);
    const two = tileOf(page, teapot);

    await expect(four.dots.getByRole('button')).toHaveCount(4);
    // Her working labels (Front, Reverse, Top, Detail) are not said: a dot
    // is numbered, and adds the caption she wrote for visitors, which only
    // the fourth has.
    await expect(four.dot(1)).toHaveAccessibleName('Photo 1 of 4');
    await expect(four.dot(2)).toHaveAccessibleName('Photo 2 of 4');
    await expect(four.dot(4)).toHaveAccessibleName(
        'Photo 4 of 4, A closer look at the feathers',
    );
    await expectShown(four, 1);
    // No labels and no captions: numbered only, the same.
    await expect(two.dots.getByRole('button')).toHaveCount(2);
    await expect(two.dot(2)).toHaveAccessibleName('Photo 2 of 2');
    // One photograph: no dots.
    await expect(
        page.getByRole('group', { name: 'Photos of Sand Dollar Sea' }),
    ).toHaveCount(0);
    await expect(
        page.getByRole('link', { name: /Sand Dollar Sea/ }),
    ).toBeVisible();

    // A tile is still one link, and the dots are not inside it.
    await expect(four.link).toHaveCount(1);
    await expect(four.link.getByRole('button')).toHaveCount(0);
    const tiles = await page
        .locator('main ul[aria-label^="Pieces"] > li')
        .count();
    await expect(
        page.locator('main ul[aria-label^="Pieces"] a[href]'),
    ).toHaveCount(tiles);

    // Each dot: 6 pixels to see, 24 to press; the chosen one ringed, 12
    // across; the row centred at the foot of the picture, inside it.
    const frame = (await four.frame.boundingBox())!;
    const measured = await four.dots.getByRole('button').evaluateAll((dots) =>
        dots.map((dot) => {
            const box = dot.getBoundingClientRect();
            const seen = getComputedStyle(dot, '::before');
            const ring = getComputedStyle(dot, '::after');

            return {
                x: box.x,
                y: box.y,
                width: box.width,
                height: box.height,
                dot: [seen.width, seen.height, seen.borderRadius],
                colour: seen.backgroundColor,
                ring:
                    ring.content === 'none'
                        ? null
                        : [ring.width, ring.borderTopWidth, ring.borderColor],
            };
        }),
    );

    for (const dot of measured) {
        expect(dot.width).toBe(24);
        expect(dot.height).toBe(24);
        expect(dot.dot.slice(0, 2)).toEqual(['7px', '7px']);
        expect(dot.y).toBeGreaterThanOrEqual(frame.y);
        expect(dot.y + dot.height).toBeLessThanOrEqual(
            frame.y + frame.height + 0.5,
        );
        expect(dot.y + dot.height).toBeGreaterThan(frame.y + frame.height - 8);
    }

    // Light with the theme's hue (its default is a light one): the chosen
    // one nearly solid and ringed with the same, the others seen through.
    const alpha = (colour: string) =>
        Number(/rgba\(232, 241, 237, ([\d.]+)\)/.exec(colour)?.[1] ?? NaN);
    expect(alpha(measured[0].colour)).toBeGreaterThan(0.9);
    expect(measured[0].ring?.[0]).toBe('15px');
    expect(measured[0].ring?.[2]).toBe(measured[0].colour);
    for (const dot of measured.slice(1)) {
        expect(alpha(dot.colour)).toBeLessThan(0.75);
    }
    expect(measured.slice(1).map((dot) => dot.ring)).toEqual([
        null,
        null,
        null,
    ]);
    const middle =
        (measured[0].x + measured[3].x + measured[3].width) / 2 -
        (frame.x + frame.width / 2);
    expect(Math.abs(middle)).toBeLessThanOrEqual(1);
    expect(measured[0].x).toBeGreaterThanOrEqual(frame.x);
    expect(measured[3].x + measured[3].width).toBeLessThanOrEqual(
        frame.x + frame.width,
    );

    expect(problems).toEqual([]);
});

test('a staged photograph is not among a tile’s photographs', async ({
    page,
}) => {
    await open(page, '/gallery?collection=stones&subject=animals-and-pets');

    const fox = tileOf(page, 'Sleeping Fox');
    await expect(fox.dots.getByRole('button')).toHaveCount(2);
    await expect(fox.dot(2)).toHaveAccessibleName('Photo 2 of 2');
});

test('no other photograph is fetched until a visitor shows interest; a dot shows its photograph in the same frame without leaving the gallery', async ({
    page,
    isMobile,
}) => {
    const problems = watchForProblems(page);
    const photos = watchPhotos(page);
    await open(page);

    const four = tileOf(page, egg);
    await four.tile.scrollIntoViewIfNeeded();
    await expect
        .poll(() =>
            four.frame
                .locator('img')
                .evaluate(
                    (image: HTMLImageElement) =>
                        image.complete && image.naturalWidth > 0,
                ),
        )
        .toBe(true);
    // Time for anything that was going to be fetched unasked.
    await page.waitForTimeout(500);

    const firsts = await firstPhotos(page);
    const others = () => [
        ...new Set(photos.asked.filter((photo) => !firsts.includes(photo))),
    ];
    expect(firsts).toContain(photos.asked[0]);
    expect(others()).toEqual([]);
    await expect(four.frame.locator('img')).toHaveCount(1);

    const address = page.url();
    const before = await four.tile.boundingBox();
    const frameBefore = await four.frame.boundingBox();
    const firstAlt = await four.frame
        .locator('img')
        .first()
        .getAttribute('alt');
    expect(firstAlt).not.toBe('');

    if (!isMobile) {
        // The pointer resting on the tile: the next and the previous.
        await four.frame.hover();
        await expect.poll(() => others().length).toBe(2);
        await page.waitForTimeout(300);
        expect(others().length).toBe(2);
    }

    // A finger on the phone, where no pointer rests on anything.
    const press = (dot: Locator) => (isMobile ? dot.tap() : dot.click());

    await press(four.dot(2));
    await expectShown(four, 2);
    expect(page.url()).toBe(address);

    // The photograph covers the first one's frame: same place, same size,
    // cut to fit, with its own words.
    const second = four.frame.locator('img:not([alt=""])');
    await expect(second).toHaveCount(1);
    await expect(second).not.toHaveAttribute('alt', firstAlt ?? '');
    await expect(second).toHaveCSS('object-fit', 'cover');
    await expect
        .poll(() =>
            second.evaluate(
                (image: HTMLImageElement) =>
                    image.complete && image.naturalWidth > 0,
            ),
        )
        .toBe(true);
    expect(await second.boundingBox()).toEqual(frameBefore);
    expect(await four.frame.boundingBox()).toEqual(frameBefore);
    expect(await four.tile.boundingBox()).toEqual(before);
    // The first stays underneath, holding the shape, and says nothing.
    await expect(four.frame.locator('img').first()).toHaveAttribute('alt', '');
    // The link is named by the photograph on show and the piece.
    await expect(four.link).toHaveAccessibleName(/Painted Ostrich Egg/);

    // Fetched: the one chosen and its neighbours, each once.
    await expect.poll(() => others().length).toBe(isMobile ? 2 : 3);
    const fetched = photos.asked.filter((photo) => !firsts.includes(photo));
    expect(fetched.length).toBe(new Set(fetched).size);

    // Through the rest and round to the first; the tile never changes size.
    await press(four.dot(4));
    await expectShown(four, 4);
    expect(await four.tile.boundingBox()).toEqual(before);
    await press(four.dot(1));
    await expectShown(four, 1);
    await expect(four.frame.locator('img').first()).toHaveAttribute(
        'alt',
        firstAlt ?? '',
    );
    expect(await four.tile.boundingBox()).toEqual(before);
    expect(page.url()).toBe(address);
    // Every photograph of the piece, and no other piece's.
    expect(others().length).toBe(3);

    expect(problems).toEqual([]);
});

test('dragging sideways with the mouse goes round the photographs and is not a click; a click still opens the piece', async ({
    page,
}) => {
    // Eleven drags, each drawn step by step and left to rest. Where the
    // browser paints without a graphics card every step of a drag costs a
    // repaint of the frame, more the larger the window: about 23 seconds on
    // the desktop project by itself and 35 beside seven other workers.
    test.setTimeout(90_000);

    const problems = watchForProblems(page);
    await open(page);

    const four = tileOf(page, egg);
    await four.tile.scrollIntoViewIfNeeded();
    const address = page.url();

    // To the left: the next.
    await dragAcross(page, four.frame, 0.7, 0.3);
    await expectShown(four, 2);
    // To the right: back, and again round to the last.
    await dragAcross(page, four.frame, 0.3, 0.7);
    await expectShown(four, 1);
    await dragAcross(page, four.frame, 0.3, 0.7);
    await expectShown(four, 4);
    // To the left from the last: round to the first.
    await dragAcross(page, four.frame, 0.7, 0.3);
    await expectShown(four, 1);
    // One step for a drag, however long, even past the tile's edge.
    await dragAcross(page, four.frame, 0.9, -0.2);
    await expectShown(four, 2);
    await expectAtRest(four, 2);

    // Not far enough (a fifth of the frame, of the three tenths asked):
    // the photograph on show comes back, and the link is not followed.
    await dragAcross(page, four.frame, 0.6, 0.4);
    await expectAtRest(four, 2);
    await expectShown(four, 2);
    // Out and back to where it began: the same.
    await dragAcross(page, four.frame, 0.7, 0.2, 0.7);
    await expectAtRest(four, 2);
    await expectShown(four, 2);
    // Out to the left, then back through the start and on to the right:
    // the previous, not the next.
    await dragAcross(page, four.frame, 0.5, 0.2, 0.9);
    await expectShown(four, 1);
    await dragAcross(page, four.frame, 0.7, 0.3);
    await expectShown(four, 2);
    expect(page.url()).toBe(address);
    // Still the gallery, and nothing was selected or carried off.
    await page.waitForTimeout(300);
    expect(page.url()).toBe(address);
    expect(await page.evaluate(() => String(window.getSelection()))).toBe('');
    await whole(page);

    // A drag that is mostly up and down changes nothing.
    const box = (await four.frame.boundingBox())!;
    await page.mouse.move(box.x + box.width / 2, box.y + box.height * 0.3);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width / 2 + 8, box.y + box.height * 0.8, {
        steps: 5,
    });
    await page.mouse.move(box.x + box.width / 2, box.y + box.height * 0.3, {
        steps: 5,
    });
    // Released outside the tile, so that no click follows.
    await page.mouse.move(2, box.y + box.height * 0.3);
    await page.mouse.up();
    await expectShown(four, 2);
    expect(page.url()).toBe(address);

    // An ordinary click on the picture opens the piece.
    await four.frame.click();
    await expect(page).toHaveURL(/\/artwork\/painted-ostrich-egg/);
    await whole(page);
    await expect(
        page.getByRole('heading', { level: 1, name: egg }),
    ).toBeVisible();

    expect(problems).toEqual([]);
});

test('a sideways drag across a tile with one photograph is not a click either; a click and the keyboard still open the piece', async ({
    page,
}) => {
    const problems = watchForProblems(page);
    await open(page);

    const tile = page
        .locator('main ul[aria-label^="Pieces"] > li')
        .filter({ hasText: 'Sand Dollar Sea' });
    const link = tile.getByRole('link');
    const picture = link.locator('img');
    await expect(picture).toHaveCount(1);
    await expect(tile.getByRole('group')).toHaveCount(0);
    await tile.scrollIntoViewIfNeeded();
    const address = page.url();
    const stayed = async () => {
        // Long enough for a visit to have begun.
        await page.waitForTimeout(300);
        expect(page.url()).toBe(address);
    };

    // Sideways, further than the ten pixels that make a drag: the piece
    // does not open, as on a tile with several photographs.
    await dragAcross(page, picture, 0.7, 0.3);
    await stayed();
    // Also when it is taken back to where it began.
    await dragAcross(page, picture, 0.5, 0.2, 0.5);
    await stayed();

    // A drag let go outside the tile costs the next press nothing: the
    // keyboard opens the piece.
    const box = (await picture.boundingBox())!;
    await dragTo(page, picture, 0.6, 0.3);
    await page.mouse.move(2, box.y + box.height / 2);
    await page.mouse.up();
    await stayed();
    await link.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/artwork\/sand-dollar-sea/);
    await page.goBack();
    await settle(page);
    await whole(page);
    await tile.scrollIntoViewIfNeeded();

    // Nor a press on the tile's name, where no drag can begin.
    const again = (await picture.boundingBox())!;
    await dragTo(page, picture, 0.6, 0.3);
    await page.mouse.move(2, again.y + again.height / 2);
    await page.mouse.up();
    await stayed();
    await tile.locator('[data-tile-title]').click();
    await expect(page).toHaveURL(/\/artwork\/sand-dollar-sea/);
    await page.goBack();
    await settle(page);
    await whole(page);
    await tile.scrollIntoViewIfNeeded();

    // A press that moves a few pixels is still a click.
    const now = (await picture.boundingBox())!;
    await page.mouse.move(now.x + now.width / 2, now.y + now.height / 2);
    await page.mouse.down();
    await page.mouse.move(
        now.x + now.width / 2 + 5,
        now.y + now.height / 2 + 2,
        { steps: 3 },
    );
    await page.mouse.up();
    await expect(page).toHaveURL(/\/artwork\/sand-dollar-sea/);
    await whole(page);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Sand Dollar Sea' }),
    ).toBeVisible();

    expect(problems).toEqual([]);
});

test('a finger drawn sideways changes the photograph; up and down it scrolls the page; a tap opens the piece', async ({
    page,
    browserName,
    hasTouch,
}) => {
    test.skip(!hasTouch, 'the phone has the touch screen');
    test.skip(
        browserName !== 'chromium',
        'the finger is drawn through Chromium’s own input',
    );

    const problems = watchForProblems(page);
    await open(page);

    const four = tileOf(page, egg);
    await four.tile.scrollIntoViewIfNeeded();
    await expect(four.frame).toHaveCSS('touch-action', 'pan-y pinch-zoom');
    const address = page.url();
    const centre = async () => {
        const box = (await four.frame.boundingBox())!;

        return { box, x: box.x + box.width / 2, y: box.y + box.height / 2 };
    };

    // To the left: the next. To the right: back, then round to the last.
    let at = await centre();
    await swipe(page, { x: at.x + 50, y: at.y }, { x: at.x - 50, y: at.y + 6 });
    await expectShown(four, 2);
    await swipe(page, { x: at.x - 50, y: at.y }, { x: at.x + 50, y: at.y - 6 });
    await expectShown(four, 1);
    await swipe(page, { x: at.x - 50, y: at.y }, { x: at.x + 50, y: at.y });
    await expectShown(four, 4);
    expect(page.url()).toBe(address);

    // Not far enough (a fifth of the frame): it comes back.
    const fifth = at.box.width / 5;
    await swipe(
        page,
        { x: at.x + fifth / 2, y: at.y },
        { x: at.x - fifth / 2, y: at.y },
    );
    await expectAtRest(four, 2);
    await expectShown(four, 4);
    // Far enough, but the browser takes the touch away: it comes back.
    await swipe(
        page,
        { x: at.x + 50, y: at.y },
        { x: at.x - 50, y: at.y },
        'cancel',
    );
    await expectAtRest(four, 2);
    await expectShown(four, 4);
    expect(page.url()).toBe(address);

    // Up the page, starting on the picture: the page scrolls, the
    // photograph stays.
    const scrolled = await page.evaluate(() => window.scrollY);
    at = await centre();
    await swipe(
        page,
        { x: at.x, y: at.y + 40 },
        { x: at.x + 5, y: at.y - 140 },
    );
    await expect
        .poll(() => page.evaluate(() => window.scrollY))
        .toBeGreaterThan(scrolled + 60);
    await expectShown(four, 4);
    expect(page.url()).toBe(address);

    // A tap is still the link.
    await four.tile.scrollIntoViewIfNeeded();
    await four.frame.tap();
    await expect(page).toHaveURL(/\/artwork\/painted-ostrich-egg/);
    await whole(page);

    expect(problems).toEqual([]);
});

test('the dots are one stop for the keyboard: arrows go round, Home and End to the ends', async ({
    page,
}) => {
    const problems = watchForProblems(page);
    await open(page);

    const four = tileOf(page, egg);
    const address = page.url();

    // After the tile's link, the chosen dot; after it, the next tile.
    await four.link.focus();
    await page.keyboard.press('Tab');
    await expect(four.dot(1)).toBeFocused();
    await expect(four.dots.locator('[tabindex="0"]')).toHaveCount(1);

    await page.keyboard.press('ArrowRight');
    await expectShown(four, 2);
    await expect(four.dot(2)).toBeFocused();
    await page.keyboard.press('ArrowLeft');
    await page.keyboard.press('ArrowLeft');
    await expectShown(four, 4);
    await expect(four.dot(4)).toBeFocused();
    await page.keyboard.press('ArrowRight');
    await expectShown(four, 1);
    await expect(four.dot(1)).toBeFocused();
    await page.keyboard.press('End');
    await expectShown(four, 4);
    await page.keyboard.press('Home');
    await expectShown(four, 1);
    await page.keyboard.press('ArrowRight');
    await page.keyboard.press('ArrowRight');
    await expectShown(four, 3);
    await expect(four.dot(3)).toBeFocused();
    // Seen to be focused: a ring round the whole button, in the dots'
    // own dark on their own light disc, whatever the theme's ring colour
    // and whatever the photograph (the dark theme's gold ring was faint
    // here).
    await expect(four.dot(3)).toHaveCSS('outline-style', 'solid');
    await expect(four.dot(3)).toHaveCSS('outline-width', '2px');
    expect(
        await four.dot(3).evaluate((dot) => {
            const style = getComputedStyle(dot);
            const own = getComputedStyle(dot, '::before').backgroundColor;

            return style.outlineColor === own;
        }),
    ).toBe(true);
    await expect(four.dots.locator('[tabindex="0"]')).toHaveCount(1);
    expect(page.url()).toBe(address);

    // One stop: Tab leaves the row, Shift+Tab comes back to the chosen dot
    // and then to the tile's link.
    await page.keyboard.press('Tab');
    await expect(four.dots.locator(':focus')).toHaveCount(0);
    await page.keyboard.press('Shift+Tab');
    await expect(four.dot(3)).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await expect(four.link).toBeFocused();

    // Enter on a dot chooses it; Enter on the link opens the piece.
    await four.dot(3).focus();
    await page.keyboard.press('Enter');
    await expectShown(four, 3);
    expect(page.url()).toBe(address);
    await four.link.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/artwork\/painted-ostrich-egg/);
    await whole(page);

    expect(problems).toEqual([]);
});

test('each tile keeps its own photograph, also when more pieces arrive', async ({
    page,
}) => {
    const problems = watchForProblems(page);
    await open(page);

    const four = tileOf(page, egg);
    const two = tileOf(page, teapot);

    await four.dot(3).click();
    await expectShown(four, 3);
    await expectShown(two, 1);
    await two.dot(2).click();
    await expectShown(two, 2);
    await expectShown(four, 3);
    await dragAcross(page, two.frame, 0.7, 0.3);
    await expectShown(two, 1);
    await expectShown(four, 3);

    // The whole gallery: a tile of the first batch, then the second batch.
    await open(page, '/gallery');
    const group = page.getByRole('group', { name: /^Photos of / }).first();
    const title = ((await group.getAttribute('aria-label')) ?? '').replace(
        'Photos of ',
        '',
    );
    const early = tileOf(page, title);
    await early.dot(2).click();
    await expectShown(early, 2);
    const place = await early.tile.evaluate((tile: HTMLElement) => [
        tile.style.top,
        tile.style.left,
    ]);
    const shown = await page
        .locator('main ul[aria-label^="Pieces"] > li')
        .count();

    await pressMorePieces(page);
    await expect
        .poll(() => page.locator('main ul[aria-label^="Pieces"] > li').count())
        .toBeGreaterThan(shown);
    await expectShown(early, 2);
    expect(
        await early.tile.evaluate((tile: HTMLElement) => [
            tile.style.top,
            tile.style.left,
        ]),
    ).toEqual(place);

    expect(problems).toEqual([]);
});

test('a drag draws the next photograph in from the right and the previous from the left, as far as the pointer has gone', async ({
    page,
}) => {
    const problems = watchForProblems(page);
    await open(page);

    const four = tileOf(page, egg);
    await four.tile.scrollIntoViewIfNeeded();
    const address = page.url();
    const before = await four.tile.boundingBox();
    // The neighbours, fetched while the pointer rests on the tile.
    await four.frame.hover();
    await page.waitForTimeout(600);

    // Half the frame to the left: the second, half way across, from the
    // right; the first is still on show under it and its dot is current.
    await dragTo(page, four.frame, 0.8, 0.3);
    await expect.poll(async () => (await reveal(four.frame)).coming).toBe(2);
    let now = await reveal(four.frame);
    expect(now.side).toBe('next');
    expect(now.crossed).toBeCloseTo(0.5, 1);
    expect(now.pictures).toBe(2);
    expect(now.layers).toBe(1);
    await expectShown(four, 1);
    // Seen through a mask, over the whole frame, cut to cover it; it says
    // nothing while the first is the one on show.
    const coming = four.frame.locator('.photo-reveal');
    await expect(coming).toHaveAttribute('alt', '');
    await expect(coming).toHaveCSS('object-fit', 'cover');
    expect(
        await coming.evaluate((image) => getComputedStyle(image).maskImage),
    ).toContain('linear-gradient');
    expect(await coming.boundingBox()).toEqual(await four.frame.boundingBox());
    expect(await four.tile.boundingBox()).toEqual(before);

    // Back through where it began and on to the right: the last, from the
    // left. Never more than the one coming in over the one on show.
    const box = (await four.frame.boundingBox())!;
    await page.mouse.move(box.x + box.width * 1.2, box.y + box.height / 2 + 4, {
        steps: 8,
    });
    await expect.poll(async () => (await reveal(four.frame)).coming).toBe(4);
    now = await reveal(four.frame);
    expect(now.side).toBe('previous');
    expect(now.crossed).toBeCloseTo(0.4, 1);
    expect(now.pictures).toBe(2);
    expect(now.layers).toBe(1);
    await expectShown(four, 1);

    // Let go there, far enough: its dot at once, and it finishes coming in.
    await page.waitForTimeout(rested);
    await page.mouse.up();
    await expect(four.dot(4)).toHaveAttribute('aria-current', 'true');
    await expectShown(four, 4);
    await expectAtRest(four, 2);
    await expect(four.frame.locator('img:not([alt=""])')).toHaveCount(1);
    expect(await four.tile.boundingBox()).toEqual(before);
    expect(page.url()).toBe(address);

    expect(problems).toEqual([]);
});

test('a dot or a key sweeps its photograph in by the motion tokens, and a sweep under way is finished when another begins', async ({
    page,
}) => {
    await open(page);

    const four = tileOf(page, egg);
    await four.tile.scrollIntoViewIfNeeded();
    await four.dot(2).click();
    await expectShown(four, 2);
    await expectAtRest(four, 2);

    // The third comes in over the second, from the right, and takes time.
    const token = await page.evaluate(() =>
        getComputedStyle(document.documentElement)
            .getPropertyValue('--motion-duration-slow')
            .trim(),
    );
    const milliseconds = (time: string) =>
        Number.parseFloat(time) * (time.endsWith('ms') ? 1 : 1000);
    expect(milliseconds(token)).toBeGreaterThan(0);

    // Every amount the frame is given while the photograph comes in, as
    // it is written (a watch on the frame's style), not as this test
    // happens to look: headless WebKit in the test container may draw
    // only three or four frames in the whole sweep, so a look once a
    // frame can see it at its start and its end only.
    const seen = four.frame.evaluate(
        (element: HTMLElement) =>
            new Promise<{ between: boolean; side: string | null; ms: number }>(
                (done) => {
                    const began = performance.now();
                    // When the photograph coming in was first seen: the
                    // sweep is timed from there, not from the press, so
                    // that neither the press nor the photograph's arrival
                    // is counted as part of it.
                    let appeared = began;
                    let between = false;
                    let side: string | null = null;
                    let started = false;

                    const look = () => {
                        const layer =
                            element.querySelector<HTMLElement>('.photo-reveal');
                        const crossed = Number(
                            element.style.getPropertyValue('--photo-reveal') ||
                                0,
                        );

                        if (layer) {
                            if (!started) {
                                appeared = performance.now();
                            }

                            started = true;
                            side = layer.dataset.photoReveal ?? null;
                            // Part of the way across: drawn over the one on
                            // show, not put in its place at once.
                            between ||= crossed > 0 && crossed < 1;
                        }

                        if (
                            (started && !layer) ||
                            performance.now() - began > 3000
                        ) {
                            watch.disconnect();
                            done({
                                between,
                                side,
                                ms: performance.now() - appeared,
                            });

                            return true;
                        }

                        return false;
                    };

                    const watch = new MutationObserver(() => {
                        look();
                    });
                    watch.observe(element, {
                        attributes: true,
                        attributeFilter: ['style'],
                        childList: true,
                        subtree: true,
                    });

                    // And once a frame, for the end and the time limit.
                    const tick = () => {
                        if (!look()) {
                            requestAnimationFrame(tick);
                        }
                    };

                    tick();
                },
            ),
    );
    await four.dot(3).click();
    const sweep = await seen;
    expect(sweep.side).toBe('next');
    expect(sweep.between).toBe(true);
    // About the token's length; never several of them.
    expect(sweep.ms).toBeGreaterThan(milliseconds(token) / 2);
    expect(sweep.ms).toBeLessThan(milliseconds(token) * 3);
    await expectShown(four, 3);
    await expectAtRest(four, 2);

    // An earlier photograph comes from the left.
    await four.dot(2).click();
    await expect
        .poll(async () => (await reveal(four.frame)).side)
        .toBe('previous');
    // Another chosen before it is in: never three pictures over the first.
    await four.dot(4).click();
    expect((await reveal(four.frame)).layers).toBeLessThanOrEqual(1);
    expect((await reveal(four.frame)).pictures).toBeLessThanOrEqual(3);
    await expectShown(four, 4);
    await expectAtRest(four, 2);

    // Round the end by key: the first comes from the right, as a step on.
    await four.dot(4).focus();
    await page.keyboard.press('ArrowRight');
    await expect(four.dot(1)).toHaveAttribute('aria-current', 'true');
    await expectShown(four, 1);
    // Back to the first: nothing is left over it.
    await expectAtRest(four, 1);

    // A drag begun while a sweep is under way: the sweep is finished, and
    // the drag goes on from its photograph.
    await four.dot(2).click();
    await dragAcross(page, four.frame, 0.8, 0.3);
    await expectShown(four, 3);
    await expectAtRest(four, 2);
});

test('nothing sweeps for a visitor who asks for less motion: a drag far enough, a dot and a key change the photograph at once', async ({
    page,
}) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await open(page);

    const four = tileOf(page, egg);
    await four.tile.scrollIntoViewIfNeeded();
    const address = page.url();
    const animations = () =>
        four.frame.evaluate(
            (frame) => frame.getAnimations({ subtree: true }).length,
        );

    // During the drag nothing comes in.
    await dragTo(page, four.frame, 0.8, 0.3);
    await page.waitForTimeout(400);
    expect(await reveal(four.frame)).toEqual({
        coming: null,
        side: null,
        crossed: 0,
        pictures: 1,
        layers: 0,
    });
    await expectShown(four, 1);
    // Let go: the next, with nothing in between.
    await page.waitForTimeout(rested);
    await page.mouse.up();
    await expectShown(four, 2);
    await expectAtRest(four, 2);
    expect(await animations()).toBe(0);
    // Not far enough: no change.
    await dragAcross(page, four.frame, 0.6, 0.4);
    await expectShown(four, 2);
    expect(page.url()).toBe(address);

    await four.dot(4).click();
    await expectShown(four, 4);
    await expectAtRest(four, 2);
    expect(await animations()).toBe(0);
    await four.dot(4).focus();
    await page.keyboard.press('ArrowRight');
    await expectShown(four, 1);
    await expectAtRest(four, 1);
    expect(await animations()).toBe(0);
    expect(page.url()).toBe(address);
});

test('a drag begun before the next photograph has arrived shows nothing broken: it joins the drag when it comes, or is swept in after the drag was let go', async ({
    page,
    isMobile,
}) => {
    test.skip(isMobile, 'the drag is drawn with the mouse');

    const problems = watchForProblems(page);
    await open(page);

    // Every photograph but the first of each tile is held until the test
    // lets it through. (It was held for 1.2 seconds, which a loaded whole
    // run outlasted twice before the test looked, on 11 December 2026.)
    const firsts = await firstPhotos(page);
    let holding = true;
    const held: (() => void)[] = [];
    const letThrough = () => held.splice(0).forEach((done) => done());
    await page.route('**/photos/**', async (route) => {
        if (holding && !firsts.includes(photoOf(route.request().url()) ?? '')) {
            await new Promise<void>((done) => held.push(done));
        }

        await route.continue();
    });

    const four = tileOf(page, egg);
    const two = tileOf(page, teapot);
    await four.tile.scrollIntoViewIfNeeded();
    const address = page.url();
    const before = await four.tile.boundingBox();
    const drawn = (frame: Locator) =>
        frame.evaluate((element) =>
            Array.from(element.querySelectorAll('img')).every(
                (image) => image.complete && image.naturalWidth > 0,
            ),
        );

    // Held half way across before anything has arrived: the first, alone
    // and whole.
    const box = (await four.frame.boundingBox())!;
    const y = box.y + box.height / 2;
    await page.mouse.move(box.x + box.width * 0.8, y);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.3, y, { steps: 3 });
    expect((await reveal(four.frame)).pictures).toBe(1);
    expect(await drawn(four.frame)).toBe(true);
    await expectShown(four, 1);
    // It arrives: it joins the drag where the pointer is, decoded.
    letThrough();
    await expect
        .poll(async () => (await reveal(four.frame)).coming, { timeout: 5000 })
        .toBe(2);
    expect(await drawn(four.frame)).toBe(true);
    await expect
        .poll(async () => (await reveal(four.frame)).crossed)
        .toBeCloseTo(0.5, 1);
    await page.waitForTimeout(rested);
    await page.mouse.up();
    await expectShown(four, 2);
    await expectAtRest(four, 2);
    expect(await four.tile.boundingBox()).toEqual(before);

    // Let go, far enough, before it has arrived: its dot at once, the
    // photograph on show until the new one can be drawn, then the sweep.
    await two.tile.scrollIntoViewIfNeeded();
    const other = (await two.frame.boundingBox())!;
    const height = other.y + other.height / 2;
    await page.mouse.move(other.x + other.width * 0.8, height);
    await page.mouse.down();
    await page.mouse.move(other.x + other.width * 0.3, height, { steps: 3 });
    await page.waitForTimeout(rested);
    await page.mouse.up();
    await expect(two.dot(2)).toHaveAttribute('aria-current', 'true');
    await expect(two.frame).toHaveAttribute('data-photo-shown', '1');
    expect((await reveal(two.frame)).pictures).toBe(1);
    expect(await drawn(two.frame)).toBe(true);
    // It arrives, and is swept in.
    letThrough();
    await expectShown(two, 2);
    await expectAtRest(two, 2);
    expect(await drawn(two.frame)).toBe(true);
    expect(page.url()).toBe(address);

    holding = false;
    letThrough();
    expect(problems).toEqual([]);
    await page.unrouteAll({ behavior: 'ignoreErrors' });
});

test('no gallery photograph is picked up by the browser’s own drag, with one photograph or several; pictures elsewhere are left alone', async ({
    page,
    isMobile,
}) => {
    await open(page);

    const tiles = page.locator('main ul[aria-label^="Pieces"] > li');
    expect(await tiles.count()).toBeGreaterThan(2);
    expect(
        await tiles.evaluateAll((items) =>
            items.flatMap((item) => [
                ...Array.from(
                    item.querySelectorAll('img'),
                    (image) => image.draggable,
                ),
                ...Array.from(
                    item.querySelectorAll('a'),
                    (link) => link.draggable,
                ),
            ]),
        ),
    ).not.toContain(true);

    // Also another photograph of a tile, once it is on show.
    const four = tileOf(page, egg);
    await four.dot(2).click();
    await expectShown(four, 2);
    expect(
        await four.frame
            .locator('img')
            .evaluateAll((images: HTMLImageElement[]) =>
                images.map((image) => image.draggable),
            ),
    ).toEqual([false, false]);

    if (!isMobile) {
        // A tile with one photograph, dragged by its picture: the browser
        // starts no drag of its own.
        const single = page
            .getByRole('link', { name: /Sand Dollar Sea/ })
            .locator('img');
        await single.scrollIntoViewIfNeeded();
        await page.evaluate(() => {
            document.addEventListener(
                'dragstart',
                () => document.documentElement.setAttribute('data-dragged', ''),
                true,
            );
        });
        const box = (await single.boundingBox())!;
        await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
        await page.mouse.down();
        await page.mouse.move(
            box.x + box.width / 2 + 60,
            box.y + box.height / 2 + 20,
            { steps: 6 },
        );
        // Released off the tile, so that no click follows.
        await page.mouse.move(2, box.y + box.height / 2);
        await page.mouse.up();
        await expect(page.locator('html')).not.toHaveAttribute(
            'data-dragged',
            '',
        );
    }

    // On the artwork page the main picture is dragged to another view
    // (D-300), so it is not the browser's to carry off either. Every
    // other picture there is as the browser has it.
    await page.goto('/artwork/painted-ostrich-egg');
    await settle(page);
    const elsewhere = await page
        .locator('main img')
        .evaluateAll((images: HTMLImageElement[]) =>
            images.map((image) => ({
                main: image.closest('[data-viewer-frame]') !== null,
                draggable: image.draggable,
            })),
        );
    expect(elsewhere.filter((image) => image.main)).toEqual([
        { main: true, draggable: false },
    ]);
    expect(elsewhere.filter((image) => !image.main).length).toBeGreaterThan(0);
    expect(
        elsewhere
            .filter((image) => !image.main)
            .map((image) => image.draggable),
    ).not.toContain(false);
});

for (const theme of themes) {
    test(`the dots pass the accessibility check in ${theme}`, async ({
        page,
        browserName,
    }, testInfo) => {
        test.skip(browserName === 'firefox', 'as public-a11y.spec.ts');
        test.skip(
            testInfo.project.name !== 'public-desktop' && theme !== themes[0],
            'colours are checked on the laptop; one theme shows the phone layout',
        );
        // The page at rest, as in public-a11y.spec.ts.
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await page.goto(
            `${themed('/gallery', theme)}&collection=painted-objects`,
        );
        await settle(page);
        await whole(page);
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);

        const four = tileOf(page, egg);
        expect(await accessibilityFindings(page)).toEqual([]);

        // Another photograph on show, and a dot focused by keyboard.
        await four.link.focus();
        await page.keyboard.press('Tab');
        await page.keyboard.press('ArrowRight');
        await expectShown(four, 2);
        await expect(four.dot(2)).toBeFocused();
        expect(await accessibilityFindings(page)).toEqual([]);
    });
}

test('a tile given fewer photographs than the one it shows goes back to its first', async ({
    page,
    isMobile,
}) => {
    // A failure while a page is drawn is caught and written to the console.
    const failures: string[] = [];
    page.on('pageerror', (error) => failures.push(String(error)));
    page.on('console', (message) => {
        if (message.type() === 'error') {
            failures.push(message.text());
        }
    });

    const dots = page.getByRole('group', { name: `Photos of ${egg}` });
    const tile = page.locator('main ul[aria-label^="Pieces"] > li').filter({
        has: page.locator('a[href="/artwork/painted-ostrich-egg"]'),
    });
    const frame = tile.locator('[data-photo-frame]');

    await page.goto('/gallery');
    await settle(page);
    await expect(dots.getByRole('button')).toHaveCount(4);

    // The piece as this page holds it.
    const held = await page.evaluate(() => {
        const data = document.querySelector('script[data-page]');
        const pieces = JSON.parse(data?.textContent ?? '{}').props.pieces as {
            slug: string;
            photos: unknown[];
        }[];

        return pieces.find((piece) => piece.slug === 'painted-ostrich-egg');
    });
    expect(held?.photos).toHaveLength(3);

    // The next batch brings the same piece again with two of its
    // photographs taken off the site meanwhile. The gallery asks for it
    // by itself as she nears the end of what it has, which in a run of
    // every test (more pieces, a longer first batch) can be as soon as
    // the tile is brought into view: it is held until she is looking at
    // the fourth photograph.
    let asked = false;
    let bring: () => void = () => {};
    const looking = new Promise<void>((resolve) => {
        bring = resolve;
    });
    await page.route(/\/gallery\?page=2$/, async (route) => {
        asked = true;
        await looking;
        const response = await route.fetch();
        const answer = await response.json();
        answer.props.pieces.unshift({
            ...held,
            photos: held!.photos.slice(0, 1),
        });
        await route.fulfill({ response, json: answer });
    });

    // A mark on another tile: gone if the page were built afresh, which
    // is what happens to a page that fails (its layout's boundary).
    const other = tileOf(page, teapot).tile;
    await other.evaluate((element) => {
        element.dataset.kept = 'yes';
    });

    // She is looking at its fourth photograph.
    const fourth = dots.getByRole('button', { name: /^Photo 4 of 4/ });
    await (isMobile ? fourth.tap() : fourth.click());
    await expect(frame).toHaveAttribute('data-photo-shown', '4');

    // The batch comes: already asked for, or by "More pieces".
    if (!asked) {
        await page
            .getByRole('link', { name: 'More pieces' })
            .click({ timeout: 5_000 })
            .catch((error: unknown) => {
                if (!asked) {
                    throw error;
                }
            });
    }

    bring();
    await expect
        .poll(() => page.locator('main a[href^="/artwork/"]').count())
        .toBeGreaterThan(40);

    // Two photographs now, the first on show; the page is whole.
    await expect(dots.getByRole('button')).toHaveCount(2);
    await expect(frame).toHaveAttribute('data-photo-shown', '1');
    await expect(
        dots.getByRole('button', { name: /^Photo 1 of 2/ }),
    ).toHaveAttribute('aria-current', 'true');
    await expect(page.locator('[data-test="page-problem"]')).toHaveCount(0);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Gallery' }),
    ).toBeVisible();
    await expect(other).toHaveAttribute('data-kept', 'yes');
    expect(failures).toEqual([]);

    // And the tile still works.
    const second = dots.getByRole('button', { name: /^Photo 2 of 2/ });
    await (isMobile ? second.tap() : second.click());
    await expect(frame).toHaveAttribute('data-photo-shown', '2');
    expect(failures).toEqual([]);
});
