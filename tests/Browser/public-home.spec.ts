import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import {
    findCroppedArtwork,
    findWrongSquares,
    loadEverything,
    notInSquare,
    settle,
    themed,
    themes,
    watchForProblems,
} from './support';

/**
 * The public home page with the sample pieces on the site
 * (public.setup.ts), in each theme and on each viewport. Other tests put
 * pieces and pages of their own on the site meanwhile, so the checks are
 * about structure and the samples, not exact contents.
 */

for (const theme of themes) {
    test(`the home page in ${theme} shows the catalog whole and cleanly`, async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto(themed('/', theme));
        await settle(page);

        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(page).toHaveTitle('Cornelia Hull');

        // One h1, the landmarks, and a heading for each section.
        await expect(page.locator('h1')).toHaveCount(1);
        await expect(page.getByRole('banner')).toHaveCount(1);
        await expect(page.getByRole('main')).toHaveCount(1);
        await expect(page.getByRole('contentinfo')).toHaveCount(1);
        await expect(
            page.getByRole('navigation', { name: 'Footer' }),
        ).toBeVisible();

        for (const name of ['Find your way in', 'Turn it over']) {
            await expect(
                page.getByRole('heading', { level: 2, name }),
            ).toBeVisible();
        }

        // The featured section leads to a piece; the collections to the
        // gallery, filtered.
        const featured = page.locator(
            'section[aria-labelledby="featured-title"]',
        );
        await expect(featured).toBeVisible();
        // (The shown piece's words are written twice, one copy for each
        // arrangement, only one displayed.)
        await expect(
            featured
                .locator('a[href^="/artwork/"]')
                .filter({ visible: true })
                .first(),
        ).toBeVisible();

        const collections = page.locator(
            'section[aria-labelledby="collections-title"]',
        );
        for (const name of [
            'Stones',
            'Painted objects',
            'Paintings and drawings',
        ]) {
            await expect(
                collections.getByRole('link', { name: new RegExp(name) }),
            ).toHaveAttribute('href', /^\/gallery\?collection=/);
        }
        await expect(collections).toContainText(/\d+ pieces/i);

        // Never a way into the studio from the public site.
        await expect(page.locator('a[href*="/studio"]')).toHaveCount(0);
        await expect(page.locator('a[href*="/login"]')).toHaveCount(0);

        await loadEverything(page);
        // Whole everywhere but the squares of "Turn it over" (D-274),
        // which are checked as squares.
        const artwork = await findCroppedArtwork(
            page,
            `main img${notInSquare}`,
        );
        expect(artwork.count).toBeGreaterThan(3);
        expect(artwork.found).toEqual([]);
        const squares = await findWrongSquares(
            page,
            'section[aria-labelledby="turn-title"]',
        );
        expect(squares.count).toBeGreaterThanOrEqual(1);
        expect(squares.found).toEqual([]);

        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow, 'no horizontal overflow').toBeLessThanOrEqual(0);
        expect(problems).toEqual([]);
    });
}

