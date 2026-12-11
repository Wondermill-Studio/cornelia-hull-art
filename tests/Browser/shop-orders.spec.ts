import { expect } from '@playwright/test';
import type { Browser, BrowserContext, Page } from '@playwright/test';
import { accessibilityFindings } from './a11y-support';
import { signedInAs, test } from './auth';
import {
    addOriginal,
    checkOut,
    expectNoSidewaysScroll,
    expectPaid,
    makePiece,
    open,
    openShop,
    titleFor,
    watchShop,
} from './shop-support';
import type { ShopPiece } from './shop-support';
import { settle, watchForProblems } from './support';

/**
 * Orders in the studio, and a buyer cancelling her own (Phase 5, work
 * package 5), with the shop on (shop.setup.ts). Each test makes and buys a
 * piece of its own in a visitor's browser, through the test payment page,
 * which takes no money; the buyer is the fake gateway's made-up one. The
 * studio side is the administrator's: the artist's own role.
 */

test.beforeAll(async ({ request }) => {
    await openShop(request);
});

type Visitor = { context: BrowserContext; page: Page; problems: string[] };

/** A visitor in a browser of her own, not signed in to anything. */
async function visitor(browser: Browser): Promise<Visitor> {
    // Said outright: a context made in a test that starts signed in would
    // otherwise start with that same saved session, and every such
    // "visitor" in every test would share one session and one cart.
    const context = await browser.newContext({
        storageState: { cookies: [], origins: [] },
    });
    const page = await context.newPage();

    return { context, page, problems: watchShop(page) };
}

/** She puts the piece in her cart and arrives at the test payment page. */
async function toThePaymentPage(page: Page, piece: ShopPiece): Promise<void> {
    await addOriginal(page, piece);
    await open(page, '/cart');
    await checkOut(page);
}

/** The order's number, as her order's page says it. */
async function orderNumber(page: Page): Promise<string> {
    await page.waitForURL(/\/order\/[A-Za-z0-9]{64}$/);
    // At rest: while one page gives way to the next there are two.
    await settle(page);
    await expect(page.locator('main article')).toHaveCount(1);
    const text = await page.locator('main article').innerText();
    const number = /Order (\d{4}-\d{4})/.exec(text)?.[1];

    expect(number, 'the order page names its order').toBeTruthy();

    return number as string;
}

/** The studio's list, narrowed to the one order; then its row. */
async function findInStudio(page: Page, number: string) {
    await page.goto(`/studio/orders?search=${number}`);
    await settle(page);

    const row = page
        .getByRole('list', { name: 'Orders' })
        .getByRole('listitem')
        .filter({ hasText: `Order ${number}` });
    await expect(row).toHaveCount(1);

    return row;
}

