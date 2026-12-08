import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { whole } from './public-support';
import {
    addOriginal,
    changePrice,
    checkOut,
    expectNoSidewaysScroll,
    expectPaid,
    makePiece,
    open,
    openShop,
    pictures,
    storedPiece,
    titleFor,
    watchShop,
} from './shop-support';
import { findCroppedArtwork, settle } from './support';

/**
 * Buying, from the artwork page to the order's own page, with the shop on
 * and the fake gateway's test payment page standing where the payment
 * provider's will (shop.setup.ts). No money moves and every buyer is made
 * up. Each test runs in the laptop, tablet and phone windows.
 */

test.beforeAll(async ({ request }) => {
    // On already (shop.setup.ts); asked again so one file can be run alone.
    await openShop(request);
});

const total = (page: Page) => page.locator('[data-test="cart-total"]');
const lines = (page: Page) => page.locator('[data-test="cart-line"]');
const notices = (page: Page) => page.locator('[data-test="cart-notices"]');

/** Nothing wider than the window, and every picture of a piece whole. */
async function expectFits(page: Page): Promise<void> {
    await expectNoSidewaysScroll(page);
    expect((await findCroppedArtwork(page, 'main img')).found).toEqual([]);
}

test('an original is bought, and is then Sold on its page and in the gallery', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(120_000);
    const problems = watchShop(page);
    const title = titleFor(testInfo, 'Bought Stone');
    const piece = await makePiece(request, title, 12000);

    // Its page: the price, and the way to buy it.
    await open(page, `/artwork/${piece.slug}`);
    await expect(page.locator('main article')).toContainText('$120');
    await expect(page.locator('main article')).toContainText('Available');
    await expectFits(page);
    await addOriginal(page, piece);

    // The cart, by the link the page offers.
    await page.getByRole('link', { name: 'See your cart' }).click();
    await whole(page);
    await expect(page).toHaveTitle('Your cart · Cornelia Hull');
    await expect(lines(page)).toHaveCount(1);
    await expect(lines(page)).toContainText(title);
    await expect(lines(page)).toContainText('$120.00');
    await expect(total(page)).toHaveText('$135.00');
    await expect(page.locator('main')).toContainText(
        'Orders are sent to addresses in the United States.',
    );
    await expectFits(page);

    if (testInfo.project.name === 'shop-desktop') {
        await expect(
            page
                .getByRole('navigation', { name: 'Main' })
                .getByRole('link', { name: 'Cart (1)' }),
        ).toBeVisible();
    }

    // The payment page states what the shop worked out, not the browser.
    await checkOut(page);
    await expect(page.locator('[data-test="fake-total"]')).toHaveText(
        '$135.00',
    );
    await expectNoSidewaysScroll(page);
    await page.getByRole('button', { name: 'Pay $135.00 (test)' }).click();

    // The order's own page.
    await expectPaid(page);
    await settle(page);
    await expect(page.locator('[data-test="order-line"]')).toContainText(title);
    await expect(page.locator('[data-test="order-total"]')).toHaveText(
        '$135.00',
    );
    await expect(page.locator('[data-test="order-address"]')).not.toBeEmpty();
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute(
        'content',
        /noindex/,
    );
    await expectFits(page);

    // Sold: as stored and on its page; the cart is empty; and Sold in the gallery.
    expect((await storedPiece(request, piece.id)).availability).toBe('sold');

    await open(page, `/artwork/${piece.slug}`);
    await expect(page.locator('main article')).toContainText('Sold');
    await expect(page.locator('main article')).not.toContainText('$120');
    await expect(
        page.getByRole('button', { name: /Add .* to cart/ }),
    ).toHaveCount(0);

    await open(page, '/cart');
    await expect(page.locator('main')).toContainText('Your cart is empty.');

    // The gallery last: scrolling it asks for pictures further down, and
    // a page left while they are on their way has them cancelled
    // (shop-support.ts, pictures()).
    await open(page, '/gallery?collection=stones');
    const card = page.locator('main a', { hasText: title });
    await expect
        .poll(
            async () => {
                await page.evaluate(() =>
                    window.scrollTo(0, document.body.scrollHeight),
                );

                return card.count();
            },
            { timeout: 60_000 },
        )
        .toBe(1);
    await expect(card).toContainText('Sold');
    await expect(card).not.toContainText('$');

    expect(problems).toEqual([]);
});

