import { expect } from '@playwright/test';
import { editUrl, saveState } from './artwork-support';
import { signedInAs, test } from './auth';
import {
    expectNoSidewaysScroll,
    makePiece,
    open,
    openShop,
    titleFor,
} from './shop-support';
import { settle, watchForProblems } from './support';

/**
 * The studio's side of the shop, with the shop on (shop.setup.ts): how a
 * piece is offered, chosen on its form, decides what a visitor can do with
 * it; and the shop's part of Site settings says what it will do and
 * refuses what it cannot keep. Nothing here saves a site setting: the
 * other shop tests rely on the shop as shop.setup.ts left it.
 */

test.beforeAll(async ({ request }) => {
    await openShop(request);
});

test.describe('how a piece is offered', () => {
    test.use({ storageState: signedInAs('editor') });

    test('a piece changed to "Shown only" keeps its place on the site and loses its price and its button', async ({
        page,
        browser,
        request,
    }, testInfo) => {
        test.setTimeout(90_000);
        const problems = watchForProblems(page);
        const title = titleFor(testInfo, 'Offered Stone');
        const piece = await makePiece(request, title, 12000);

        // A visitor, in a browser of her own (not signed in). Said
        // outright: a context made here would otherwise start with the
        // editor's saved session, shared with every other test.
        const context = await browser.newContext({
            storageState: { cookies: [], origins: [] },
        });
        const visitor = await context.newPage();

        try {
            await open(visitor, `/artwork/${piece.slug}`);
            await expect(visitor.locator('main article')).toContainText('$120');
            await expect(
                visitor.getByRole('button', { name: `Add ${title} to cart` }),
            ).toBeVisible();

            await page.goto(editUrl(piece.id));
            await settle(page);
            const offered = page.getByRole('group', {
                name: 'Is the original for sale?',
            });
            await expect(
                offered.getByRole('radio', { name: 'For sale', exact: true }),
            ).toBeChecked();
            await expect(
                page.locator('[data-field="price"] input'),
            ).toHaveValue('120');
            await offered
                .locator('label')
                .filter({ hasText: 'Shown only' })
                .click();
            await expect(page.locator('[data-field="price"]')).toHaveCount(0);
            await expectNoSidewaysScroll(page);
            await page.getByRole('button', { name: 'Save changes' }).click();
            await expect(saveState(page)).toHaveAttribute(
                'data-status',
                'saved',
                { timeout: 15_000 },
            );

            await open(visitor, `/artwork/${piece.slug}`);
            await expect(
                visitor.getByRole('heading', { level: 1, name: title }),
            ).toBeVisible();
            await expect(visitor.locator('main article')).not.toContainText(
                '$',
            );
            await expect(
                visitor.getByRole('button', { name: /to cart/ }),
            ).toHaveCount(0);
        } finally {
            await context.close();
        }

        expect(problems).toEqual([]);
    });
});

test.describe('the shop in Site settings', () => {
    test.use({ storageState: signedInAs('administrator') });

    test('says what turning it off will do, and refuses a shipping rate that is not a number', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto('/studio/site-settings');
        await settle(page);

        const shop = page.locator('[data-test="shop-settings"]');
        const open = shop.getByRole('group', { name: 'Is the shop open?' });
        await expect(shop.getByRole('heading', { name: 'Shop' })).toBeVisible();
        await expect(open.getByRole('radio', { name: 'On' })).toBeChecked();
        await expect(shop.locator('[data-test="shop-warning"]')).toHaveCount(0);
        await expect(shop.getByLabel(/^Shipping, one rate/)).toHaveValue('15');
        for (const label of ['Shipping page', 'Returns page', 'Privacy page']) {
            await expect(shop.getByLabel(label)).toHaveValue('');
        }
        await expectNoSidewaysScroll(page);

        // Choosing Off says what Save would do; choosing On again takes it back.
        await open.locator('label').filter({ hasText: 'Off' }).click();
        await expect(shop.locator('[data-test="shop-warning"]')).toContainText(
            'When you save, every price and the cart disappear from the site at once.',
        );
        await open.locator('label').filter({ hasText: 'On' }).click();
        await expect(shop.locator('[data-test="shop-warning"]')).toHaveCount(0);

        // A rate that is not a number: refused in words at the field, nothing saved.
        await shop.getByLabel(/^Shipping, one rate/).fill('twelve');
        await page
            .getByRole('button', { name: 'Save changes', exact: true })
            .click();
        await expect(shop).toContainText(
            'The shipping rate must be a number, such as 15 or 12.50.',
        );
        await expect(shop.getByLabel(/^Shipping, one rate/)).toHaveAttribute(
            'aria-invalid',
            'true',
        );

        await page.reload();
        await settle(page);
        await expect(shop.getByLabel(/^Shipping, one rate/)).toHaveValue('15');
        await expect(open.getByRole('radio', { name: 'On' })).toBeChecked();

        expect(problems).toEqual([]);
    });
});