test.describe('as the artist', () => {
    test.use({ storageState: signedInAs('administrator') });

    test('an order comes in, is listed as "To send", is marked as sent with a tracking number, and the buyer sees it', async ({
        page,
        browser,
        request,
    }, testInfo) => {
        test.setTimeout(150_000);
        const problems = watchForProblems(page);
        const title = titleFor(testInfo, 'Ordered Stone');
        const piece = await makePiece(request, title, 12000);
        const buyer = await visitor(browser);

        try {
            await toThePaymentPage(buyer.page, piece);
            await buyer.page
                .getByRole('button', { name: 'Pay $135.00 (test)' })
                .click();
            await expectPaid(buyer.page);
            const number = await orderNumber(buyer.page);
            const orderUrl = buyer.page.url();

            // In the studio: what needs doing comes first, and this is there.
            await page.goto('/studio/orders');
            await settle(page);
            await expect(
                page.getByRole('heading', { level: 1, name: 'Orders' }),
            ).toBeVisible();
            await expect(
                page.locator('[data-test="orders-to-do"]'),
            ).toContainText(/need(s)? something from you/);
            const first = page
                .getByRole('list', { name: 'Orders' })
                .getByRole('listitem')
                .first();
            await expect(
                first.locator('[data-slot="order-status"]'),
            ).toHaveAttribute('data-state', /attention|to_send|to_refund/);
            await expectNoSidewaysScroll(page);

            const row = await findInStudio(page, number);
            await expect(row).toContainText('Ada Example');
            await expect(row).toContainText(title);
            await expect(row).toContainText('$135.00');
            await expect(row.locator('[data-slot="order-status"]')).toHaveText(
                'To send',
            );
            await expect(row.locator('[data-test="order-next"]')).toHaveText(
                'Pack it and send it, then mark it as sent.',
            );
            expect(await accessibilityFindings(page)).toEqual([]);

            // The order itself.
            await row.getByRole('link').click();
            await page.waitForURL(/\/studio\/orders\/\d+$/);
            await settle(page);
            await expect(
                page.getByRole('heading', {
                    level: 1,
                    name: `Order ${number}`,
                }),
            ).toBeVisible();
            await expect(
                page.locator('[data-test="order-line"]'),
            ).toContainText(title);
            await expect(
                page.locator('[data-test="order-line-state"]'),
            ).toHaveText('To send');
            await expect(
                page.locator('[data-test="order-totals"]'),
            ).toContainText('$135.00');
            await expect(
                page.locator('[data-test="order-address"]'),
            ).toContainText('1 Example Street');
            await expect(
                page.getByRole('link', { name: 'Reply by email' }),
            ).toHaveAttribute('href', /^mailto:ada\.example%40example\.com/);
            // What the payment provider calls it stays folded away.
            await expect(
                page.locator('[data-test="order-technical"]'),
            ).not.toHaveAttribute('open', '');
            await expect(page.locator('main')).not.toContainText(/stripe/i);
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);

            // Mark as sent: everything is ticked already.
            const sending = page.getByRole('region', { name: 'Mark as sent' });
            await expect(sending.getByRole('checkbox').first()).toBeChecked();
            await sending.getByLabel(/^Carrier/).fill('USPS');
            await expect(sending).toContainText(
                'The buyer is given it exactly as you type it.',
            );
            await sending.getByLabel(/^Tracking number/).fill('9400 1000 22');
            await sending.getByRole('button', { name: 'Mark as sent' }).click();

            await expect(
                page.locator('[data-test="order-answer"]'),
            ).toContainText('Marked as sent.');
            await expect(page.locator('[data-slot="order-status"]')).toHaveText(
                'Sent',
            );
            await expect(
                page.locator('[data-test="order-parcel"]'),
            ).toContainText('Tracking number: 9400 1000 22');
            await expect(
                page.getByRole('region', { name: 'Mark as sent' }),
            ).toHaveCount(0);
            await expect(
                page.locator('[data-test="order-history"]'),
            ).toContainText('marked everything as sent');
            expect(await accessibilityFindings(page)).toEqual([]);

            // The buyer's page says so, with the number to follow it by.
            await open(buyer.page, new URL(orderUrl).pathname);
            await expect(
                buyer.page.getByRole('heading', {
                    level: 1,
                    name: 'Your order has been sent',
                }),
            ).toBeVisible();
            await expect(
                buyer.page.locator('[data-test="order-shipment"]'),
            ).toContainText('9400 1000 22');

            // And the list no longer asks for it.
            const done = await findInStudio(page, number);
            await expect(done.locator('[data-slot="order-status"]')).toHaveText(
                'Sent',
            );

            expect(buyer.problems).toEqual([]);
        } finally {
            await buyer.context.close();
        }

        expect(problems).toEqual([]);
    });

    test('an order paid a wrong amount is explained in plain words and settled with a note', async ({
        page,
        browser,
        request,
    }, testInfo) => {
        test.setTimeout(150_000);
        const problems = watchForProblems(page);
        const piece = await makePiece(
            request,
            titleFor(testInfo, 'Miscounted Stone'),
            12000,
        );
        const buyer = await visitor(browser);

        try {
            await toThePaymentPage(buyer.page, piece);
            await buyer.page
                .getByRole('button', { name: 'Pay a wrong amount' })
                .click();
            const number = await orderNumber(buyer.page);
            await expect(buyer.page.locator('main article')).toHaveAttribute(
                'data-state',
                'attention',
            );

            const row = await findInStudio(page, number);
            await expect(row.locator('[data-slot="order-status"]')).toHaveText(
                'Needs your attention',
            );
            await row.getByRole('link').click();
            await page.waitForURL(/\/studio\/orders\/\d+$/);
            await settle(page);

            const attention = page.locator('[data-test="order-attention"]');
            await expect(
                attention.getByRole('heading', { level: 2 }),
            ).toContainText('Needs your attention');

            for (const part of [
                'What happened',
                'What the site did',
                'What to do',
            ]) {
                await expect(
                    attention.getByRole('heading', { level: 3, name: part }),
                ).toBeVisible();
            }

            await expect(
                attention.getByRole('listitem').first(),
            ).not.toBeEmpty();
            await expect(attention).not.toContainText(
                /stripe|webhook|gateway/i,
            );
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);

            // A note is required.
            await attention
                .getByRole('button', { name: 'Mark as settled' })
                .click();
            await expect(attention).toContainText(
                'Write a short note of what you did.',
            );
            await expect(attention).toBeVisible();

            await attention
                .getByLabel(/what did you do/)
                .fill(
                    'Refunded it in full with the provider and wrote to the buyer.',
                );
            await attention
                .getByRole('button', { name: 'Mark as settled' })
                .click();

            await expect(
                page.locator('[data-test="order-answer"]'),
            ).toContainText('Marked as settled.');
            await expect(
                page.locator('[data-test="order-attention"]'),
            ).toHaveCount(0);
            await expect(
                page.locator('[data-test="order-history"]'),
            ).toContainText(
                'Refunded it in full with the provider and wrote to the buyer.',
            );

            expect(buyer.problems).toEqual([]);
        } finally {
            await buyer.context.close();
        }

        expect(problems).toEqual([]);
    });

    test('an unpaid order is cancelled from the studio, and the piece can be bought again', async ({
        page,
        browser,
        request,
    }, testInfo) => {
        test.setTimeout(150_000);
        const problems = watchForProblems(page);
        const title = titleFor(testInfo, 'Unpaid Stone');
        const piece = await makePiece(request, title, 12000);
        const buyer = await visitor(browser);

        try {
            await toThePaymentPage(buyer.page, piece);
            await buyer.page
                .getByRole('button', { name: 'Leave without paying' })
                .click();
            await buyer.page.waitForURL(/\/cart/);
            await settle(buyer.page);
            await buyer.page
                .getByRole('link', { name: 'See that order' })
                .click();
            const number = await orderNumber(buyer.page);
            const orderPath = new URL(buyer.page.url()).pathname;

            const row = await findInStudio(page, number);
            await expect(row.locator('[data-slot="order-status"]')).toHaveText(
                'Waiting for payment',
            );
            await row.getByRole('link').click();
            await page.waitForURL(/\/studio\/orders\/\d+$/);
            await settle(page);
            await expect(
                page.getByRole('region', { name: 'The buyer' }),
            ).toContainText('Not known yet.');
            expect(await accessibilityFindings(page)).toEqual([]);

            await page
                .getByRole('button', { name: 'Cancel this order…' })
                .click();
            const dialog = page.getByRole('alertdialog');
            await expect(dialog).toContainText(`Cancel order ${number}?`);
            expect(await accessibilityFindings(page)).toEqual([]);
            await dialog
                .getByRole('button', { name: 'Cancel the order' })
                .click();

            await expect(
                page.locator('[data-test="order-answer"]'),
            ).toContainText('The order is cancelled.');
            await expect(page.locator('[data-slot="order-status"]')).toHaveText(
                'Cancelled',
            );
            await expect(
                page.getByRole('button', { name: 'Cancel this order…' }),
            ).toHaveCount(0);

            // Her page says so, and the piece is for sale again.
            await open(buyer.page, orderPath);
            await expect(
                buyer.page.getByRole('heading', {
                    level: 1,
                    name: 'This order was cancelled',
                }),
            ).toBeVisible();
            await open(buyer.page, `/artwork/${piece.slug}`);
            await expect(
                buyer.page.getByRole('button', {
                    name: `Add ${title} to cart`,
                }),
            ).toBeVisible();

            // Her order's page asks about its payment by itself while it
            // waits, and this test leaves that page with a whole page
            // load (open() above) at no particular moment. A question in
            // flight just then is cancelled by the browser: the page
            // being left, not a fault (seen once in the full suite, work
            // package 6). Only that one request, only when cancelled.
            expect(
                buyer.problems.filter(
                    (problem) =>
                        !/^request failed: \S+\/order\/[A-Za-z0-9]{64}\/check \(net::ERR_ABORTED\)$/.test(
                            problem,
                        ),
                ),
            ).toEqual([]);
        } finally {
            await buyer.context.close();
        }

        expect(problems).toEqual([]);
    });
});

