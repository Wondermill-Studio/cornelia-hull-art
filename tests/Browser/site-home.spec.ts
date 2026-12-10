import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { findCroppedArtwork, loadEverything, themed, themes } from './support';

/**
 * The sample home page (/styleguide/home) as a stand-in for the public
 * site: structure, theme wiring and how artwork and scenery are shown.
 */

const home = '/styleguide/home';

/**
 * Waits for the web fonts, so text has its final size. (page.goto already
 * waits for the load event; images carry their size, so nothing moves.)
 */
async function fontsReady(page: Page): Promise<void> {
    await page.evaluate(async () => {
        await document.fonts.ready;
    });
}

for (const theme of themes) {
    test.describe(theme, () => {
        test('has one h1 and the page landmarks', async ({ page }) => {
            await page.goto(themed(home, theme));

            await expect(page.locator('h1')).toHaveCount(1);
            await expect(page.getByRole('banner')).toHaveCount(1);
            await expect(page.getByRole('main')).toHaveCount(1);
            await expect(page.getByRole('contentinfo')).toHaveCount(1);
            await expect(
                page.getByRole('navigation', { name: 'Footer' }),
            ).toBeVisible();
        });

        test('marks the theme and its colour scheme', async ({ page }) => {
            await page.goto(themed(home, theme));
            const scheme = theme === 'blue-hour' ? 'dark' : 'light';

            for (const element of [
                page.locator('html'),
                page.locator('#app [data-theme]').first(),
            ]) {
                await expect(element).toHaveAttribute('data-theme', theme);
                await expect(element).toHaveAttribute('data-scheme', scheme);
            }
            expect(
                await page.evaluate(
                    () =>
                        getComputedStyle(document.documentElement).colorScheme,
                ),
            ).toBe(scheme);
        });

        test('hides scenery from assistive technology', async ({ page }) => {
            await page.goto(themed(home, theme));

            const scenery = page.locator('img[src*="/themes/"]');
            await expect(scenery).not.toHaveCount(0);
            for (const image of await scenery.all()) {
                await expect(image).toHaveAttribute('alt', '');
            }
            // Every image says what it is, or that it is decoration.
            for (const image of await page.locator('img').all()) {
                await expect(image).toHaveAttribute('alt');
            }
        });

        test('never crops or distorts artwork', async ({ page }) => {
            await page.goto(themed(home, theme));
            await loadEverything(page);

            const { count, found } = await findCroppedArtwork(page, 'main img');
            expect(count).toBeGreaterThan(0);
            expect(found).toEqual([]);
        });

        test('fits a 360px wide phone without sideways scrolling', async ({
            page,
        }) => {
            await page.setViewportSize({ width: 360, height: 740 });
            await page.goto(themed(home, theme));
            await fontsReady(page);

            expect(
                await page.evaluate(
                    () =>
                        document.documentElement.scrollWidth -
                        document.documentElement.clientWidth,
                ),
            ).toBeLessThanOrEqual(0);
        });

        test('shows a focus indicator on everything reachable by Tab', async ({
            page,
        }, testInfo) => {
            test.skip(
                testInfo.project.name === 'mobile',
                'Tab order is the same; one wide and one narrow layout suffice.',
            );
            await page.goto(themed(home, theme));
            await fontsReady(page);

            const missing: string[] = [];
            const seen = new Set<string>();

            for (let step = 0; step < 60; step++) {
                await page.keyboard.press('Tab');
                const focused = await page.evaluate(() => {
                    const element =
                        document.activeElement as HTMLElement | null;
                    if (!element || element === document.body) {
                        return null;
                    }
                    const style = getComputedStyle(element);
                    const outline =
                        style.outlineStyle !== 'none' &&
                        parseFloat(style.outlineWidth) >= 2;
                    const ring = style.boxShadow !== 'none';
                    // Desktop SiteNav links use the gliding charcoal underline
                    // rail as their focus indicator instead of a focus box.
                    const navRail = Boolean(
                        element
                            .closest('nav[aria-label="Main"]')
                            ?.querySelector(
                                '[data-nav-hover-rail][data-visible="true"]',
                            ),
                    );
                    const path = [];
                    for (
                        let e: Element | null = element;
                        e;
                        e = e.parentElement
                    ) {
                        path.unshift(
                            e.tagName +
                                Array.from(
                                    e.parentElement?.children ?? [],
                                ).indexOf(e),
                        );
                    }

                    return {
                        key: path.join('/'),
                        name: `${element.tagName} "${(element.textContent || element.getAttribute('aria-label') || '').trim().slice(0, 40)}"`,
                        visible: outline || ring || navRail,
                    };
                });

                if (!focused || seen.has(focused.key)) {
                    break;
                }
                seen.add(focused.key);
                if (!focused.visible) {
                    missing.push(focused.name);
                }
            }

            expect(seen.size).toBeGreaterThan(10);
            expect(missing).toEqual([]);
        });
    });
}

