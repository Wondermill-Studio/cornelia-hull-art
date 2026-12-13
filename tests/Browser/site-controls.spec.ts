import { expect, test } from '@playwright/test';
import { findWrongSquares, themed } from './support';

/**
 * FilterPills (radio group and links) on /styleguide, and TurnItOver on the
 * sample home page.
 */

test.describe('FilterPills as a radio group', () => {
    test('one tab stop; arrows, Home and End choose', async ({ page }) => {
        await page.goto(themed('/styleguide', 'birch-shore'));
        const group = page
            .getByRole('radiogroup', { name: 'Filter by category' })
            .first();
        const radios = group.getByRole('radio');
        const count = await radios.count();
        expect(count).toBeGreaterThan(2);

        // Only the chosen pill is in the tab order.
        await expect(radios.nth(0)).toHaveAttribute('aria-checked', 'true');
        await expect(radios.nth(0)).toHaveAttribute('tabindex', '0');
        for (let index = 1; index < count; index++) {
            await expect(radios.nth(index)).toHaveAttribute('tabindex', '-1');
        }

        await radios.nth(0).focus();

        await page.keyboard.press('ArrowRight');
        await expect(radios.nth(1)).toBeFocused();
        await expect(radios.nth(1)).toHaveAttribute('aria-checked', 'true');
        await expect(radios.nth(1)).toHaveAttribute('tabindex', '0');
        await expect(radios.nth(0)).toHaveAttribute('aria-checked', 'false');
        await expect(radios.nth(0)).toHaveAttribute('tabindex', '-1');

        await page.keyboard.press('End');
        await expect(radios.nth(count - 1)).toBeFocused();
        await expect(radios.nth(count - 1)).toHaveAttribute(
            'aria-checked',
            'true',
        );

        // Wraps around at either end.
        await page.keyboard.press('ArrowDown');
        await expect(radios.nth(0)).toBeFocused();
        await expect(radios.nth(0)).toHaveAttribute('aria-checked', 'true');
        await page.keyboard.press('ArrowLeft');
        await expect(radios.nth(count - 1)).toHaveAttribute(
            'aria-checked',
            'true',
        );

        await page.keyboard.press('Home');
        await expect(radios.nth(0)).toBeFocused();
        await expect(radios.nth(0)).toHaveAttribute('aria-checked', 'true');

        // Tab leaves the group instead of walking through it.
        await page.keyboard.press('Tab');
        expect(
            await group.evaluate((element) =>
                element.contains(document.activeElement),
            ),
        ).toBe(false);
    });

    test('a click chooses', async ({ page }) => {
        await page.goto(themed('/styleguide', 'morning-mist'));
        const group = page
            .getByRole('radiogroup', { name: 'Filter by category' })
            .first();
        const last = group.getByRole('radio').last();

        await last.click();
        await expect(last).toHaveAttribute('aria-checked', 'true');
        await expect(
            group.locator('[role=radio][aria-checked=true]'),
        ).toHaveCount(1);
    });
});

test('FilterPills as links mark the current one', async ({ page }) => {
    await page.goto(themed('/styleguide', 'blue-hour'));
    const nav = page.getByRole('navigation', { name: 'Gallery categories' });
    const links = nav.getByRole('link');

    expect(await links.count()).toBeGreaterThan(2);
    await expect(nav.locator('[aria-current=page]')).toHaveCount(1);
    await expect(nav.locator('[aria-current=page]')).toContainText('Stones');
    // Ordinary links: each is its own tab stop.
    for (const link of await links.all()) {
        await expect(link).not.toHaveAttribute('tabindex', '-1');
    }
});

test.describe('TurnItOver', () => {
    const home = themed('/styleguide/home', 'blue-hour');
    const front = 'Placeholder: the front of a painted stone';
    const reverse = 'Placeholder: the reverse of the same stone';

    test('shows both faces when there is room', async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await page.goto(home);

        await expect(page.getByRole('img', { name: front })).toBeVisible();
        await expect(page.getByRole('img', { name: reverse })).toBeVisible();
        await expect(
            page.getByRole('radiogroup', { name: 'Show a face of this piece' }),
        ).toBeHidden();

        // Two squares of one size, each covered by its photograph (D-274).
        const squares = await findWrongSquares(page, 'main');
        expect(squares.count).toBe(2);
        expect(squares.found).toEqual([]);

        // Each face is named under its photograph, so that the two read
        // as two faces of one piece.
        for (const [picture, name] of [
            [front, 'Front'],
            [reverse, 'Reverse'],
        ]) {
            const figure = page.getByRole('figure').filter({
                has: page.getByRole('img', { name: picture }),
            });
            const caption = figure.locator('figcaption');

            await expect(caption).toBeVisible();
            await expect(caption).toHaveText(name);
            const image = (await figure.getByRole('img').boundingBox())!;
            const words = (await caption.boundingBox())!;
            expect(words.y).toBeGreaterThanOrEqual(image.y + image.height);
        }
    });

    test('turns the piece over on a phone', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto(home);
        const switcher = page.getByRole('radiogroup', {
            name: 'Show a face of this piece',
        });

        await expect(page.getByRole('img', { name: front })).toBeVisible();
        await expect(page.getByRole('img', { name: reverse })).toBeHidden();
        // The pills name the faces here; nothing is said twice.
        await expect(page.locator('figcaption:visible')).toHaveCount(0);

        await switcher.getByRole('radio', { name: 'Front' }).focus();
        await page.keyboard.press('ArrowRight');
        await expect(
            switcher.getByRole('radio', { name: 'Reverse' }),
        ).toHaveAttribute('aria-checked', 'true');
        await expect(page.getByRole('img', { name: reverse })).toBeVisible();
        await expect(page.getByRole('img', { name: front })).toBeHidden();

        await switcher.getByRole('radio', { name: 'Front' }).click();
        await expect(page.getByRole('img', { name: front })).toBeVisible();
        await expect(page.getByRole('img', { name: reverse })).toBeHidden();
    });
});
