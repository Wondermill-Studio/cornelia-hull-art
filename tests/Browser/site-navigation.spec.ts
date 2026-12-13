import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { themed } from './support';
import type { ThemeSlug } from './support';

/**
 * Site header navigation on the sample home page: the link bar on wider
 * screens, the menu sheet on phones.
 */

const home = themed('/styleguide/home', 'morning-mist');

test.describe('wide screens', () => {
    test.beforeEach(({ page }) =>
        page.setViewportSize({ width: 1280, height: 800 }),
    );

    test('show the main navigation with the current page marked', async ({
        page,
    }) => {
        await page.goto(home);
        const nav = page
            .getByRole('banner')
            .getByRole('navigation', { name: 'Main' });

        await expect(nav).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Open menu' }),
        ).toBeHidden();
        await expect(nav.getByRole('link', { name: 'Home' })).toHaveAttribute(
            'aria-current',
            'page',
        );
        for (const name of ['Gallery', 'About', 'Contact']) {
            await expect(nav.getByRole('link', { name })).not.toHaveAttribute(
                'aria-current',
            );
        }
    });
});

test.describe('phones', () => {
    test.beforeEach(({ page }) =>
        page.setViewportSize({ width: 390, height: 844 }),
    );

    test('move the navigation into a menu', async ({ page }) => {
        await page.goto(home);

        await expect(
            page.getByRole('banner').getByRole('navigation', { name: 'Main' }),
        ).toBeHidden();
        const trigger = page.getByRole('button', { name: 'Open menu' });
        await expect(trigger).toBeVisible();
        const box = await trigger.boundingBox();
        expect(box?.width).toBeGreaterThanOrEqual(44);
        expect(box?.height).toBeGreaterThanOrEqual(44);
    });

    test('the menu works from the keyboard and gives focus back', async ({
        page,
    }) => {
        await page.goto(home);
        await expect(
            page.getByRole('button', { name: 'Open menu' }),
        ).toBeVisible();
        // While the menu is open the rest of the page is hidden from the
        // accessibility tree, so find the button by its markup.
        const trigger = page.locator('header button[aria-haspopup=dialog]');

        await trigger.focus();
        await page.keyboard.press('Enter');
        const menu = page.getByRole('dialog', { name: 'Menu' });
        await expect(menu).toBeVisible();
        await expect(trigger).toHaveAttribute('aria-expanded', 'true');

        const links = menu
            .getByRole('navigation', { name: 'Main' })
            .getByRole('link');
        await expect(links).toHaveText(['Home', 'Gallery', 'About', 'Contact']);
        await expect(links.first()).toHaveAttribute('aria-current', 'page');

        // Focus moves into the menu and stays there.
        for (let step = 0; step < 8; step++) {
            await page.keyboard.press('Tab');
            expect(
                await menu.evaluate((dialog) =>
                    dialog.contains(document.activeElement),
                ),
            ).toBe(true);
        }

        await page.keyboard.press('Escape');
        await expect(menu).toBeHidden();
        await expect(trigger).toBeFocused();
        await expect(trigger).toHaveAttribute('aria-expanded', 'false');
    });

    test('following a link in the menu closes it', async ({ page }) => {
        await page.goto(home);

        await page.getByRole('button', { name: 'Open menu' }).click();
        const menu = page.getByRole('dialog', { name: 'Menu' });
        await menu.getByRole('link', { name: 'About' }).click();

        await expect(menu).toBeHidden();
        await expect(page).toHaveURL(/#about$/);
        await expect(page.locator('#about')).toBeInViewport();
    });

    test('the menu has a close button', async ({ page }) => {
        await page.goto(home);
        await page.getByRole('button', { name: 'Open menu' }).click();
        const trigger = page.locator('header button[aria-haspopup=dialog]');

        const menu = page.getByRole('dialog', { name: 'Menu' });
        await menu.getByRole('button', { name: 'Close' }).click();

        await expect(menu).toBeHidden();
        await expect(trigger).toBeFocused();
    });

    test('opened by a press, the menu draws no focus ring on its close button, pressed or not', async ({
        page,
    }) => {
        await page.goto(home);
        await page.getByRole('button', { name: 'Open menu' }).click();
        const trigger = page.locator('header button[aria-haspopup=dialog]');
        const menu = page.getByRole('dialog', { name: 'Menu' });
        const close = menu.getByRole('button', { name: 'Close' });
        await expect(menu).toBeVisible();

        // Focus is in the dialog, on the menu itself: no control looks
        // chosen, and nothing is drawn around the menu or the button.
        await expect(menu).toBeFocused();
        await expect(close).not.toBeFocused();
        for (const part of [menu, close]) {
            await expect(part).toHaveCSS('outline-style', 'none');
        }
        await expect(close).toHaveCSS('box-shadow', 'none');

        // Held down, the button has focus and still no ring.
        await close.hover();
        await page.mouse.down();
        await expect(close).toBeFocused();
        await expect(close).toHaveCSS('outline-style', 'none');
        await expect(close).toHaveCSS('box-shadow', 'none');
        await page.mouse.up();

        await expect(menu).toBeHidden();
        await expect(trigger).toBeFocused();

        // Opened by a press, the keyboard still works inside it: Tab goes
        // to its first link and stays in the menu; Escape gives focus back.
        await page.getByRole('button', { name: 'Open menu' }).click();
        await expect(menu).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(menu.getByRole('link').first()).toBeFocused();
        for (let step = 0; step < 8; step++) {
            await page.keyboard.press('Tab');
            expect(
                await menu.evaluate((dialog) =>
                    dialog.contains(document.activeElement),
                ),
            ).toBe(true);
        }
        await page.keyboard.press('Escape');
        await expect(menu).toBeHidden();
        await expect(trigger).toBeFocused();
    });

    test('opened from the keyboard, the close button has focus and a round, visible ring', async ({
        page,
    }) => {
        await page.goto(home);
        await expect(
            page.getByRole('button', { name: 'Open menu' }),
        ).toBeVisible();
        const trigger = page.locator('header button[aria-haspopup=dialog]');

        await trigger.focus();
        await page.keyboard.press('Enter');
        const menu = page.getByRole('dialog', { name: 'Menu' });
        const close = menu.getByRole('button', { name: 'Close' });
        await expect(menu).toBeVisible();

        await expect(close).toBeFocused();
        await expect(close).toHaveCSS('outline-style', 'solid');
        await expect(close).toHaveCSS('outline-width', '2px');
        // A circle, not a rectangle, and in the theme's focus colour: the
        // same as the ring on a link in the menu.
        const shape = await close.evaluate((button) => {
            const style = getComputedStyle(button);

            return {
                round: parseFloat(style.borderRadius) >= button.offsetWidth / 2,
                colour: style.outlineColor,
            };
        });
        expect(shape.round).toBe(true);
        await page.keyboard.press('Tab');
        const link = menu.getByRole('link').first();
        await expect(link).toBeFocused();
        await expect(link).toHaveCSS('outline-color', shape.colour);

        await page.keyboard.press('Escape');
        await expect(menu).toBeHidden();
        await expect(trigger).toBeFocused();
    });
});

/**
 * The row of links never wraps, and never leaves the header: where the
 * whole row does not fit beside the signature the links are in the menu.
 * `?nav=full` is the longest navigation the site itself can have, and
 * `?cart=2` a cart with two things in it.
 */
test.describe('the row fits or the menu takes its place', () => {
    const full = (theme: ThemeSlug, cart = '') =>
        `/styleguide/home?theme=${theme}&nav=full${cart}`;

    /** What the header shows, and whether anything in it is out of line. */
    function headerState(page: Page) {
        return page.evaluate(() => {
            const header = document.querySelector('header')!;
            const inner = header.firstElementChild!.getBoundingClientRect();
            const nav = header.querySelector('nav');
            const row =
                nav !== null && getComputedStyle(nav).display !== 'none';
            const links = row ? Array.from(nav.querySelectorAll('a')) : [];
            const tops = links.map((link) =>
                Math.round(link.getBoundingClientRect().top),
            );
            const brand = header
                .querySelector('[data-brand-signature]')!
                .getBoundingClientRect();

            return {
                row,
                menu: Array.from(header.querySelectorAll('button')).some(
                    (button) =>
                        button.textContent?.includes('Open menu') &&
                        getComputedStyle(button.parentElement!).display !==
                            'none',
                ),
                // Every link on the one line, each one line tall.
                oneLine:
                    new Set(tops).size <= 1 &&
                    links.every(
                        (link) => link.getBoundingClientRect().height < 40,
                    ),
                // The row ends inside the header's own width and begins
                // clear of the signature.
                inside: links.every((link) => {
                    const box = link.getBoundingClientRect();

                    return (
                        box.right <= inner.right + 0.5 &&
                        box.left >= brand.right + 8
                    );
                }),
                sideways:
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            };
        });
    }

    for (const cart of ['', '&cart=22']) {
        test(`at every width, with ${cart ? 'a full' : 'an empty'} cart`, async ({
            page,
        }) => {
            for (const width of [768, 800, 834, 900, 1023, 1024, 1280]) {
                await page.setViewportSize({ width, height: 700 });

                // The widest and the narrowest of the five themes' type.
                for (const theme of ['rose-dawn', 'birch-shore'] as const) {
                    await page.goto(full(theme, cart));
                    await page.evaluate(() => document.fonts.ready);
                    const state = await headerState(page);
                    const at = `${theme} at ${width}`;

                    expect(state.sideways, at).toBe(0);
                    // One or the other, never both and never neither.
                    expect(state.row, at).toBe(!state.menu);
                    expect(state.row, at).toBe(width >= 1024);
                    expect(state.oneLine, at).toBe(true);
                    expect(state.inside, at).toBe(true);
                }
            }
        });
    }

    test('a short navigation keeps its row on a tablet', async ({ page }) => {
        await page.setViewportSize({ width: 768, height: 1024 });
        await page.goto(themed('/styleguide/home', 'rose-dawn') + '&cart=22');
        await page.evaluate(() => document.fonts.ready);
        const state = await headerState(page);

        expect(state).toMatchObject({
            row: true,
            menu: false,
            oneLine: true,
            inside: true,
            sideways: 0,
        });
    });

    test('keyboard focus on a link shows the ring as well as the rail; a pointer shows the rail alone', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await page.goto(full('morning-mist'));
        const link = page
            .getByRole('banner')
            .getByRole('navigation', { name: 'Main' })
            .getByRole('link', { name: 'Gallery' });
        const outline = () =>
            link.evaluate((element) => {
                const style = getComputedStyle(element);

                return `${style.outlineStyle} ${style.outlineWidth}`;
            });
        const rail = page.locator('[data-nav-hover-rail]');

        await link.hover();
        await expect(rail).toHaveAttribute('data-visible', 'true');
        expect(await outline()).not.toContain('2px');

        // By the keyboard, from the link before it.
        await page.mouse.move(0, 400);
        await page
            .getByRole('banner')
            .getByRole('navigation', { name: 'Main' })
            .getByRole('link', { name: 'Home' })
            .focus();
        await page.keyboard.press('Tab');
        await expect(link).toBeFocused();
        await expect(rail).toHaveAttribute('data-visible', 'true');
        expect(await outline()).toBe('solid 2px');
    });
});

