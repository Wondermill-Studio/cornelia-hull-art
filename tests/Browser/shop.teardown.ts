import { expect, test as teardown } from '@playwright/test';
import { accessibilityFindings } from './a11y-support';
import { whole } from './public-support';
import {
    animals,
    closeShop,
    expectNoSidewaysScroll,
    openShop,
} from './shop-support';
import { settle, themed, themes, watchForProblems } from './support';

/**
 * Closes the shop again once its tests are done (project shop-closed),
 * and looks at made to order with the shop off: the series are still
 * shown, with their styles and photographs, and there is no price, no
 * note and no way to buy. (Here, because a series on the site adds "Made
 * to order" to every page's menu, which the tests of the site without a
 * shop, run before, do not expect.)
 */
teardown('close the shop', async ({ request, page }) => {
    teardown.setTimeout(120_000);
    await openShop(request);
    const series = await animals(request, 'Shop Off Animals');
    await closeShop(request);

    const problems = watchForProblems(page);

    await page.goto('/made-to-order');
    await settle(page);
    await whole(page);
    const card = page
        .locator('[data-test="series-card"]')
        .filter({ hasText: series.title });
    await expect(card).toBeVisible();
    await expect(page.locator('main')).not.toContainText('$');
    await expect(page.locator('a[href="/cart"]')).toHaveCount(0);

    for (const theme of themes) {
        await page.goto(themed(`/made-to-order/${series.slug}`, theme));
        await settle(page);
        await whole(page);
        await expect(
            page.getByRole('heading', { level: 1, name: series.title }),
        ).toBeVisible();
        await expect(page.locator('main article')).not.toContainText('$');
        await expect(page.locator('[data-test="series-price"]')).toHaveCount(0);
        await expect(
            page.locator('[data-test="series-order-form"]'),
        ).toHaveCount(0);
        await expect(page.getByRole('button', { name: /to cart/ })).toHaveCount(
            0,
        );
        await expect(page.getByRole('textbox')).toHaveCount(0);
        await expect(page.locator('a[href="/cart"]')).toHaveCount(0);
        // How long making one takes is still said; that it is "made after
        // you order" is not, since nothing can be ordered.
        await expect(page.locator('main article')).toContainText(
            'About three weeks',
        );
        await expect(page.locator('main article')).not.toContainText(
            'after you order',
        );
        await expectNoSidewaysScroll(page);
        expect(await accessibilityFindings(page)).toEqual([]);
    }

    // The styles still put their photographs first. (From the page as a
    // visitor has it: a link out of a page opened with `?theme=` changes
    // the theme, which the site answers with a whole new page.)
    await page.goto(`/made-to-order/${series.slug}`);
    await settle(page);
    await whole(page);
    await page
        .getByRole('navigation', { name: 'Styles' })
        .getByRole('link', { name: 'Sheep' })
        .click();
    await expect(page).toHaveURL(/\?style=sheep/);
    await expect(page.locator('main figure img').first()).toHaveAttribute(
        'alt',
        /sheep alone$/,
    );
    await expect(page.locator('main article')).not.toContainText('$');

    expect(problems).toEqual([]);
});
