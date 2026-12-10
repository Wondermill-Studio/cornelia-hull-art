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

async function dragAcross(
    page: Page,
    frame: Locator,
    from: number,
    to: number,
): Promise<void> {
    const box = (await frame.boundingBox())!;
    const y = box.y + box.height / 2;

    await page.mouse.move(box.x + box.width * from, y);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * to, y + 4, { steps: 6 });
    await page.mouse.up();
}

/** A finger drawn across the page, as the browser's own touch input. */
async function swipe(
    page: Page,
    from: { x: number; y: number },
    to: { x: number; y: number },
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

    await client.send('Input.dispatchTouchEvent', {
        type: 'touchEnd',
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
    await expect(four.dot(1)).toHaveAccessibleName('Photo 1 of 4, Front');
    await expect(four.dot(2)).toHaveAccessibleName('Photo 2 of 4, Reverse');
    await expect(four.dot(4)).toHaveAccessibleName('Photo 4 of 4, Detail');
    await expectShown(four, 1);
    // No names given: the dots are numbered only.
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
        expect(dot.dot.slice(0, 2)).toEqual(['6px', '6px']);
        // Black, however the browser writes it.
        expect(dot.colour).toMatch(/^(oklch\(0 0 0\)|rgb\(0, 0, 0\))$/);
        expect(dot.y).toBeGreaterThanOrEqual(frame.y);
        expect(dot.y + dot.height).toBeLessThanOrEqual(
            frame.y + frame.height + 0.5,
        );
        expect(dot.y + dot.height).toBeGreaterThan(frame.y + frame.height - 8);
    }

    expect(measured[0].ring?.slice(0, 2)).toEqual(['12px', '1px']);
    expect(measured[0].ring?.[2]).toBe(measured[0].colour);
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
    await expect(fox.dot(2)).toHaveAccessibleName('Photo 2 of 2, Reverse');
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
    // Seen to be focused: the theme's ring round the whole button.
    await expect(four.dot(3)).toHaveCSS('outline-style', 'solid');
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

test('the photograph fades in over the one before, and not at all for a visitor who asks for less motion', async ({
    page,
}) => {
    await open(page);

    const four = tileOf(page, egg);
    await four.tile.scrollIntoViewIfNeeded();
    await four.dot(2).click();
    await expectShown(four, 2);
    await four.dot(3).click();
    await expectShown(four, 3);

    // The third fades in, by the motion tokens, over the second.
    const top = four.frame.locator('img:not([alt=""])');
    const fade = await top.evaluate((image) => {
        const style = getComputedStyle(image);
        const root = getComputedStyle(document.documentElement);

        return {
            name: style.animationName,
            duration: style.animationDuration,
            token: root.getPropertyValue('--motion-duration-base').trim(),
        };
    });
    expect(fade.name).not.toBe('none');
    const milliseconds = (time: string) =>
        Number.parseFloat(time) * (time.endsWith('ms') ? 1 : 1000);
    expect(milliseconds(fade.duration)).toBeCloseTo(
        milliseconds(fade.token),
        3,
    );
    expect(milliseconds(fade.duration)).toBeGreaterThan(0);
    // Once it is in, only it and the first (underneath) are left.
    await expect(four.frame.locator('img')).toHaveCount(2);

    // Back to the first: nothing is left over it.
    await four.dot(1).click();
    await expectShown(four, 1);
    await expect(four.frame.locator('img')).toHaveCount(1);

    await page.emulateMedia({ reducedMotion: 'reduce' });
    await four.dot(2).click();
    await expectShown(four, 2);
    await four.dot(4).click();
    await expectShown(four, 4);
    // At once: no animation, and nothing kept underneath to fade over.
    await expect(four.frame.locator('img')).toHaveCount(2);
    await expect(top).toHaveCSS('animation-name', 'none');
    expect(
        await four.frame.evaluate(
            (frame) => frame.getAnimations({ subtree: true }).length,
        ),
    ).toBe(0);
    await four.dot(1).click();
    await expectShown(four, 1);
    await expect(four.frame.locator('img')).toHaveCount(1);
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