test('prints are bought several at a time, and the last of them sells the size out', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(120_000);
    const problems = watchShop(page);
    const title = titleFor(testInfo, 'Printed Stone');
    const piece = await makePiece(request, title, 30000, [
        { label: 'A4', price: 4500, stock: 3 },
    ]);

    await open(page, `/artwork/${piece.slug}`);
    await page.getByLabel('How many').fill('4');
    await page
        .getByRole('button', { name: `Add the A4 print of ${title} to cart` })
        .click();
    // More than there are: refused in words, and nothing is added.
    await expect(
        page.locator('[data-test="cart-answer"] [role="alert"]'),
    ).not.toBeEmpty();

    await page.getByLabel('How many').fill('2');
    // Pressed twice in one moment (the form sent twice before the page
    // has drawn again): two are added, not four.
    await page
        .getByRole('button', { name: `Add the A4 print of ${title} to cart` })
        .evaluate((button: HTMLButtonElement) => {
            button.form?.requestSubmit(button);
            button.form?.requestSubmit(button);
        });
    await expect(
        page.locator('[data-test="cart-answer"] [role="status"]'),
    ).toContainText('in your cart');

    await page.getByRole('link', { name: 'See your cart' }).click();
    await whole(page);
    await expect(lines(page)).toHaveCount(1);
    await expect(lines(page)).toContainText('$45.00 each');
    await expect(lines(page)).toContainText('$90.00');
    await expect(total(page)).toHaveText('$105.00');

    // One more, in the cart.
    await lines(page)
        .getByLabel(/How many/)
        .fill('3');
    await lines(page).getByRole('button', { name: 'Update' }).click();
    await expect(total(page)).toHaveText('$150.00');
    await expect(lines(page)).toContainText('$135.00');
    await expectFits(page);

    await checkOut(page);
    await expect(page.locator('main')).toContainText('3 × ');
    await page.getByRole('button', { name: 'Pay $150.00 (test)' }).click();

    await expectPaid(page);
    await expect(page.locator('[data-test="order-line"]')).toContainText(
        '3 at $45.00 each',
    );
    await expect(page.locator('[data-test="order-total"]')).toHaveText(
        '$150.00',
    );

    // All three are taken: the size is sold out; the original is untouched.
    await open(page, `/artwork/${piece.slug}`);
    await expect(page.locator('main article')).toContainText('Sold out');
    await expect(
        page.getByRole('button', {
            name: `Add the A4 print of ${title} to cart`,
        }),
    ).toHaveCount(0);
    await expect(
        page.getByRole('button', { name: `Add ${title} to cart` }),
    ).toBeVisible();
    expect((await storedPiece(request, piece.id)).availability).toBe(
        'available',
    );

    expect(problems).toEqual([]);
});

test('a buyer who leaves the payment page finds her way back and pays', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(120_000);
    const problems = watchShop(page);
    const title = titleFor(testInfo, 'Abandoned Stone');
    const piece = await makePiece(request, title, 8000);

    await addOriginal(page, piece);
    await open(page, '/cart');
    await checkOut(page);
    const paymentPage = page.url();

    // She leaves. Her cart is as it was, and says what is waiting.
    await page.getByRole('button', { name: 'Leave without paying' }).click();
    await page.waitForURL(/\/cart$/);
    await whole(page);
    await expect(page.locator('[data-test="cart-waiting"]')).toContainText(
        'You started paying for this cart and have not finished.',
    );
    await expect(lines(page)).toHaveCount(1);
    await expect(page.locator('[data-test="cart-line-problem"]')).toHaveCount(
        0,
    );
    // Still kept for her.
    expect((await storedPiece(request, piece.id)).availability).toBe('on_hold');

    // "Check out" goes back to the same payment page, not a second order.
    await checkOut(page);
    expect(page.url()).toBe(paymentPage);

    // She leaves again, and this time goes by the order's own page.
    await page.getByRole('button', { name: 'Leave without paying' }).click();
    await page.waitForURL(/\/cart$/);
    await whole(page);
    await page.getByRole('link', { name: 'See that order' }).click();
    await whole(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        'Waiting for your payment to be confirmed',
    );
    await pictures(page);
    await page.getByRole('button', { name: 'Go to the payment page' }).click();
    await page.waitForURL(/\/fake-gateway\/pay\//);
    expect(page.url()).toBe(paymentPage);
    await settle(page);

    await page.getByRole('button', { name: 'Pay $95.00 (test)' }).click();
    await expectPaid(page);
    expect((await storedPiece(request, piece.id)).availability).toBe('sold');

    expect(problems).toEqual([]);
});