test('the featured pieces are offered one at a time, and choosing another changes the picture, the title and the link together', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/');
    await settle(page);

    const section = page.locator('section[aria-labelledby="featured-title"]');
    const picker = section.getByRole('group', { name: 'Featured pieces' });
    const buttons = picker.getByRole('button');
    const title = section.getByRole('heading', { level: 2 });
    const picture = section.locator('[data-slot="featured-stage"] a img');
    const pictureLink = section.locator('[data-slot="featured-stage"] a');
    const more = section.getByRole('link', { name: /View the piece/ });

    // The samples mark several pieces as featured, so the picker is there;
    // never more than the home page offers (PublicCatalog::FEATURED_LIMIT).
    const count = await buttons.count();
    expect(count).toBeGreaterThan(1);
    expect(count).toBeLessThanOrEqual(6);

    await expect(title).toHaveCount(1);
    await expect(picture).toHaveCount(1);
    await expect(buttons.first()).toHaveAttribute('aria-current', 'true');

    // The section's size, and where the picker is in it: neither changes
    // with the piece on a desktop, however long its description. Narrower
    // the section follows the piece shown (AU-42) and the picker stays.
    const narrow = (page.viewportSize()?.width ?? 0) < 1024;
    const size = async () => {
        const box = await section.boundingBox();
        const pickerBox = await picker.boundingBox();

        return [
            box?.width,
            box?.height,
            pickerBox && box ? pickerBox.x - box.x : undefined,
            pickerBox && box ? pickerBox.y - box.y : undefined,
            pickerBox?.width,
            pickerBox?.height,
        ];
    };
    const before = await size();
    const seen = new Set<string>();

    for (let index = 0; index < count; index++) {
        await buttons.nth(index).click();
        await expect(buttons.nth(index)).toHaveAttribute(
            'aria-current',
            'true',
        );

        // "Title, 2 of 3": the words, both links and the picture are that piece's.
        const name = (await buttons.nth(index).getAttribute('aria-label'))!;
        const pieceTitle = name.replace(/, \d+ of \d+$/, '');
        await expect(title).toHaveText(pieceTitle);

        const href = (await more.getAttribute('href'))!;
        expect(href).toMatch(/^\/artwork\//);
        await expect(pictureLink).toHaveAttribute('href', href);
        await expect(picture).toHaveCount(1);
        await expect
            .poll(() =>
                picture.evaluate(
                    (image: HTMLImageElement) =>
                        image.complete && image.naturalWidth > 0,
                ),
            )
            .toBe(true);
        seen.add(href);
        await expect(
            section.locator('[data-slot="featured-stage"] > div'),
        ).toHaveCount(1);

        if (narrow) {
            expect((await size()).slice(2)).toEqual(before.slice(2));
        } else {
            expect(await size()).toEqual(before);
        }
    }

    expect(seen.size).toBe(count);
    await expect(page).toHaveURL(/\/$/);

    const artwork = await findCroppedArtwork(
        page,
        'section[aria-labelledby="featured-title"] img',
    );
    expect(artwork.found).toEqual([]);
    expect(problems).toEqual([]);
});

test('"Enter the gallery" leads to the gallery', async ({ page }) => {
    await page.goto('/');
    await page.getByRole('link', { name: /Enter the gallery/i }).click();

    await expect(page).toHaveURL(/\/gallery$/);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Gallery' }),
    ).toBeVisible();
    await expect(page).toHaveTitle('Gallery · Cornelia Hull');
});

test.describe('without scripts', () => {
    test.use({ javaScriptEnabled: false });

    /*
     * Neither this instance nor the host renders pages on the server, so
     * without scripts there is no page to show. The visitor is told so,
     * and what a search engine or a link preview reads is all there.
     */
    test('the page says that it needs JavaScript, and its head is whole', async ({
        page,
    }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'public-desktop',
            'behaviour, not layout',
        );

        for (const [address, title] of [
            ['/gallery', 'Gallery · Cornelia Hull'],
            ['/artwork/heron-at-first-light', /^Heron at First Light · /],
        ] as const) {
            await page.goto(address);

            // Nothing of the page is drawn.
            await expect(page.locator('main')).toHaveCount(0);
            await expect(page.locator('h1')).toHaveCount(0);

            // The notice is in the response. (Chromium with scripts
            // switched off by the test tool still reads <noscript> as
            // text, unlike a browser whose user turned scripts off; so
            // its markup is put into the page here to see how it looks.)
            const said = page.locator('noscript:not([data-arrival-unneeded])');
            const markup = await said.textContent();
            expect(markup).toContain(
                'This site needs JavaScript to show its pages.',
            );
            await said.evaluate((element) => {
                const shown = document.createElement('div');
                shown.innerHTML = element.textContent ?? '';
                element.replaceWith(shown);
            });
            const notice = page.getByText(
                'This site needs JavaScript to show its pages.',
            );
            await expect(notice).toBeVisible();
            // In the theme's colours, readable against its background.
            const colours = await notice.evaluate((element) => ({
                text: getComputedStyle(element).color,
                behind: getComputedStyle(document.documentElement)
                    .backgroundColor,
            }));
            expect(colours.text).not.toBe(colours.behind);

            await expect(page).toHaveTitle(title);
            for (const tag of [
                'meta[name="description"]',
                'link[rel="canonical"]',
                'meta[property="og:title"]',
                'meta[property="og:image"]',
                'meta[name="twitter:card"]',
            ]) {
                await expect(page.locator(tag), tag).toHaveCount(1);
            }
        }
    });
});

