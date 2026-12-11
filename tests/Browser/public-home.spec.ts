import { expect, test } from '@playwright/test';
import {
    findCroppedArtwork,
    loadEverything,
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
        await expect(
            featured.locator('a[href^="/artwork/"]').first(),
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
        const artwork = await findCroppedArtwork(page, 'main img');
        expect(artwork.count).toBeGreaterThan(3);
        expect(artwork.found).toEqual([]);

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
    // with the piece, however long its description.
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
        expect(await size()).toEqual(before);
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
            const markup = await page.locator('noscript').textContent();
            expect(markup).toContain(
                'This site needs JavaScript to show its pages.',
            );
            await page.locator('noscript').evaluate((element) => {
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

        // Each face fills its figure.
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
                        place:
                            image.closest('figure')?.getBoundingClientRect()
                                .width ?? 0,
                    })),
            faces,
        );
        expect(shown.length).toBeGreaterThanOrEqual(1);
        for (const { said, drawn, place } of shown) {
            // A photograph smaller than its place is not enlarged; only
            // one that fills it can be compared.
            if (drawn > place - 1) {
                expect(Math.abs(said - place)).toBeLessThanOrEqual(10);
            } else {
                expect(said).toBeLessThanOrEqual(place + 10);
            }
        }
    });
}