test('cards, grid and category illustrations show artwork whole', async ({
    page,
}) => {
    await page.goto(themed('/styleguide', 'birch-shore'));
    await loadEverything(page);

    const { count, found } = await findCroppedArtwork(
        page,
        ['#artwork-card', '#gallery', '#category-cards', '#turn-it-over']
            .map((section) => `${section} img`)
            .join(', '),
    );
    expect(count).toBeGreaterThan(10);
    expect(found).toEqual([]);
});

test('the skip link moves focus to the main content', async ({ page }) => {
    await page.goto(themed(home, 'morning-mist'));

    await page.keyboard.press('Tab');
    const skip = page.getByRole('link', { name: 'Skip to content' });
    await expect(skip).toBeFocused();
    await expect(skip).toBeInViewport();

    await page.keyboard.press('Enter');
    await expect(page.getByRole('main')).toBeFocused();
});

test('the studio keeps its own look, without a site theme', async ({
    page,
}) => {
    await page.goto(`/login?theme=blue-hour`);

    await expect(page.locator('[data-theme]')).toHaveCount(0);
    await expect(page.locator('[data-scheme]')).toHaveCount(0);
    expect(
        await page.evaluate(() =>
            Array.from(document.querySelectorAll('link[rel=stylesheet]')).some(
                (link) =>
                    (link as HTMLLinkElement).href.includes('/css/themes/'),
            ),
        ),
    ).toBe(false);
});

test('a dark system setting does not change a light theme', async ({
    page,
}) => {
    const colours = async () => {
        await page.goto(themed(home, 'birch-shore'));
        await fontsReady(page);

        return page.evaluate(() => {
            const scope = document.querySelector('#app [data-theme]')!;
            return {
                scheme: document.documentElement.dataset.scheme,
                colorScheme: getComputedStyle(document.documentElement)
                    .colorScheme,
                page: getComputedStyle(scope).backgroundColor,
                text: getComputedStyle(scope).color,
                panel: getComputedStyle(
                    document.querySelector('[data-variant=glass]')!,
                ).backgroundColor,
            };
        });
    };

    await page.emulateMedia({ colorScheme: 'light' });
    const light = await colours();
    await page.emulateMedia({ colorScheme: 'dark' });
    const dark = await colours();

    expect(light.scheme).toBe('light');
    expect(dark).toEqual(light);
});

test.describe('with reduced motion', () => {
    test.use({ reducedMotion: 'reduce' });

    test('the page does not animate', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto(themed(home, 'morning-mist'));
        await fontsReady(page);

        // Turn the piece over, then open the menu: both would animate.
        await page.getByRole('radio', { name: 'Reverse' }).click();
        await page.getByRole('button', { name: 'Open menu' }).click();
        await expect(page.getByRole('dialog')).toBeVisible();

        const animated = await page.evaluate(() =>
            Array.from(document.querySelectorAll('*'))
                .filter((element) => {
                    const style = getComputedStyle(element);
                    return (
                        style.animationName !== 'none' &&
                        parseFloat(style.animationDuration) > 0
                    );
                })
                .map(
                    (element) =>
                        `${element.tagName} ${element.getAttribute('data-slot') ?? ''} ${getComputedStyle(element).animationName}`,
                ),
        );
        expect(animated).toEqual([]);
    });
});

/**
 * The featured pieces (FeaturedPieces): the sample page has five, of
 * different shapes, with descriptions of different lengths or none and
 * some with something to buy.
 */
function featuredParts(page: Page) {
    const section = page.locator('[data-slot="featured-pieces"]');

    return {
        section,
        picker: section.getByRole('group', { name: 'Featured pieces' }),
        buttons: section
            .getByRole('group', { name: 'Featured pieces' })
            .getByRole('button'),
        words: section.locator('[data-slot="featured-words"][data-shown]'),
        stage: section.locator('[data-slot="featured-stage"]'),
        picture: section.locator('[data-slot="featured-stage"] a img'),
    };
}

