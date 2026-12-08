import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { accessibilityFindings } from './a11y-support';
import { whole } from './public-support';
import { makePiece, openShop, titleFor } from './shop-support';
import { settle, themed, themes } from './support';
import type { ThemeSlug } from './support';

/**
 * The automated accessibility check (axe-core, WCAG 2.1 A and AA) on the
 * shop's pages, as public-a11y.spec.ts does it for the others: in each
 * theme on the laptop window, and in the first theme on the phone. It
 * supplements the review by a person; it does not replace it.
 */

test.beforeAll(async ({ request }) => {
    await openShop(request);
});

async function check(page: Page, theme: ThemeSlug): Promise<void> {
    await settle(page);
    await whole(page);
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    expect(await accessibilityFindings(page)).toEqual([]);
}

for (const theme of themes) {
    test(`the shop's pages in ${theme}: a piece to buy, the cart, the payment page, the order`, async ({
        page,
        request,
    }, testInfo) => {
        test.skip(
            testInfo.project.name === 'shop-tablet',
            'the laptop and the phone cover both layouts',
        );
        test.skip(
            testInfo.project.name === 'shop-mobile' && theme !== themes[0],
            'colours are checked on the laptop; one theme shows the phone layout',
        );
        test.setTimeout(150_000);
        // The page at rest, not a moment of an entrance.
        await page.emulateMedia({ reducedMotion: 'reduce' });

        const title = titleFor(testInfo, 'Checked Stone');
        const piece = await makePiece(request, title, 12000, [
            { label: 'A4', price: 4500, stock: 2 },
        ]);
        const other = await makePiece(request, `${title} too`, 9000);

        // The cart with nothing in it.
        await page.goto(themed('/cart', theme));
        await check(page, theme);

        // A piece with its price, "Add to cart" for it and for a print.
        await page.goto(themed(`/artwork/${piece.slug}`, theme));
        await check(page, theme);

        // A refusal (more prints than a cart may hold), then what was added.
        await page.getByLabel('How many').fill('999');
        await page
            .getByRole('button', {
                name: `Add the A4 print of ${title} to cart`,
            })
            .click();
        await expect(
            page.locator('[data-test="cart-answer"] [role="alert"]'),
        ).not.toBeEmpty();
        await check(page, theme);

        await page.getByLabel('How many').fill('2');
        await page
            .getByRole('button', {
                name: `Add the A4 print of ${title} to cart`,
            })
            .click();
        await page
            .getByRole('button', { name: `Add ${title} to cart` })
            .click();
        await expect(
            page.locator('[data-test="cart-answer"] [role="status"]'),
        ).toContainText(`“${title}” is in your cart.`);
        await check(page, theme);

        await page.goto(themed(`/artwork/${other.slug}`, theme));
        await settle(page);
        await page
            .getByRole('button', { name: `Add ${other.title} to cart` })
            .click();
        await expect(
            page.locator('[data-test="cart-answer"] [role="status"]'),
        ).toContainText('is in your cart.');

        // The cart with lines; then with a quantity refused.
        await page.goto(themed('/cart', theme));
        await expect(page.locator('[data-test="cart-line"]')).toHaveCount(3);
        await check(page, theme);

        const prints = page
            .locator('[data-test="cart-line"]')
            .filter({ hasText: 'each' });
        await prints.getByLabel(/How many/).fill('0');
        await prints.getByRole('button', { name: 'Update' }).click();
        await expect(prints.getByRole('alert')).not.toBeEmpty();
        await check(page, theme);

        // The test payment page.
        await page.goto(themed('/cart', theme));
        await settle(page);
        await page.getByRole('button', { name: 'Check out' }).click();
        await page.waitForURL(/\/fake-gateway\/pay\//);
        const paymentPage = page.url();
        await page.goto(themed(new URL(paymentPage).pathname, theme));
        await check(page, theme);

        // The cart with an order waiting, and a line that cannot be ordered.
        await page
            .getByRole('button', { name: 'Leave without paying' })
            .click();
        await page.waitForURL(/\/cart/);
        await page.goto(themed('/cart', theme));
        await expect(page.locator('[data-test="cart-waiting"]')).toBeVisible();
        await check(page, theme);

        // The order's page while it waits for payment.
        const orderPath = new URL(
            (await page
                .getByRole('link', { name: 'See that order' })
                .getAttribute('href')) ?? '',
            page.url(),
        ).pathname;
        await page.goto(themed(orderPath, theme));
        await expect(page.locator('main article')).toHaveAttribute(
            'data-state',
            'confirming',
        );
        await check(page, theme);

        // Paid.
        await page.goto(paymentPage);
        await settle(page);
        await page.getByRole('button', { name: /^Pay \$.* \(test\)$/ }).click();
        await page.waitForURL(/\/order\//);
        await page.goto(themed(orderPath, theme));
        await expect(page.locator('main article')).toHaveAttribute(
            'data-state',
            'paid',
        );
        await check(page, theme);

        // The payment page once it is closed.
        await page.goto(themed(new URL(paymentPage).pathname, theme));
        await expect(page.locator('[data-test="fake-closed"]')).toBeVisible();
        await check(page, theme);
    });
}
