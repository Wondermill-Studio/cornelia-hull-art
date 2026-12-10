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
});