test.describe('as a buyer', () => {
    test.use({ storageState: { cookies: [], origins: [] } });

    test('she cancels her own unpaid order from its page, and can check out again at once', async ({
        page,
        request,
    }, testInfo) => {
        test.setTimeout(150_000);
        const problems = watchShop(page);
        const title = titleFor(testInfo, 'Reconsidered Stone');
        const piece = await makePiece(request, title, 12000);

        await toThePaymentPage(page, piece);
        await page
            .getByRole('button', { name: 'Leave without paying' })
            .click();
        await page.waitForURL(/\/cart/);
        await settle(page);
        await expect(page.locator('[data-test="cart-waiting"]')).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Cancel that order' }),
        ).toBeVisible();

        await page.getByRole('link', { name: 'See that order' }).click();
        await page.waitForURL(/\/order\/[A-Za-z0-9]{64}$/);
        await settle(page);

        // Asked once more before it is done.
        const cancel = page.locator('[data-test="order-cancel"]');
        await cancel.getByRole('button', { name: 'Cancel this order' }).click();
        await expect(cancel).toContainText('Cancel this order?');
        // Focus goes to the answer that changes nothing, the question is
        // in a region that is read out politely, and keeping the order
        // puts focus back where she pressed (the review of Phase 5, L14).
        await expect(
            cancel.getByRole('button', { name: 'Keep the order' }),
        ).toBeFocused();
        await expect(cancel.locator('[aria-live="polite"]')).toContainText(
            'Cancel this order?',
        );
        await cancel.getByRole('button', { name: 'Keep the order' }).click();
        await expect(
            cancel.getByRole('button', { name: 'Cancel this order' }),
        ).toBeFocused();
        await expect(cancel.locator('[aria-live="polite"]')).toBeEmpty();
        await cancel.getByRole('button', { name: 'Cancel this order' }).click();
        await expectNoSidewaysScroll(page);
        expect(await accessibilityFindings(page)).toEqual([]);
        await cancel.getByRole('button', { name: 'Yes, cancel it' }).click();

        await expect(
            page.getByRole('heading', {
                level: 1,
                name: 'This order was cancelled',
            }),
        ).toBeVisible();
        await expect(page.locator('[data-test="order-cancel"]')).toHaveCount(0);
        expect(await accessibilityFindings(page)).toEqual([]);

        // Her cart is as she left it, with nothing waiting, and she can
        // check out for the same piece straight away.
        await page.getByRole('link', { name: 'Back to your cart' }).click();
        await page.waitForURL(/\/cart/);
        await settle(page);
        await expect(page.locator('[data-test="cart-waiting"]')).toHaveCount(0);
        await expect(page.locator('[data-test="cart-line"]')).toContainText(
            title,
        );
        await checkOut(page);
        await page.getByRole('button', { name: 'Pay $135.00 (test)' }).click();
        await expectPaid(page);

        expect(problems).toEqual([]);
    });

    test('she cancels from the notice in her cart', async ({
        page,
        request,
    }, testInfo) => {
        test.setTimeout(120_000);
        const problems = watchShop(page);
        const piece = await makePiece(
            request,
            titleFor(testInfo, 'Returned Stone'),
            12000,
        );

        await toThePaymentPage(page, piece);
        await page
            .getByRole('button', { name: 'Leave without paying' })
            .click();
        await page.waitForURL(/\/cart/);
        await settle(page);

        // "See that order" is a button's size, for a thumb.
        const see = await page
            .getByRole('link', { name: 'See that order' })
            .boundingBox();
        expect(see?.height).toBeGreaterThanOrEqual(44);

        // Asked once more before it is done, as on the order's own page;
        // "Keep the order" changes nothing.
        const cancel = page.locator('[data-test="cart-cancel-order"]');
        await cancel.getByRole('button', { name: 'Cancel that order' }).click();
        await expect(cancel).toContainText(
            'Cancel that order? If you have not paid, nothing is charged. Your cart stays as it is.',
        );
        await expect(
            cancel.getByRole('button', { name: 'Keep the order' }),
        ).toBeFocused();
        await expectNoSidewaysScroll(page);
        expect(await accessibilityFindings(page)).toEqual([]);
        await cancel.getByRole('button', { name: 'Keep the order' }).click();
        await expect(
            cancel.getByRole('button', { name: 'Cancel that order' }),
        ).toBeFocused();
        await expect(page.locator('[data-test="cart-waiting"]')).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Yes, cancel it' }),
        ).toHaveCount(0);

        await cancel.getByRole('button', { name: 'Cancel that order' }).click();
        await cancel.getByRole('button', { name: 'Yes, cancel it' }).click();

        await expect(page.locator('[data-test="cart-notices"]')).toContainText(
            'You cancelled that order. Nothing was charged, and your cart is as you left it.',
        );
        await expect(page.locator('[data-test="cart-waiting"]')).toHaveCount(0);
        await expect(page.locator('[data-test="cart-line"]')).toHaveCount(1);
        await expectNoSidewaysScroll(page);
        expect(await accessibilityFindings(page)).toEqual([]);

        expect(problems).toEqual([]);
    });
});

test.describe('as an editor', () => {
    test.use({ storageState: signedInAs('editor') });

    test('orders are not in the menu and their addresses are refused', async ({
        page,
    }, testInfo) => {
        const problems = watchForProblems(page, {
            expected: [
                { status: 403, path: '/studio/orders' },
                // Refused if there is such an order; not found if not.
                { status: 403, path: '/studio/orders/1' },
                { status: 404, path: '/studio/orders/1' },
            ],
        });

        await page.goto('/studio');
        await settle(page);

        if (testInfo.project.name === 'shop-mobile') {
            await page.getByRole('button', { name: 'Menu' }).click();
        }

        const menu = page.getByRole('navigation', { name: 'Studio' });
        await expect(menu.getByRole('link', { name: 'Artwork' })).toBeVisible();
        await expect(menu.getByRole('link', { name: 'Orders' })).toHaveCount(0);

        const list = await page.goto('/studio/orders');
        expect(list?.status()).toBe(403);
        await expect(page.locator('body')).not.toContainText('Ada Example');

        const one = await page.goto('/studio/orders/1');
        expect([403, 404]).toContain(one?.status());
        await expect(page.locator('body')).not.toContainText('Ada Example');

        expect(problems).toEqual([]);
    });
});