test('the featured pieces are shown one at a time, and the picker changes picture, title, link and what can be bought together', async ({
    page,
}) => {
    await page.goto(themed(home, 'morning-mist'));
    await fontsReady(page);

    const { section, picker, buttons, words, stage, picture } =
        featuredParts(page);

    await expect(buttons).toHaveCount(5);
    await expect(buttons.first()).toHaveAttribute('aria-current', 'true');
    await expect(buttons.first()).toHaveAccessibleName(
        'Sample painting one, 1 of 5',
    );
    await expect(section.locator('[aria-current="true"]')).toHaveCount(1);

    // One piece at a time: one heading, one picture, one way to the piece.
    await expect(section.getByRole('heading', { level: 2 })).toHaveCount(1);
    await expect(
        section.getByRole('heading', { level: 2, name: 'Sample painting one' }),
    ).toBeVisible();
    await expect(picture).toHaveCount(1);
    await expect(picture).toHaveAttribute('src', /painting-portrait/);
    await expect(words.locator('[data-test="commerce-flags"]')).toHaveCount(0);

    // Targets of at least 24 pixels, in one row at this width.
    const targets = await buttons.evaluateAll((elements) =>
        elements.map((element) => {
            const box = element.getBoundingClientRect();

            return { width: box.width, height: box.height, top: box.top };
        }),
    );
    for (const target of targets) {
        expect(target.width).toBeGreaterThanOrEqual(24);
        expect(target.height).toBeGreaterThanOrEqual(24);
        expect(target.top).toBe(targets[0].top);
    }

    // The section, the stage and the picker: where each is and its size.
    const sizeOf = async () => {
        const box = await section.boundingBox();
        const stageBox = await stage.boundingBox();
        const pickerBox = await picker.boundingBox();

        return [
            box?.width,
            box?.height,
            stageBox?.width,
            stageBox?.height,
            pickerBox && box ? pickerBox.x - box.x : undefined,
            pickerBox && box ? pickerBox.y - box.y : undefined,
            pickerBox?.width,
            pickerBox?.height,
        ];
    };
    const before = await sizeOf();
    const address = page.url();

    // The picker is in the section's lower left corner, under the words:
    // beside the picture where the words are beside it, and under both
    // where the picture comes first and the words follow it.
    const placed = async () =>
        section.evaluate((element) => {
            const box = (selector: string) =>
                element.querySelector(selector)!.getBoundingClientRect();
            const all = element.getBoundingClientRect();
            const pickerBox = box('[data-slot="featured-picker"]');
            const wordsBox = box('[data-slot="featured-words"][data-shown]');
            const stageBox = box('[data-slot="featured-stage"]');
            const beside = stageBox.left >= wordsBox.right;

            return {
                left: Math.abs(pickerBox.left - wordsBox.left) <= 5,
                lowerHalf: pickerBox.top > all.top + all.height / 2,
                underTheWords: pickerBox.top >= wordsBox.bottom,
                clearOfThePicture: beside
                    ? pickerBox.right <= stageBox.left
                    : pickerBox.top >= stageBox.bottom,
                wordsBesideOrUnderThePicture:
                    beside || wordsBox.top >= stageBox.bottom,
            };
        });
    const inItsCorner = {
        left: true,
        lowerHalf: true,
        underTheWords: true,
        clearOfThePicture: true,
        wordsBesideOrUnderThePicture: true,
    };
    expect(await placed()).toEqual(inItsCorner);

    await buttons.nth(1).click();

    await expect(buttons.nth(1)).toHaveAttribute('aria-current', 'true');
    await expect(section.locator('[aria-current="true"]')).toHaveCount(1);
    await expect(
        section.getByRole('heading', { level: 2, name: 'Sample stone one' }),
    ).toBeVisible();
    await expect(section.getByRole('heading', { level: 2 })).toHaveCount(1);
    await expect(picture).toHaveAttribute('src', /stone-wide/);
    await expect(picture).toHaveAttribute(
        'alt',
        'Placeholder: a wide painted stone',
    );
    await expect(words.locator('[data-flag="original"]')).toHaveText(
        'Original: $000',
    );
    await expect(words.locator('[data-flag="print"]')).toHaveText(
        'Print: from $00',
    );
    await expect(section.locator('[aria-live="polite"]')).toHaveText(
        'Showing Sample stone one, 2 of 5',
    );
    // Local to the page: no visit, no change of address.
    expect(page.url()).toBe(address);

    // Each in turn: the section and the stage keep one size and the
    // picker its place, clear of the words however long they are, and the
    // picture is whole, inside the stage and never enlarged.
    for (let index = 0; index < 5; index++) {
        await buttons.nth(index).click();
        await expect(buttons.nth(index)).toHaveAttribute(
            'aria-current',
            'true',
        );
        await expect(stage.locator('> div')).toHaveCount(1);
        expect(await sizeOf()).toEqual(before);
        expect(await placed()).toEqual(inItsCorner);

        const fit = await picture.evaluate((image: HTMLImageElement) => {
            const box = image.getBoundingClientRect();
            const outer = image
                .closest('[data-slot="featured-stage"]')!
                .getBoundingClientRect();

            return {
                inside:
                    box.left >= outer.left - 1 &&
                    box.right <= outer.right + 1 &&
                    box.top >= outer.top - 1 &&
                    box.bottom <= outer.bottom + 1,
                enlarged: box.width > Number(image.getAttribute('width')) + 1,
            };
        });
        expect(fit).toEqual({ inside: true, enlarged: false });
    }

    const artwork = await findCroppedArtwork(
        page,
        '[data-slot="featured-pieces"] img',
    );
    expect(artwork.found).toEqual([]);
});

