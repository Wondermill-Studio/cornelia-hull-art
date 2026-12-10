import { expect, test } from '@playwright/test';
import { themed } from './support';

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
                round:
                    parseFloat(style.borderRadius) >= button.offsetWidth / 2,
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
