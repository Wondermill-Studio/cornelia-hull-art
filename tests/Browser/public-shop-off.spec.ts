import { expect, test } from '@playwright/test';
import { whole } from './public-support';
import { settle, watchForProblems } from './support';

/**
 * The shop is off unless she turns it on, and with it off the site is as
 * it was before there was a shop: no prices, no cart, and none of the
 * shop's addresses. These run with the sample pieces on the site
 * (public.setup.ts) and before the shop's own tests open it
 * (playwright.config.ts).
 */

test('with the shop off there is no price, no cart and no way to buy', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    // A sample that is Available at $145, with prints at prices.
    await page.goto('/artwork/heron-at-first-light');
    await settle(page);
    await whole(page);

    await expect(
        page.locator('main article [data-flag="original"]'),
    ).toHaveText('Original available');
    await expect(page.locator('main article')).not.toContainText('$');
    await expect(page.getByRole('button', { name: 'Buy a print' })).toHaveCount(
        0,
    );
    await expect(page.getByRole('button', { name: /to cart/ })).toHaveCount(0);
    await expect(page.locator('[data-test="cart-answer"]')).toHaveCount(0);
    await expect(page.getByLabel('How many')).toHaveCount(0);
    await expect(page.locator('a[href="/cart"]')).toHaveCount(0);

    await page.goto('/gallery');
    await settle(page);
    await whole(page);
    await expect(page.locator('main')).not.toContainText('$');
    await expect(page.locator('a[href="/cart"]')).toHaveCount(0);
    // No purchasing filter, and no print is flagged, while nothing can be bought.
    await expect(
        page
            .getByRole('group', { name: 'Filter the gallery' })
            .getByRole('button', { name: /^Purchasing/ }),
    ).toHaveCount(0);
    await expect(page.locator('main [data-flag="print"]')).toHaveCount(0);
    await expect(
        page.locator('main [data-flag="original"]').first(),
    ).toHaveText(/^(Original available|Original: on hold|Sold)$/);

    expect(problems).toEqual([]);
});

for (const path of [
    '/cart',
    '/checkout',
    `/order/${'a'.repeat(64)}`,
    '/fake-gateway/pay/nothing',
]) {
    test(`with the shop off ${path.slice(0, 14)} is "not found"`, async ({
        page,
    }) => {
        const problems = watchForProblems(page, {
            expected: [{ status: 404, path }],
        });

        const response = await page.goto(path);

        expect(response?.status()).toBe(404);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            'This page is not here',
        );
        await expect(page.locator('a[href="/cart"]')).toHaveCount(0);
        expect(problems).toEqual([]);
    });
}