test('the title, the line above it and the navigation cannot be selected by accident; other text can', async ({
    page,
}, testInfo) => {
    await page.goto('/');
    await settle(page);

    // Whether text can be selected is the nearest word on it going up:
    // `auto`, which every element has unless told otherwise, takes a
    // parent's `none`. Chromium says so in the element's own computed
    // style; Firefox and WebKit say `auto` there and leave it to be worked
    // out, and the tagline's phrases stand inside the element that says
    // `none` (PhraseLine). WebKit also knows the property by its prefixed
    // name.
    const userSelect = (element: Element) => {
        for (
            let one: Element | null = element;
            one !== null;
            one = one.parentElement
        ) {
            const style = getComputedStyle(one) as CSSStyleDeclaration & {
                webkitUserSelect?: string;
            };
            const said = [style.userSelect, style.webkitUserSelect].find(
                (value) => value && value !== 'auto',
            );

            if (said) {
                return said;
            }
        }

        return 'auto';
    };
    const selectable = (selector: string) =>
        page.locator(selector).first().evaluate(userSelect);

    // The line above the title, in her words; drawn in capitals by its style.
    const eyebrow = page.getByText(
        'Tiny treasures • Gathered wonders • Wild enchantment',
        { exact: true },
    );
    await expect(eyebrow).toBeVisible();
    // The two values themselves: a whole computed style comes back from
    // each browser in a shape of its own.
    expect(
        await eyebrow.evaluate(
            (element) => getComputedStyle(element).textTransform,
        ),
    ).toBe('uppercase');
    expect(await eyebrow.evaluate(userSelect)).toBe('none');
    expect(await selectable('h1')).toBe('none');

    // Dragging across the line or the title selects nothing.
    for (const over of [eyebrow, page.locator('h1')]) {
        const box = (await over.boundingBox())!;
        await page.mouse.move(box.x + 2, box.y + box.height / 2);
        await page.mouse.down();
        await page.mouse.move(box.x + box.width - 2, box.y + box.height / 2, {
            steps: 5,
        });
        await page.mouse.up();
        expect(await page.evaluate(() => String(window.getSelection()))).toBe(
            '',
        );
    }

    // The navigation: not selectable, and still links a keyboard reaches.
    expect(
        await selectable('header a[href="/"], header [data-brand-switcher]'),
    ).toBe('none');

    if (testInfo.project.name.endsWith('mobile')) {
        await page.getByRole('button', { name: 'Open menu' }).click();
        const link = page
            .getByRole('dialog')
            .getByRole('link', { name: 'Gallery' });
        await expect(link).toBeVisible();
        expect(await link.evaluate(userSelect)).toBe('none');
        await link.focus();
        await expect(link).toBeFocused();
    } else {
        const link = page
            .getByRole('banner')
            .getByRole('navigation', { name: 'Main' })
            .getByRole('link', { name: 'Gallery' });
        expect(await link.evaluate(userSelect)).toBe('none');
        await link.focus();
        await expect(link).toBeFocused();
        await expect(link).toHaveAttribute('href', '/gallery');
    }

    // Ordinary text is left alone: here, a heading further down the page.
    expect(await selectable('main h2')).not.toBe('none');
    expect(await selectable('footer')).not.toBe('none');
});