/**
 * The cart in a narrow header: a bag with the number of things in it,
 * beside the menu button, only while the cart holds something.
 */
test.describe('the cart in a narrow header', () => {
    const cart = (page: Page) => page.locator('header [data-header-cart]');

    test('an empty cart leaves no sign, at any width', async ({ page }) => {
        for (const width of [390, 834, 1280]) {
            await page.setViewportSize({ width, height: 800 });
            await page.goto(themed('/styleguide/home', 'morning-mist'));

            await expect(cart(page)).toHaveCount(0);
            await expect(
                page.getByRole('banner').getByRole('link', { name: /cart/i }),
            ).toHaveCount(0);
        }
    });

    test('with things in it, the cart stands beside the menu button', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto(
            `${themed('/styleguide/home', 'morning-mist')}&nav=full&cart=2`,
        );
        const link = page
            .getByRole('banner')
            .getByRole('link', { name: 'Cart, 2 items' });

        await expect(link).toBeVisible();
        await expect(link).toHaveText('2');
        await expect(link).toHaveAttribute('href', '#cart');
        const box = (await link.boundingBox())!;
        const menu = (await page
            .getByRole('button', { name: 'Open menu' })
            .boundingBox())!;
        expect(box.width).toBeGreaterThanOrEqual(44);
        expect(box.height).toBeGreaterThanOrEqual(44);
        expect(box.x + box.width).toBeLessThanOrEqual(menu.x + 0.5);
        expect(Math.abs(box.y - menu.y)).toBeLessThan(1);
        expect(
            await page.evaluate(
                () =>
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            ),
        ).toBe(0);

        // The menu still has the cart, by its words.
        await page.getByRole('button', { name: 'Open menu' }).click();
        await expect(
            page
                .getByRole('dialog', { name: 'Menu' })
                .getByRole('link', { name: 'Cart (2)' }),
        ).toBeVisible();
    });

    test('one thing is "1 item"; and a tablet with the menu has the cart too', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 834, height: 1100 });
        await page.goto(
            `${themed('/styleguide/home', 'blue-hour')}&nav=full&cart=1`,
        );

        await expect(
            page
                .getByRole('banner')
                .getByRole('link', { name: 'Cart, 1 item' }),
        ).toBeVisible();
    });

    test('where the row shows, the cart is a link in it and there is no bag', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await page.goto(
            `${themed('/styleguide/home', 'morning-mist')}&nav=full&cart=2`,
        );

        await expect(cart(page)).toBeHidden();
        await expect(
            page
                .getByRole('banner')
                .getByRole('navigation', { name: 'Main' })
                .getByRole('link', { name: 'Cart (2)' }),
        ).toBeVisible();
    });
});