test('a second visitor is told a piece is being bought, and can buy it if the first does not pay', async ({
    page,
    browser,
    request,
}, testInfo) => {
    test.setTimeout(150_000);
    const problems = watchShop(page);
    const title = titleFor(testInfo, 'Wanted Stone');
    const piece = await makePiece(request, title, 20000);

    // The second visitor, in a browser of her own, has it in her cart first.
    const context = await browser.newContext();
    const second = await context.newPage();
    const secondProblems = watchShop(second);

    try {
        await addOriginal(second, piece);

        // The first visitor gets as far as the payment page.
        await addOriginal(page, piece);
        await open(page, '/cart');
        await checkOut(page);

        // The second: on the piece's page it is on hold, with no way to add it...
        await open(second, `/artwork/${piece.slug}`);
        await expect(second.locator('main article')).toContainText('On hold');
        await expect(
            second.getByRole('button', { name: /Add .* to cart/ }),
        ).toHaveCount(0);

        // ...and her cart says why, and cannot be checked out.
        await open(second, '/cart');
        await expect(
            second.locator('[data-test="cart-line-problem"]'),
        ).toContainText(`Someone is paying for “${title}” at this moment`);
        await expect(
            second.getByRole('button', { name: 'Check out' }),
        ).toBeDisabled();
        await expectNoSidewaysScroll(second);

        // The first lets her payment page run out: the piece is free again.
        await page
            .getByRole('button', { name: 'Let the page run out' })
            .click();
        await page.waitForURL(/\/cart$/);
        await whole(page);
        await expect(notices(page)).toContainText(
            'That payment was not completed, and nothing was charged.',
        );

        await open(second, '/cart');
        await expect(
            second.locator('[data-test="cart-line-problem"]'),
        ).toHaveCount(0);
        await checkOut(second);
        await second
            .getByRole('button', { name: 'Pay $215.00 (test)' })
            .click();
        await expectPaid(second);

        // And now it is the first whose cart says it is gone.
        await open(page, '/cart');
        await expect(
            page.locator('[data-test="cart-line-problem"]'),
        ).toContainText(`“${title}” has been sold.`);
        await expect(
            page.getByRole('button', { name: 'Check out' }),
        ).toBeDisabled();

        expect(secondProblems).toEqual([]);
    } finally {
        await context.close();
    }

    expect(problems).toEqual([]);
});

test('when the gateway’s message is lost, the order’s page finds out by itself', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(120_000);
    const problems = watchShop(page);
    const title = titleFor(testInfo, 'Unheard Stone');
    const piece = await makePiece(request, title, 6000);

    await addOriginal(page, piece);
    await open(page, '/cart');
    await checkOut(page);

    // Paid at the gateway; the shop is never told.
    await page
        .getByRole('button', { name: 'Pay, but lose the message' })
        .click();
    await page.waitForURL(/\/order\/[A-Za-z0-9]{64}$/);
    await expect(page.locator('main article')).toHaveAttribute(
        'data-state',
        /confirming|paid/,
    );

    // Nobody presses anything: the page asks, and the shop asks the gateway.
    await expectPaid(page);
    await expect(page.locator('[data-test="order-total"]')).toHaveText(
        '$75.00',
    );
    await expect(
        page.getByRole('button', { name: 'Go to the payment page' }),
    ).toHaveCount(0);
    expect((await storedPiece(request, piece.id)).availability).toBe('sold');

    expect(problems).toEqual([]);
});

test('a price that changes between the cart and "Check out" is shown before anything is ordered', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(120_000);
    const problems = watchShop(page);
    const title = titleFor(testInfo, 'Repriced Stone');
    const piece = await makePiece(request, title, 12000);

    await addOriginal(page, piece);
    await open(page, '/cart');
    await expect(total(page)).toHaveText('$135.00');

    // The studio changes the price while she is looking at her cart.
    await changePrice(request, piece.id, 15000);

    // The press orders nothing: she is told, and shown the new total.
    await page.getByRole('button', { name: 'Check out' }).click();
    await expect(notices(page)).toContainText(
        `The price of “${title}” has changed from $120.00 to $150.00. Your cart now shows the new price.`,
    );
    await expect(notices(page)).toBeFocused();
    await expect(page).toHaveURL(/\/cart$/);
    await expect(total(page)).toHaveText('$165.00');
    expect((await storedPiece(request, piece.id)).availability).toBe(
        'available',
    );

    // Pressed again, with the new price in front of her, it goes through.
    await checkOut(page);
    await expect(page.locator('[data-test="fake-total"]')).toHaveText(
        '$165.00',
    );
    await page.getByRole('button', { name: 'Pay $165.00 (test)' }).click();
    await expectPaid(page);
    await expect(page.locator('[data-test="order-total"]')).toHaveText(
        '$165.00',
    );

    expect(problems).toEqual([]);
});