test('the tagline is one line where it fits and one phrase to a line where it does not, with the same words', async ({
    page,
}) => {
    const words = 'Tiny treasures • Gathered wonders • Wild enchantment';

    for (const [width, lines] of [
        [320, 3],
        [390, 3],
        [768, 3],
        [1024, 1],
        [1366, 1],
    ] as const) {
        await page.setViewportSize({ width, height: 800 });

        for (const theme of ['rose-dawn', 'blue-hour'] as const) {
            await page.goto(themed('/', theme));
            await settle(page);
            const line = page.locator('main .phrase-line');

            await expect(line).toHaveText(words);
            const seen = await line.evaluate((element) => {
                const phrases = Array.from(
                    element.querySelectorAll('.phrase-line__phrase'),
                    (phrase) => phrase.getBoundingClientRect(),
                );

                return {
                    tops: new Set(phrases.map((box) => Math.round(box.top)))
                        .size,
                    // A phrase on more than one line would be taller.
                    whole: phrases.every(
                        (box) =>
                            box.height <
                            parseFloat(getComputedStyle(element).lineHeight) *
                                1.5,
                    ),
                    marks: Array.from(
                        element.querySelectorAll('.phrase-line__mark'),
                        (mark) => mark.getBoundingClientRect().width > 0,
                    ),
                    sideways:
                        document.documentElement.scrollWidth -
                        document.documentElement.clientWidth,
                };
            });
            const at = `${theme} at ${width}`;

            expect(seen.tops, at).toBe(lines);
            expect(seen.whole, at).toBe(true);
            expect(seen.marks, at).toEqual(
                lines === 1 ? [true, true] : [false, false],
            );
            expect(seen.sideways, at).toBe(0);
        }
    }
});

// The browser picks a picture's file from `sizes` before anything is laid
// out, so it has to be the width the picture is really given. The two
// sections here said 1.2 to 2.9 times too much (AU-33): a phone fetched a
// file for a tablet. Also in a window wider than every panel.
for (const size of [
    null,
    { width: 1920, height: 1080 },
    { width: 700, height: 900 },
]) {
    test(`the home page's collections and two faces are sized for their places${size ? ` at ${size.width} pixels` : ''}`, async ({
        page,
    }) => {
        if (size) {
            await page.setViewportSize(size);
        }

        await page.goto('/');
        await settle(page);
        await page
            .getByRole('heading', { level: 2, name: 'Turn it over' })
            .scrollIntoViewIfNeeded();

        // Each brought into view first: a picture is fetched only as it
        // nears the window, and how near is each browser's own choice.
        const loaded = async (selector: string) => {
            for (const image of await page.locator(selector).all()) {
                if (await image.isVisible()) {
                    await image.scrollIntoViewIfNeeded();
                }
            }

            await expect
                .poll(() =>
                    page.evaluate(
                        (selector) =>
                            Array.from(
                                document.querySelectorAll<HTMLImageElement>(
                                    selector,
                                ),
                            )
                                .filter((image) => image.offsetParent !== null)
                                .every(
                                    (image) =>
                                        image.complete &&
                                        image.naturalWidth > 0,
                                ),
                        selector,
                    ),
                )
                .toBe(true);
        };

        // A collection's picture: whole inside two thirds of its card, so
        // never wider than that place, and `sizes` names the place.
        const cards = 'section[aria-labelledby="collections-title"] li img';
        await loaded(cards);
        const collections = await page.evaluate(
            (selector) =>
                Array.from(
                    document.querySelectorAll<HTMLImageElement>(selector),
                    (image) => ({
                        said: image.naturalWidth,
                        drawn: image.getBoundingClientRect().width,
                        place:
                            (image
                                .closest('a')
                                ?.querySelector('svg')
                                ?.getBoundingClientRect().width ?? 0) * 0.66,
                        enlarged:
                            image.getBoundingClientRect().width >
                            image.naturalWidth + 1,
                    }),
                ),
            cards,
        );
        expect(collections.length).toBeGreaterThanOrEqual(1);
        for (const { said, drawn, place } of collections) {
            expect(drawn).toBeLessThanOrEqual(place + 1);
            // Said as the place, or as the picture's own width if it is
            // smaller than the place.
            expect(said).toBeLessThanOrEqual(place + 10);
            expect(said).toBeGreaterThanOrEqual(Math.min(drawn, place) - 10);
        }

        // Each face is a square as wide as its figure (D-274), and its
        // file is chosen for the width the photograph is drawn at when it
        // covers the square: wider than the square by as much as the
        // photograph is wider than it is tall.
        const faces = 'section[aria-labelledby="turn-title"] figure img';
        await loaded(faces);
        const shown = await page.evaluate(
            (selector) =>
                Array.from(
                    document.querySelectorAll<HTMLImageElement>(selector),
                )
                    .filter((image) => image.offsetParent !== null)
                    .map((image) => ({
                        said: image.naturalWidth,
                        drawn: image.getBoundingClientRect().width,
                        tall: image.getBoundingClientRect().height,
                        wider: Math.max(
                            1,
                            Number(image.getAttribute('width')) /
                                Number(image.getAttribute('height')),
                        ),
                        place:
                            image.closest('figure')?.getBoundingClientRect()
                                .width ?? 0,
                    })),
            faces,
        );
        expect(shown.length).toBeGreaterThanOrEqual(1);
        for (const { said, drawn, tall, wider, place } of shown) {
            expect(Math.abs(drawn - place)).toBeLessThanOrEqual(1);
            expect(Math.abs(tall - drawn)).toBeLessThanOrEqual(1);
            expect(Math.abs(said - place * wider)).toBeLessThanOrEqual(
                10 * wider,
            );
        }
    });
}

