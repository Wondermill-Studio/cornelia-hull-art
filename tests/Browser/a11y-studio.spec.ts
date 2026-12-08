import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import { accessibilityFindings, firefoxCrashes } from './a11y-support';
import type { KnownFinding } from './a11y-support';
import { createPiece, editUrl } from './artwork-support';
import { signedInAs, test } from './auth';
import { settle } from './support';

/**
 * The automated accessibility check (axe-core, WCAG 2.1 A and AA) on the
 * studio's main screens, as the owner, who sees all of them: on the laptop
 * window and on the phone, where the menu and the layout differ. Read-only
 * but for one piece of its own.
 *
 * It supplements the review by a person with keyboard and screen reader;
 * it does not replace it (a11y-support.ts).
 */

/**
 * Findings left as they are for the design refinement, each recorded in
 * docs/project-status.md. Empty when there are none.
 */
const known: KnownFinding[] = [];

test.beforeEach(({ browserName }, testInfo) => {
    test.skip(
        testInfo.project.name === 'tablet',
        'the laptop and the phone cover both layouts',
    );
    test.skip(browserName === 'firefox', firefoxCrashes);
});

async function check(page: Page): Promise<void> {
    await settle(page);
    expect(await accessibilityFindings(page, { known })).toEqual([]);
}

test.describe('signed out', () => {
    test.use({ storageState: { cookies: [], origins: [] } });

    test('the sign-in screen', async ({ page }) => {
        await page.goto('/login');
        await expect(
            page.getByRole('button', { name: /sign in|log in/i }).first(),
        ).toBeVisible();
        await check(page);
    });
});

test.describe('signed in', () => {
    test.use({ storageState: signedInAs('owner') });

    for (const [name, path, heading] of [
        ['Home', '/studio', /^Hello/],
        ['Artwork', '/studio/artwork', 'Artwork'],
        ['Add a piece, first step', '/studio/artwork/add', 'Add a piece'],
        ['Made to order', '/studio/made-to-order', 'Made to order'],
        ['Pages', '/studio/pages', 'Pages'],
        ['Site settings', '/studio/site-settings', 'Site settings'],
        ['People', '/studio/people', 'People'],
        ['Messages', '/studio/messages', 'Messages'],
        // The list; one order's page, which needs an order, is checked
        // with the shop on (shop-orders.spec.ts).
        ['Orders', '/studio/orders', 'Orders'],
        ['Requests', '/studio/requests', 'Requests'],
    ] as const) {
        test(name, async ({ page }) => {
            await page.goto(path);
            await expect(
                page.getByRole('heading', { level: 1, name: heading }),
            ).toBeVisible();
            await check(page);
        });
    }

    test('the editor of a piece', async ({ page, request }, testInfo) => {
        const piece = await createPiece(request, {
            title: `Checked for accessibility ${testInfo.project.name} ${testInfo.repeatEachIndex}`,
        });

        await page.goto(editUrl(piece.id));
        await expect(page.getByRole('textbox', { name: /^Title/ })).toHaveValue(
            piece.title,
        );
        await check(page);
    });

    test('the editor of a page', async ({ page }) => {
        await page.goto('/studio/pages');
        await page
            .getByRole('list', { name: 'Pages' })
            .getByRole('link', { name: 'About' })
            .click();
        await expect(page).toHaveURL(/\/studio\/pages\/\d+\/edit$/);
        await expect(page.getByLabel('Title')).toHaveValue('About');
        await check(page);
    });
});