test('the featured picker is one stop for the keyboard, and the arrows go round', async ({
    page,
}, testInfo) => {
    test.skip(
        testInfo.project.name === 'mobile',
        'The keys are the same at every width.',
    );
    await page.goto(themed(home, 'blue-hour'));
    await fontsReady(page);

    const { section, buttons } = featuredParts(page);
    const title = section.getByRole('heading', { level: 2 });

    await buttons.first().focus();
    await page.keyboard.press('ArrowRight');
    await expect(buttons.nth(1)).toBeFocused();
    await expect(buttons.nth(1)).toHaveAttribute('aria-current', 'true');
    await expect(title).toHaveText('Sample stone one');
    expect(
        await buttons.nth(1).evaluate((element) => {
            const style = getComputedStyle(element);

            return (
                style.outlineStyle !== 'none' &&
                parseFloat(style.outlineWidth) >= 2
            );
        }),
    ).toBe(true);

    await page.keyboard.press('End');
    await expect(buttons.nth(4)).toBeFocused();
    await expect(title).toHaveText('Sample painting two');

    await page.keyboard.press('ArrowRight');
    await expect(buttons.first()).toBeFocused();
    await expect(title).toHaveText('Sample painting one');

    await page.keyboard.press('ArrowLeft');
    await expect(buttons.nth(4)).toBeFocused();

    await page.keyboard.press('Home');
    await expect(buttons.first()).toBeFocused();

    // One stop: the others are reached by the arrows. It comes after the
    // piece's words, as it is seen: Tab goes on to the picture, and back
    // from the picker is the way to the piece.
    expect(
        await buttons.evaluateAll((elements) =>
            elements.map((element) => (element as HTMLElement).tabIndex),
        ),
    ).toEqual([0, -1, -1, -1, -1]);
    await page.keyboard.press('Tab');
    await expect(
        section.locator('[data-slot="featured-stage"] a'),
    ).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await expect(buttons.first()).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await expect(
        section.getByRole('link', { name: /View the piece/ }),
    ).toBeFocused();
});

test.describe('the featured pieces with reduced motion', () => {
    test.use({ reducedMotion: 'reduce' });

    test('another piece replaces the one on show at once', async ({ page }) => {
        await page.goto(themed(home, 'morning-mist'));
        await fontsReady(page);

        const { section, buttons, stage, picture } = featuredParts(page);

        await buttons.nth(2).click();
        await expect(section.getByRole('heading', { level: 2 })).toHaveText(
            'Sample stone three',
        );
        await expect(picture).toHaveAttribute('src', /stone-tall/);
        // Nothing is kept to fade out, and nothing animates.
        await expect(stage.locator('> div')).toHaveCount(1);
        expect(
            await section.evaluate(
                (element) =>
                    [element, ...element.querySelectorAll('*')].filter(
                        (part) => {
                            const style = getComputedStyle(part);

                            return (
                                style.animationName !== 'none' &&
                                parseFloat(style.animationDuration) > 0
                            );
                        },
                    ).length,
            ),
        ).toBe(0);
    });
});
