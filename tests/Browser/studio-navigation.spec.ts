import type { Page } from '@playwright/test';
import { expect } from '@playwright/test';
import type { Role } from './auth';
import { account, signedInAs, test } from './auth';

/**
 * The studio menu: what each role sees, what an editor is refused, and the
 * menu's forms on laptop, tablet and phone. The menu only reflects the
 * permissions; the server enforces them (the PHP route-by-role test walks
 * every address).
 */

const everything = [
    'Home',
    'Artwork',
    'Made to order',
    'Pages',
    // Visitors' messages: owners and administrators only (D-150).
    'Messages',
    // Orders hold buyers' details: owners and administrators only (D-164).
    'Orders',
    // Requests and quotes hold requesters' details: the same people.
    'Requests',
    'Site settings',
    'People',
    'Activity',
    'My account',
    'View the site',
    'Sign out',
];

const expected: Record<Role, string[]> = {
    owner: everything,
    administrator: everything,
    editor: [
        'Home',
        'Artwork',
        'Made to order',
        'Pages',
        'My account',
        'View the site',
        'Sign out',
    ],
};

function studioMenu(page: Page) {
    return page.getByRole('navigation', { name: 'Studio' });
}

async function menuItems(page: Page): Promise<string[]> {
    const items = studioMenu(page).locator('a, button');

    return (await items.allInnerTexts()).map((text) =>
        text.replace(/\s+/g, ' ').trim(),
    );
}

const gate = { tag: '@gate' };

for (const role of ['owner', 'administrator', 'editor'] as const) {
    test.describe(`as ${role}`, () => {
        test.use({ storageState: signedInAs(role) });

        test(
            `the menu shows exactly what an ${role} may use`,
            role === 'editor' ? gate : {},
            async ({ page }, testInfo) => {
                test.skip(
                    testInfo.project.name === 'mobile',
                    'on a phone the menu is behind the Menu button; see below',
                );

                await page.goto('/studio');

                expect(await menuItems(page)).toEqual(expected[role]);
                await expect(
                    studioMenu(page).getByRole('link', { name: 'Home' }),
                ).toHaveAttribute('aria-current', 'page');
            },
        );
    });
}

test.describe('as editor', () => {
    test.use({ storageState: signedInAs('editor') });

    test(
        'an editor asking for Site settings, People or Activity by address is refused',
        gate,
        async ({ page }, testInfo) => {
            test.skip(
                testInfo.project.name !== 'desktop',
                'one viewport is enough',
            );

            for (const path of [
                '/studio/site-settings',
                '/studio/people',
                '/studio/activity',
            ]) {
                const response = await page.goto(path);

                expect(response?.status(), path).toBe(403);
                await expect(page.getByText('Not ready yet')).toHaveCount(0);
            }

            // Still signed in and allowed everything else.
            const home = await page.goto('/studio');
            expect(home?.status()).toBe(200);
        },
    );
});

test.describe('as administrator', () => {
    test.use({ storageState: signedInAs('administrator') });

    test('the current page is marked and the person is named', async ({
        page,
    }, testInfo) => {
        test.skip(
            testInfo.project.name === 'mobile',
            'see the phone menu test',
        );

        await page.goto('/studio/artwork');

        const menu = studioMenu(page);
        await expect(
            menu.getByRole('link', { name: 'Artwork' }),
        ).toHaveAttribute('aria-current', 'page');
        await expect(menu.locator('[aria-current="page"]')).toHaveCount(1);

        // On a laptop in the sidebar; on a tablet in the top bar.
        const admin = account('administrator');
        const person =
            testInfo.project.name === 'desktop'
                ? page.locator('[data-test="signed-in-person"]')
                : page.locator('[data-test="signed-in-person-bar"]');
        await expect(person).toBeVisible();
        await expect(person).toContainText(admin.name);
        await expect(person).toContainText(admin.roleLabel);

        await page.goto('/studio/account/appearance');
        await expect(
            menu.getByRole('link', { name: 'My account' }),
        ).toHaveAttribute('aria-current', 'page');
        await expect(
            page
                .getByRole('navigation', { name: 'My account' })
                .getByRole('link', { name: 'Light or dark' }),
        ).toHaveAttribute('aria-current', 'page');
    });

    test('View the site opens the public site in a new tab', async ({
        page,
    }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'desktop',
            'one viewport is enough',
        );

        await page.goto('/studio');
        // In a tab of its own, as "View on site" opens (AU-24): her place
        // in the studio stays where it was.
        const opened = page.waitForEvent('popup');
        await studioMenu(page)
            .getByRole('link', { name: 'View the site' })
            .click();
        const site = await opened;
        await expect(site).toHaveURL(/:\d+\/$/);
        await expect(page).toHaveURL(/\/studio$/);
        await site.close();
    });

    test('on a phone the menu opens from the Menu button and closes after choosing', async ({
        page,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'mobile', 'phone only');

        await page.goto('/studio');
        await expect(studioMenu(page)).toHaveCount(0);

        await page.getByRole('button', { name: 'Menu' }).click();
        const sheet = page.getByRole('dialog');
        await expect(sheet).toBeVisible();
        expect(await menuItems(page)).toEqual(everything);
        await expect(
            sheet.locator('[data-test="signed-in-person"]'),
        ).toContainText(account('administrator').roleLabel);

        await sheet.getByRole('link', { name: 'Pages' }).click();
        await expect(page).toHaveURL(/\/studio\/pages$/);
        await expect(sheet).toBeHidden();
        await expect(
            page.getByRole('heading', { level: 1, name: 'Pages' }),
        ).toBeVisible();
    });

    test('the menu works from the keyboard, with visible focus', async ({
        page,
    }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'desktop',
            'one viewport is enough',
        );

        await page.goto('/studio');

        // The first Tab reaches the skip link, which is then shown.
        await page.keyboard.press('Tab');
        const skip = page.getByRole('link', { name: 'Skip to main content' });
        await expect(skip).toBeFocused();
        await expect(skip).toBeVisible();

        // Then the menu, in order, each with a visible focus ring.
        for (const name of ['Home', 'Artwork', 'Made to order', 'Pages']) {
            await page.keyboard.press('Tab');
            const link = studioMenu(page).getByRole('link', { name });
            await expect(link).toBeFocused();
            expect(await focusIsVisible(page), `${name} shows focus`).toBe(
                true,
            );
        }

        // Enter follows the focused link.
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/\/studio\/pages$/);
        await expect(
            studioMenu(page).getByRole('link', { name: 'Pages' }),
        ).toHaveAttribute('aria-current', 'page');

        // The skip link moves focus past the menu into the page.
        await page.goto('/studio/pages');
        await page.keyboard.press('Tab');
        await expect(skip).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(page.locator('main#main')).toBeFocused();
    });
});

/** Whether the focused element draws a ring or outline. */
function focusIsVisible(page: Page): Promise<boolean> {
    return page.evaluate(() => {
        const element = document.activeElement;

        if (!element) {
            return false;
        }

        const style = getComputedStyle(element);
        const outline =
            style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0;
        const ring = style.boxShadow !== 'none' && style.boxShadow !== '';

        return outline || ring;
    });
}
