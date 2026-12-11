import { expect } from '@playwright/test';
import type { Browser, BrowserContext, Page } from '@playwright/test';
import { accessibilityFindings } from './a11y-support';
import { signedInAs, test } from './auth';
import {
    addOriginal,
    addPrint,
    checkOut,
    expectAnswerInView,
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

/**
 * Presses `label` in the open question while the server's answer to `path`
 * is held back: the question stays, says it is working and cannot be sent
 * twice or sent away. Then the answer is let through and the question goes.
 */
async function confirmWhileItWaits(
    page: Page,
    label: string,
    path: RegExp,
    cancelLabel = 'Cancel',
): Promise<void> {
    const question = page.getByRole('alertdialog');
    const yes = question.getByRole('button', { name: label });
    let letThrough = () => {};
    const held = new Promise<void>((resolve) => {
        letThrough = resolve;
    });
    await page.route(path, async (route) => {
        await held;
        await route.continue();
    });
    const answered = page.waitForResponse(
        (response) =>
            response.request().method() !== 'GET' &&
            path.test(new URL(response.url()).pathname),
        { timeout: 60_000 },
    );

    await yes.click();
    await expect(yes).toHaveAttribute('aria-busy', 'true');
    await expect(yes).toBeDisabled();
    await expect(
        question.getByRole('button', { name: cancelLabel }),
    ).toBeDisabled();
    // Neither Escape, the cross nor a press beside it takes it away.
    await page.keyboard.press('Escape');
    await question.getByRole('button', { name: 'Close' }).click();
    await page.mouse.click(4, 4);
    await expect(question).toBeVisible();
    await expect(yes).toHaveAttribute('aria-busy', 'true');

    letThrough();
    const response = await answered;
    expect(response.status(), `the answer to "${label}"`).toBeLessThan(400);
    await page.unroute(path);
    await expect(question).toHaveCount(0);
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

            // Cancelling would only be refused while the payment does not
            // add up, so the page says why instead of offering it.
            const payment = page.getByRole('region', { name: 'The payment' });
            await expect(
                payment.getByRole('button', { name: 'Cancel this order…' }),
            ).toHaveCount(0);
            await expect(
                payment.locator('[data-test="order-cannot-cancel"]'),
            ).toContainText(
                'This order cannot be cancelled here while its payment does not add up',
            );
            await expect(
                payment.getByRole('button', {
                    name: 'Check this payment again',
                }),
            ).toBeVisible();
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
            // The field that was refused has the focus, in view.
            await expect(attention.getByLabel(/what did you do/)).toBeFocused();
            await expect(
                attention.getByLabel(/what did you do/),
            ).toBeInViewport({ ratio: 1 });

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

    test('each answer shows where she pressed, and "will not be sent" names the item and the amount', async ({
        page,
        browser,
        request,
    }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'shop-desktop',
            'at a laptop screen; the phone has a test of its own',
        );
        test.setTimeout(180_000);
        // A short laptop screen: the order's page is several screens long.
        await page.setViewportSize({ width: 1366, height: 768 });
        const problems = watchForProblems(page);
        const title = titleFor(testInfo, 'Twice Bought Stone');
        const piece = await makePiece(request, title, 12000, [
            { label: 'A4', price: 4500, stock: 5 },
        ]);
        const buyer = await visitor(browser);

        try {
            // The original and a print of the same piece, in one order.
            await addOriginal(buyer.page, piece);
            await addPrint(buyer.page, title, 'A4');
            // The print's own answer, not the original's still showing:
            // the page is left only once the print is in the cart.
            await expect(
                buyer.page.locator('[data-test="cart-answer"] [role="status"]'),
            ).toContainText('A4 print');
            await open(buyer.page, '/cart');
            await checkOut(buyer.page);
            await buyer.page
                .getByRole('button', { name: 'Pay $180.00 (test)' })
                .click();
            await expectPaid(buyer.page);
            const number = await orderNumber(buyer.page);

            const row = await findInStudio(page, number);
            await row.getByRole('link').click();
            await page.waitForURL(/\/studio\/orders\/\d+$/);
            await settle(page);

            // "This will not be sent" for the print: the question says
            // which of the two, and how much is then to refund.
            const print = page
                .locator('[data-test="order-line"]')
                .filter({ hasText: 'Print, A4' });
            await expect(print).toHaveCount(1);
            await print
                .getByRole('button', { name: 'This will not be sent…' })
                .click();
            const question = page.getByRole('alertdialog');
            await expect(question).toContainText(
                `Say that “${title}” (Print, A4) will not be sent?`,
            );
            await expect(question).toContainText(
                'refund $45.00 for it at the payment provider',
            );
            expect(await accessibilityFindings(page)).toEqual([]);
            // While the server is asked, the question stays and says so.
            await confirmWhileItWaits(
                page,
                'It will not be sent',
                /\/will-not-be-sent$/,
            );
            await expectAnswerInView(
                page,
                `Marked “${title}” (print, A4) as “will not be sent”. No money has moved: refund $45.00 at the payment provider`,
                print,
            );
            await expect(
                page.locator('[data-test="order-history"]'),
            ).toContainText(`said “${title}” (print, A4) will not be sent.`);
            expect(await accessibilityFindings(page)).toEqual([]);
            await page.screenshot({
                path: 'storage/app/design-audit/2026-12/refinement/B2/order-answer-in-place-laptop.png',
            });

            // The original's question now counts both.
            const original = page
                .locator('[data-test="order-line"]')
                .filter({ hasText: 'Original' });
            await original
                .getByRole('button', { name: 'This will not be sent…' })
                .click();
            await expect(question).toContainText(
                `Say that “${title}” (Original) will not be sent?`,
            );
            await expect(question).toContainText(
                'It cost $120.00; counting what else will not be sent and what has been refunded, $165.00 is then still to refund',
            );
            await question.getByRole('button', { name: 'Cancel' }).click();
            await expect(question).toHaveCount(0);

            // "Check this payment again", far down the page.
            const payment = page.getByRole('region', { name: 'The payment' });
            await payment
                .getByRole('button', { name: 'Check this payment again' })
                .click();
            await expectAnswerInView(
                page,
                'Checked with the payment provider',
                payment,
            );

            // The private note.
            const own = page.getByRole('region', { name: 'Your own note' });
            await own
                .getByLabel(/^A note about this order/)
                .fill('Wrapped in blue paper.');
            await own.getByRole('button', { name: 'Save the note' }).click();
            await expectAnswerInView(page, 'The note is saved.', own);

            // "Mark as sent": the form goes once nothing waits, and the
            // answer is with the parcel that took its place.
            const sending = page.getByRole('region', { name: 'Mark as sent' });
            await sending.getByRole('button', { name: 'Mark as sent' }).click();
            const parcels = page.getByRole('region', {
                name: 'What has been sent',
            });
            await expectAnswerInView(page, 'Marked as sent.', parcels);

            // "Not sent after all": the parcel goes, and the answer is
            // under the form that came back.
            await parcels
                .getByRole('button', { name: 'Not sent after all…' })
                .click();
            await question
                .getByRole('button', { name: 'It was not sent' })
                .click();
            await expectAnswerInView(
                page,
                'That parcel is no longer marked as sent',
                page.getByRole('region', { name: 'Mark as sent' }),
            );
            await expectNoSidewaysScroll(page);

            expect(buyer.problems).toEqual([]);
        } finally {
            await buyer.context.close();
        }

        expect(problems).toEqual([]);
    });

    test('on a phone the answer to an action far down the page is on the screen', async ({
        page,
        browser,
        request,
    }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'shop-mobile',
            'the phone only; the laptop has a test of its own',
        );
        test.setTimeout(150_000);
        const problems = watchForProblems(page);
        const piece = await makePiece(
            request,
            titleFor(testInfo, 'Pocket Stone'),
            12000,
        );
        const buyer = await visitor(browser);

        try {
            await toThePaymentPage(buyer.page, piece);
            await buyer.page
                .getByRole('button', { name: 'Pay $135.00 (test)' })
                .click();
            await expectPaid(buyer.page);
            const number = await orderNumber(buyer.page);

            const row = await findInStudio(page, number);
            await row.getByRole('link').click();
            await page.waitForURL(/\/studio\/orders\/\d+$/);
            await settle(page);

            const payment = page.getByRole('region', { name: 'The payment' });
            await payment
                .getByRole('button', { name: 'Check this payment again' })
                .click();
            await expectAnswerInView(
                page,
                'Checked with the payment provider',
                payment,
            );
            await page.screenshot({
                path: 'storage/app/design-audit/2026-12/refinement/B2/order-answer-in-place-phone.png',
            });

            const line = page.locator('[data-test="order-line"]');
            await line
                .getByRole('button', { name: 'This will not be sent…' })
                .click();
            await page
                .getByRole('alertdialog')
                .getByRole('button', { name: 'It will not be sent' })
                .click();
            await expectAnswerInView(
                page,
                'No money has moved: refund $120.00 at the payment provider',
                line,
            );
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);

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