/**
 * Narrower than the desktop arrangement the featured section follows the
 * piece shown (AU-42, `D-259`): the picker above the picture, the stage at
 * the piece's own proportions, only its words taking room. The home page
 * is answered with four of its featured pieces, each given a placeholder
 * picture of another shape (upright, a 3:1 panorama, square, wide) and a
 * description of another length, so that every kind of change is made.
 */
const shapes = [
    { src: 'egg', width: 1320, height: 1800, summary: 'long' },
    { src: 'painting-panorama', width: 2700, height: 900, summary: 'short' },
    { src: 'sand-dollar', width: 1500, height: 1500, summary: null },
    { src: 'painting-wide', width: 2160, height: 1215, summary: 'medium' },
] as const;

const summaries = {
    short: 'A short placeholder sentence.',
    medium: 'A placeholder description two sentences long. It says where the scene is and what it is painted on.',
    long: 'The longest placeholder description, of three sentences and some sixty words, as long as she is likely to write for a piece on the home page. It says where the scene is, what it is painted on and how the piece came about. The last sentence is there so that the words reach as far down as they ever will.',
};

async function answerWithShapes(page: Page): Promise<void> {
    await page.route('**/*', async (route) => {
        const request = route.request();

        if (
            request.resourceType() !== 'document' ||
            new URL(request.url()).pathname !== '/'
        ) {
            await route.fallback();

            return;
        }

        const response = await route.fetch();
        const html = await response.text();
        const changed = html.replace(
            /(<script[^>]*data-page[^>]*>)([\s\S]*?)(<\/script>)/,
            (_whole, open: string, data: string, close: string) => {
                const page = JSON.parse(data);
                const pieces = page.props.featured.pieces as Record<
                    string,
                    unknown
                >[];
                page.props.featured.pieces = shapes.map((shape, index) => {
                    const piece = pieces[index % pieces.length];

                    return {
                        ...piece,
                        slug: `${String(piece.slug)}-${index}`,
                        title: `Shape ${index + 1}`,
                        summary:
                            shape.summary === null
                                ? undefined
                                : summaries[shape.summary],
                        picture: {
                            src: `/placeholders/${shape.src}.svg`,
                            width: shape.width,
                            height: shape.height,
                            alt: `Placeholder ${index + 1}`,
                        },
                    };
                });

                return (
                    open + JSON.stringify(page).replace(/</g, '\\u003c') + close
                );
            },
        );
        expect(changed).not.toBe(html);
        await route.fulfill({ response, body: changed });
    });
}

