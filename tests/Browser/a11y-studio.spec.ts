import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import { accessibilityFindings, firefoxCrashes } from './a11y-support';
import type { KnownFinding } from './a11y-support';
import { createPiece, editUrl } from './artwork-support';
import { signedInAs, test } from './auth';
import { settle } from './support';

/**
 * The automated accessibility check (axe-core, WCAG 2.2 A and AA) on the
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
    // Checked once whatever is opening (a menu, a question) has finished
    // fading in: part of the way, its words are as faint as the fade, and
    // headless WebKit in the test container, drawing a few frames a second,
    // was twice caught at the start of one (11 December 2026: the filter
    // menu, then the question before a collection is removed, 4.43:1 on a
    // white not yet white). Endless animations are not waited for.
    await page.evaluate(() =>
        Promise.allSettled(
            document
                .getAnimations()
                .filter((animation) =>
                    Number.isFinite(
                        Number(animation.effect?.getComputedTiming().endTime),
                    ),
                )
                .map((animation) => animation.finished),
        ),
    );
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

    test('the editor of a piece that is for sale', async ({
        page,
        request,
    }, testInfo) => {
        const piece = await createPiece(request, {
            title: `For sale, checked ${testInfo.project.name} ${testInfo.repeatEachIndex}`,
        });

        await page.goto(editUrl(piece.id));
        await page
            .getByRole('radio', { name: 'For sale', exact: true })
            .check();
        await expect(
            page.getByRole('group', { name: 'Is it still available?' }),
        ).toBeVisible();
        await check(page);
    });

    test('the Artwork list with filters on and a menu open', async ({
        page,
    }) => {
        await page.goto('/studio/artwork?state=draft&purchase=for-sale');
        await page.getByRole('button', { name: /^Collection:/ }).click();
        const menu = page.getByRole('menu');
        await expect(menu).toBeVisible();
        await check(page);
    });

    test('Site settings, asking before a collection is removed', async ({
        page,
    }) => {
        await page.goto('/studio/site-settings');
        await page
            .getByRole('button', { name: 'Remove Stones', exact: true })
            .click();
        await expect(page.getByRole('alertdialog')).toContainText(
            'Remove “Stones”?',
        );
        await check(page);
        await page.keyboard.press('Escape');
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
