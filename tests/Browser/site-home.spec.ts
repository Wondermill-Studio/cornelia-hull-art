import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { themed, themes } from './support';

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

/** Scrolls through the page so lazy images load, then waits for them. */
async function loadEverything(page: Page): Promise<void> {
    await page.evaluate(async () => {
        for (let y = 0; y < document.body.scrollHeight; y += 400) {
            window.scrollTo(0, y);
            await new Promise((resolve) => requestAnimationFrame(resolve));
        }
        window.scrollTo(0, 0);
    });
    // Images that are not rendered (a hidden face) are never fetched.
    await page.waitForFunction(() =>
        Array.from(document.images)
            .filter((image) => image.getClientRects().length > 0)
            .every((image) => image.complete),
    );
}

/**
 * Artwork images matching the selector that are cropped, distorted, clipped
 * by an ancestor or missing their size. Scenery (/themes/) is left out: it
 * may be cropped.
 */
async function findCroppedArtwork(
    page: Page,
    selector: string,
): Promise<{ count: number; found: string[] }> {
    return page.evaluate((selector) => {
        const found: string[] = [];
        const artwork = Array.from(
            document.querySelectorAll<HTMLImageElement>(selector),
        ).filter(
            (image) =>
                !image.src.includes('/themes/') &&
                image.getClientRects().length > 0,
        );

        for (const image of artwork) {
            const box = image.getBoundingClientRect();
            const name = image.src.split('/').pop();
            const natural = image.naturalWidth / image.naturalHeight;
            const declared =
                Number(image.getAttribute('width')) /
                Number(image.getAttribute('height'));
            const shown = box.width / box.height;

            if (!image.getAttribute('width')) {
                found.push(`${name}: no width and height`);
            }
            if (Math.abs(declared - natural) / natural > 0.01) {
                found.push(`${name}: declared size is not the file's`);
            }
            if (Math.abs(shown - natural) / natural > 0.015) {
                found.push(`${name}: shown at ${shown}, is ${natural}`);
            }
            if (['cover', 'none'].includes(getComputedStyle(image).objectFit)) {
                found.push(`${name}: object-fit crops`);
            }

            // No ancestor that clips may cut it off.
            for (
                let parent = image.parentElement;
                parent;
                parent = parent.parentElement
            ) {
                if (getComputedStyle(parent).overflow === 'visible') {
                    continue;
                }
                const clip = parent.getBoundingClientRect();
                if (
                    box.left < clip.left - 0.5 ||
                    box.right > clip.right + 0.5 ||
                    box.top < clip.top - 0.5 ||
                    box.bottom > clip.bottom + 0.5
                ) {
                    found.push(`${name}: clipped by ${parent.tagName}`);
                }
            }
        }

        return { count: artwork.length, found };
    }, selector);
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
            const scheme = theme === 'alpine-dusk' ? 'dark' : 'light';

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
                        visible: outline || ring,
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
    await page.goto(themed('/styleguide', 'winter-birches'));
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
    await page.goto(themed(home, 'misty-lake'));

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
    await page.goto(`/login?theme=alpine-dusk`);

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
        await page.goto(themed(home, 'winter-birches'));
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
        await page.goto(themed(home, 'misty-lake'));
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