type Frame = {
    /** Milliseconds from the start of the recording. */
    at: number;
    view: { top: number; bottom: number };
    picker: number;
    section: number;
    pictures: {
        top: number;
        bottom: number;
        opacity: number;
        leaving: boolean;
    }[];
    words: { top: number; bottom: number; opacity: number } | null;
};

/**
 * Records every frame of the section from now until its height has changed
 * and has then held still for `ms` milliseconds; if it never changes, for
 * four times `ms`. Every caller makes a change of height. A busy machine
 * may begin the change late: headless WebKit in the test container,
 * drawing five frames a second, three times began it in a fixed window's
 * last frame, and Chromium in a loaded whole run had not begun it 1.4
 * seconds after the click (11 December 2026). The caller checks that the
 * last frame is the height the section keeps.
 */
function recordFrames(page: Page, ms: number): Promise<Frame[]> {
    return page.evaluate(
        (ms) =>
            new Promise<Frame[]>((resolve) => {
                const section = document.querySelector<HTMLElement>(
                    '[data-slot="featured-pieces"]',
                )!;
                const opacity = (element: Element) => {
                    let amount = 1;

                    for (
                        let at: Element | null = element;
                        at && at !== section.parentElement;
                        at = at.parentElement
                    ) {
                        amount *= Number(getComputedStyle(at).opacity);
                    }

                    return amount;
                };
                const frames: Frame[] = [];
                const start = performance.now();
                let end = start + ms * 4;
                const look = () => {
                    const view = section
                        .querySelector('[data-slot="featured-view"]')!
                        .getBoundingClientRect();
                    const words = Array.from(
                        section.querySelectorAll(
                            '[data-slot="featured-words"][data-shown]',
                        ),
                    ).find((one) => (one as HTMLElement).offsetParent !== null);
                    const wordsBox = words?.getBoundingClientRect();

                    frames.push({
                        at: performance.now() - start,
                        view: { top: view.top, bottom: view.bottom },
                        picker: section
                            .querySelector('[data-slot="featured-picker"]')!
                            .getBoundingClientRect().top,
                        section: section.getBoundingClientRect().height,
                        pictures: Array.from(
                            section.querySelectorAll(
                                '[data-slot="featured-stage"] img',
                            ),
                        ).map((image) => {
                            const box = image.getBoundingClientRect();

                            return {
                                top: box.top,
                                bottom: box.bottom,
                                opacity: opacity(image),
                                leaving: image.closest('a') === null,
                            };
                        }),
                        words:
                            words && wordsBox
                                ? {
                                      top: wordsBox.top,
                                      bottom: wordsBox.bottom,
                                      opacity: opacity(words),
                                  }
                                : null,
                    });

                    const now = performance.now();
                    const before = frames.at(-2)?.section;

                    // Each frame that moves puts the end `ms` after it.
                    if (
                        before !== undefined &&
                        Math.abs(frames.at(-1)!.section - before) > 0.5
                    ) {
                        end = now + ms;
                    }

                    if (now < end) {
                        requestAnimationFrame(look);
                    } else {
                        resolve(frames);
                    }
                };
                requestAnimationFrame(look);
            }),
        ms,
    );
}

