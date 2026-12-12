import { expect } from '@playwright/test';
import { signedInAs, test } from './auth';
import { openShop } from './shop-support';
import { settle, watchForProblems } from './support';

/**
 * The studio's Home says when the site takes orders or requests and has
 * no contact email address (the design audit's AU-52): nobody is emailed
 * when an order is paid, and a buyer's reply to one of the site's emails
 * has no address of the studio's to go to.
 *
 * The browser-testing instance is like that while the shop's tests run:
 * the shop is on, and no contact email is set outside a test that holds
 * the settings lock (settings-lock.ts), which empties the settings after
 * and runs before the shop is opened. So this test changes no setting.
 */
test.beforeAll(async ({ request }) => {
    await openShop(request);
});

const notice = '[data-test="home-no-contact-email"]';

test.describe('someone who can change Site settings', () => {
    test.use({ storageState: signedInAs('administrator') });

    test('is told on Home, and led to where the address is entered', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto('/studio');
        await settle(page);

        const attention = page.getByRole('region', {
            name: 'Needs your attention',
        });
        const said = attention.locator(notice);

        await expect(said).toBeVisible();
        await expect(said).toContainText(
            'The site has no contact email address.',
        );
        await expect(said).toContainText(
            'Nobody is emailed when an order is paid or a request arrives, and a buyer’s reply to one of the site’s emails may reach nobody.',
        );

        // It is something waiting, so Home does not also say nothing is.
        await expect(attention).not.toContainText('Nothing is waiting');

        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow, 'no horizontal overflow').toBeLessThanOrEqual(0);

        await said.getByRole('link').click();
        await expect(page).toHaveURL(
            /\/studio\/site-settings#contact-heading$/,
        );
        await settle(page);
        await expect(
            page.getByRole('heading', { name: 'Contact email' }),
        ).toBeVisible();
        await expect(
            page.getByRole('textbox', {
                name: /Your email address for messages/,
            }),
        ).toHaveValue('');

        expect(problems).toEqual([]);
    });
});

test.describe('someone who cannot', () => {
    test.use({ storageState: signedInAs('editor') });

    test('is not told: there is nothing she could do about it', async ({
        page,
    }) => {
        await page.goto('/studio');
        await settle(page);

        await expect(
            page.getByRole('heading', { name: /^Hello, / }),
        ).toBeVisible();
        await expect(page.locator(notice)).toHaveCount(0);
    });
});