test.describe('narrower, the featured section follows the piece shown', () => {
    test.beforeEach(async ({ page }) => {
        test.skip(
            (page.viewportSize()?.width ?? 0) >= 1024,
            'The desktop arrangement keeps one size (the test above).',
        );
        await answerWithShapes(page);
    });

    test('in order: nothing seen is cut off, the words never cross a picture, the picker stays and the height eases', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto('/');
        await settle(page);

        const section = page.locator(
            'section[aria-labelledby="featured-title"]',
        );
        const buttons = section
            .getByRole('group', { name: 'Featured pieces' })
            .getByRole('button');
        await expect(buttons).toHaveCount(4);
        await section.scrollIntoViewIfNeeded();

        // Every change: upright to panorama (shorter), panorama to square
        // (taller), square to wide, wide to upright, upright to square.
        for (const index of [1, 2, 3, 0, 2]) {
            const recording = recordFrames(page, 1_400);
            await buttons.nth(index).click();
            const frames = await recording;
            const first = frames[0];
            const last = frames.at(-1)!;

            await expect(section.getByRole('heading', { level: 2 })).toHaveText(
                `Shape ${index + 1}`,
            );
            await expect(
                section.locator('[data-slot="featured-stage"] > div'),
            ).toHaveCount(1);
            // The whole change was recorded: its last frame is the height
            // the section keeps.
            expect(
                Math.abs(
                    last.section -
                        (await page
                            .locator('[data-slot="featured-pieces"]')
                            .evaluate(
                                (element) =>
                                    element.getBoundingClientRect().height,
                            )),
                ),
            ).toBeLessThan(1);

            for (const frame of frames) {
                // The picker never moves.
                expect(Math.abs(frame.picker - first.picker)).toBeLessThan(1);

                for (const picture of frame.pictures) {
                    if (picture.opacity < 0.02) {
                        continue;
                    }

                    // Whatever picture can be seen is whole inside the view,
                    // whose edge is the one that moves.
                    expect(picture.top).toBeGreaterThanOrEqual(
                        frame.view.top - 1,
                    );
                    expect(picture.bottom).toBeLessThanOrEqual(
                        frame.view.bottom + 1,
                    );

                    // The words are never seen over a picture going away.
                    if (
                        picture.leaving &&
                        frame.words &&
                        frame.words.opacity > 0.02
                    ) {
                        expect(
                            frame.words.top >= picture.bottom - 1 ||
                                frame.words.bottom <= picture.top + 1,
                        ).toBe(true);
                    }
                }
            }

            // The height eases from one to the other, never past either.
            const heights = frames.map((frame) => Math.round(frame.section));
            const low = Math.min(first.section, last.section) - 1;
            const high = Math.max(first.section, last.section) + 1;
            expect(heights.every((one) => one >= low && one <= high)).toBe(
                true,
            );

            // At least one frame between the two: it eased, not jumped. (A
            // busy machine draws few frames, so no more is asked; and the
            // ease starts and ends slowly, so a frame between may be within
            // a pixel of either.) Unless the browser drew no frame while it
            // could have been easing: headless WebKit in the test container
            // draws one frame in 300 to 700 milliseconds while the section
            // eases (16 at rest), so one frame may span the whole
            // 420-millisecond ease. Chromium draws them 16 milliseconds
            // apart, and catches a jump (11 December 2026).
            const at = (frame: Frame, height: number) =>
                Math.abs(frame.section - height) <= 0.1;
            const leaves = frames.findLastIndex((frame) =>
                at(frame, first.section),
            );
            const unseen =
                leaves >= 0 &&
                leaves + 1 < frames.length &&
                at(frames[leaves + 1], last.section) &&
                frames[leaves + 1].at - frames[leaves].at > 420;

            if (Math.abs(last.section - first.section) > 40 && !unseen) {
                expect(
                    frames.filter(
                        (frame) =>
                            !at(frame, first.section) &&
                            !at(frame, last.section),
                    ).length,
                ).toBeGreaterThan(0);
            }
        }

        const artwork = await findCroppedArtwork(
            page,
            'section[aria-labelledby="featured-title"] img',
        );
        expect(artwork.found).toEqual([]);
        expect(problems).toEqual([]);
    });

    test('quick choices one after another come to rest on the last, whole', async ({
        page,
    }) => {
        await page.goto('/');
        await settle(page);

        const section = page.locator(
            'section[aria-labelledby="featured-title"]',
        );
        const buttons = section
            .getByRole('group', { name: 'Featured pieces' })
            .getByRole('button');
        await expect(buttons).toHaveCount(4);

        await buttons.first().focus();
        // 1, 2, back to 1, 2, 3: the fourth piece.
        for (const key of [
            'ArrowRight',
            'ArrowRight',
            'ArrowLeft',
            'ArrowRight',
            'ArrowRight',
        ]) {
            await page.keyboard.press(key);
        }

        // Shape 4: the focus went with the choices.
        await expect(buttons.nth(3)).toBeFocused();
        await expect(buttons.nth(3)).toHaveAttribute('aria-current', 'true');
        await expect(section.getByRole('heading', { level: 2 })).toHaveText(
            'Shape 4',
        );
        await expect(
            section.locator('[data-slot="featured-stage"] > div'),
        ).toHaveCount(1);
        await expect
            .poll(() =>
                section
                    .locator('[data-slot="featured-view"]')
                    .evaluate((view: HTMLElement) => view.style.height),
            )
            .toBe('');

        // At rest: the picture whole inside its stage, the words under it,
        // and the section as tall as what it holds.
        const rest = await section.evaluate((element) => {
            const stage = element
                .querySelector('[data-slot="featured-stage"]')!
                .getBoundingClientRect();
            const image = element
                .querySelector('[data-slot="featured-stage"] img')!
                .getBoundingClientRect();
            const view = element.querySelector<HTMLElement>(
                '[data-slot="featured-view"]',
            )!;
            const words = Array.from(
                element.querySelectorAll('[data-slot="featured-words"]'),
            ).find((one) => (one as HTMLElement).offsetParent !== null)!;

            return {
                inside:
                    image.top >= stage.top - 1 &&
                    image.bottom <= stage.bottom + 1,
                wordsUnder: words.getBoundingClientRect().top >= stage.bottom,
                opacity: getComputedStyle(words).opacity,
                fits:
                    Math.abs(
                        view.getBoundingClientRect().bottom -
                            words.getBoundingClientRect().bottom,
                    ) <= 1,
            };
        });
        expect(rest).toEqual({
            inside: true,
            wordsUnder: true,
            opacity: '1',
            fits: true,
        });
    });
    test.describe('with reduced motion', () => {
        test.use({ reducedMotion: 'reduce' });

        test('the height changes at once, and nothing is eased or faded', async ({
            page,
        }) => {
            await page.goto('/');
            await settle(page);

            const section = page.locator(
                'section[aria-labelledby="featured-title"]',
            );
            const buttons = section
                .getByRole('group', { name: 'Featured pieces' })
                .getByRole('button');
            await expect(buttons).toHaveCount(4);
            await section.scrollIntoViewIfNeeded();

            // The height is eased by script, as an inline style on the
            // view, which the stylesheet's animations would not show:
            // every style the view is given is recorded.
            await section
                .locator('[data-slot="featured-view"]')
                .evaluate((view) => {
                    const styles: string[] = [];
                    (window as unknown as { viewStyles: string[] }).viewStyles =
                        styles;
                    new MutationObserver(() =>
                        styles.push(view.getAttribute('style') ?? ''),
                    ).observe(view, { attributeFilter: ['style'] });
                });

            const changes: number[] = [];

            // Upright to panorama (much shorter), to square, to upright.
            for (const index of [1, 2, 0]) {
                const recording = recordFrames(page, 900);
                await buttons.nth(index).click();
                const frames = await recording;

                await expect(
                    section.getByRole('heading', { level: 2 }),
                ).toHaveText(`Shape ${index + 1}`);
                await expect(
                    section.locator('[data-slot="featured-stage"] > div'),
                ).toHaveCount(1);

                // Two heights at most, the one before and the one after:
                // nothing in between.
                const heights = new Set(
                    frames.map((frame) => Math.round(frame.section)),
                );
                expect(heights.size).toBeLessThanOrEqual(2);
                changes.push(
                    Math.abs(frames.at(-1)!.section - frames[0].section),
                );
            }

            // The changes were ones that would have been eased.
            expect(Math.max(...changes)).toBeGreaterThan(40);
            expect(
                await page.evaluate(() =>
                    (
                        window as unknown as { viewStyles: string[] }
                    ).viewStyles.filter((style) => /height/.test(style)),
                ),
            ).toEqual([]);
            expect(
                await section.evaluate(
                    (element) =>
                        element.getAnimations({ subtree: true }).length,
                ),
            ).toBe(0);
        });
    });
});
