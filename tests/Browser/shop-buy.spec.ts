import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { whole } from './public-support';
import {
    addOriginal,
    addPrint,
    addPrintButton,
    buyAPrint,
    changePrice,
    checkOut,
    expectNoSidewaysScroll,
    expectPaid,
    makePiece,
    open,
    openShop,
    pictures,
    printPanel,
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

/**
 * Goes on towards the end of the gallery's pieces as someone scrolling
 * does: to "More pieces" while there is one, else to the end of the page.
 * The gallery asks for the next batch by itself when that link is in or
 * near the window (gallery.tsx). A jump straight to the end of the
 * document is not that under a footer taller than the window: the link is
 * passed in one step, is then above the window, and nothing is asked for
 * until it is brought back. In a run of every test the footer carries a
 * link for each of fifteen and more pages that other tests put on the
 * site, and on a phone is taller than the window.
 */
async function towardsTheEnd(page: Page): Promise<void> {
    // In one step in the page: the link goes when its batch arrives, and
    // a locator would wait for one that is not coming back.
    await page.evaluate(() => {
        const more = Array.from(document.querySelectorAll('main a')).find(
            (link) => /more pieces/i.test(link.textContent ?? ''),
        );

        if (more) {
            more.scrollIntoView({ block: 'end' });
        } else {
            window.scrollTo(0, document.body.scrollHeight);
        }
    });
}

const total = (page: Page) => page.locator('[data-test="cart-total"]');
const lines = (page: Page) => page.locator('[data-test="cart-line"]');
const notices = (page: Page) => page.locator('[data-test="cart-notices"]');
/**
 * The link to the cart in the header's navigation, shown or not: on a
 * phone the navigation is behind the menu button, and its links are on
 * the page only while the menu is open.
 */
// Every link to the cart in the header: the one in the row of links, and
// the bag a narrow header shows in the row's place. Both are there while
// the cart holds something, one of them hidden; neither with an empty cart.
const cartLinks = (page: Page) => page.locator('header a[href="/cart"]');
const cartInRow = (page: Page) => page.locator('header nav a[href="/cart"]');
const cartBag = (page: Page) => page.locator('header [data-header-cart]');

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
    const flag = page.locator('main article [data-flag="original"]');
    await expect(flag).toHaveText('Original: $120');
    // No prints of it: no print flag and no "Buy a print".
    await expect(page.locator('main article [data-flag="print"]')).toHaveCount(
        0,
    );
    await expect(buyAPrint(page)).toHaveCount(0);
    // Nothing in the cart yet: no link to it anywhere in the header.
    await expect(cartLinks(page)).toHaveCount(0);
    await expectFits(page);
    await addOriginal(page, piece);
    // The link is there as soon as the piece is in, with no new page.
    await expect(cartInRow(page)).toHaveText('Cart (1)');
    await expect(cartBag(page)).toHaveAttribute('aria-label', 'Cart, 1 item');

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
        await expect(cartBag(page)).toBeHidden();
    }

    if (testInfo.project.name === 'shop-mobile') {
        // The links are in the menu here; the cart itself stays in the
        // header, as a bag with the number of things in it.
        await expect(cartBag(page)).toBeVisible();
        await expect(cartBag(page)).toHaveText('1');
        await expect(cartInRow(page)).toBeHidden();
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
    await expect(flag).toHaveText('Sold');
    await expect(page.locator('main article')).not.toContainText('$120');
    await expect(cartLinks(page)).toHaveCount(0);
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
                await towardsTheEnd(page);

                return card.count();
            },
            { timeout: 60_000 },
        )
        .toBe(1);
    await expect(card.locator('[data-flag="original"]')).toHaveText('Sold');
    await expect(card.locator('[data-flag="print"]')).toHaveCount(0);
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
    // The original keeps the page's main button; prints wait behind theirs.
    await expect(
        page.getByRole('button', { name: `Add ${title} to cart` }),
    ).toBeVisible();
    await expect(buyAPrint(page)).toHaveAttribute('aria-expanded', 'false');
    await expect(printPanel(page)).toHaveCount(0);
    await expect(page.getByLabel('How many')).toHaveCount(0);

    await addPrint(page, title, 'A4', 4);
    // More than there are: refused in words beside the number, inside
    // the panel, and nothing is added.
    const refusal = printPanel(page).locator(
        '[data-test="print-quantity-error"]',
    );
    await expect(refusal).toContainText('Only 3 of that print are left');
    await expect(printPanel(page).getByLabel('How many')).toHaveAttribute(
        'aria-invalid',
        'true',
    );
    await expect(
        printPanel(page).getByLabel('How many'),
    ).toHaveAccessibleDescription(/Only 3 of that print are left/);
    await expect(
        page.locator('[data-test="cart-answer"] [role="alert"]'),
    ).toBeEmpty();
    await expect(printPanel(page)).toBeVisible();

    await printPanel(page).getByLabel('How many').fill('2');
    // Pressed twice in one moment (the form sent twice before the page
    // has drawn again): two are added, not four.
    await addPrintButton(page, title, 'A4').evaluate(
        (button: HTMLButtonElement) => {
            button.form?.requestSubmit(button);
            button.form?.requestSubmit(button);
        },
    );
    await expect(
        page.locator('[data-test="cart-answer"] [role="status"]'),
    ).toContainText('in your cart');
    // The panel stays open once a print is in the cart.
    await expect(printPanel(page)).toBeVisible();
    await expect(buyAPrint(page)).toHaveAttribute('aria-expanded', 'true');
    await expectFits(page);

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
    await expect(buyAPrint(page)).toHaveCount(0);
    await expect(page.locator('main article [data-flag="print"]')).toHaveCount(
        0,
    );
    await expect(page.getByRole('button', { name: /Add print/ })).toHaveCount(
        0,
    );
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
        await expect(
            second.locator('main article [data-flag="original"]'),
        ).toHaveText('Original: on hold');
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
        // She let it go herself, so the shop will ask her to wait before
        // it keeps the piece for her again: said now, not after a press.
        await expect(notices(page)).toContainText(
            `So that others have a chance to buy “${title}”, please wait about 10 minutes before checking out with it again.`,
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

test('a sold piece still offers its prints, behind "Buy a print", worked by keyboard', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(120_000);
    const problems = watchShop(page);
    const title = titleFor(testInfo, 'Sold Stone With Prints');
    const piece = await makePiece(
        request,
        title,
        20000,
        [
            { label: 'Small', price: 1500 },
            { label: 'Large', price: 3000 },
            { label: 'Poster', price: 900, stock: 0 },
        ],
        'sold',
    );

    await open(page, `/artwork/${piece.slug}`);
    const article = page.locator('main article');

    // The two notes are independent: the original is sold; prints are
    // from the lowest price that can be bought (not the sold-out $9).
    await expect(article.locator('[data-flag="original"]')).toHaveText('Sold');
    await expect(article.locator('[data-flag="print"]')).toHaveText(
        'Print: from $15',
    );
    await expect(
        page.getByRole('button', { name: `Add ${title} to cart` }),
    ).toHaveCount(0);

    // By keyboard: the button opens the panel under it and says so.
    const trigger = buyAPrint(page);
    await expect(trigger).toHaveAttribute('aria-expanded', 'false');
    await trigger.focus();
    await page.keyboard.press('Enter');
    await expect(trigger).toHaveAttribute('aria-expanded', 'true');
    const panel = printPanel(page);
    await expect(panel).toBeVisible();
    expect(await trigger.getAttribute('aria-controls')).toBe(
        await panel.locator('xpath=..').getAttribute('id'),
    );

    // The sizes are one choice; a sold-out size is shown and cannot be chosen.
    const sizes = panel.getByRole('group', { name: 'Choose a size' });
    await expect(sizes.getByRole('radio')).toHaveCount(3);
    await expect(sizes.getByRole('radio', { name: /Small/ })).toBeChecked();
    await expect(sizes.getByRole('radio', { name: /Poster/ })).toBeDisabled();
    await expect(sizes).toContainText('Sold out');
    await expect(panel.locator('[data-test="print-chosen"]')).toHaveText(
        'Small print: $15 each',
    );

    // Tab reaches the choice; the arrow keys change it, and the price with it.
    await page.keyboard.press('Tab');
    await expect(sizes.getByRole('radio', { name: /Small/ })).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(sizes.getByRole('radio', { name: /Large/ })).toBeChecked();
    await expect(panel.locator('[data-test="print-chosen"]')).toHaveText(
        'Large print: $30 each',
    );
    await page.keyboard.press('Tab');
    await expect(panel.getByLabel('How many')).toBeFocused();
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.type('2');
    await page.keyboard.press('Tab');
    await expect(addPrintButton(page, title, 'Large')).toBeFocused();
    await expectFits(page);
    await page.keyboard.press('Enter');

    await expect(
        page.locator('[data-test="cart-answer"] [role="status"]'),
    ).toContainText('in your cart');
    await expect(panel).toBeVisible();
    await expect(cartInRow(page)).toHaveText('Cart (2)');
    await expect(cartBag(page)).toHaveAttribute('aria-label', 'Cart, 2 items');

    // Closing it puts the panel away again.
    await trigger.click();
    await expect(trigger).toHaveAttribute('aria-expanded', 'false');
    await expect(panel).toHaveCount(0);

    await page.getByRole('link', { name: 'See your cart' }).click();
    await whole(page);
    await expect(lines(page)).toHaveCount(1);
    await expect(lines(page)).toContainText('$30.00 each');
    await expect(total(page)).toHaveText('$75.00');

    // The last line removed: the cart is empty and its link is gone at
    // once, though the page is still there.
    await lines(page)
        .getByRole('button', { name: /Remove/ })
        .click();
    await expect(page.locator('main')).toContainText('Your cart is empty.');
    await expect(cartLinks(page)).toHaveCount(0);
    await expect(page).toHaveURL(/\/cart$/);

    expect(problems).toEqual([]);
});

/** Goes down the gallery until every piece of the chosen filters is on the page. */
async function everyPiece(page: Page): Promise<void> {
    await expect
        .poll(
            async () => {
                await towardsTheEnd(page);

                return page
                    .getByRole('link', { name: /[Mm]ore pieces/ })
                    .count();
            },
            { timeout: 60_000 },
        )
        .toBe(0);
}

test('the gallery flags what can be bought, and the purchasing filter narrows it', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(150_000);
    const problems = watchShop(page);
    const forSale = await makePiece(
        request,
        titleFor(testInfo, 'Flagged For Sale'),
        8500,
    );
    const prints = await makePiece(
        request,
        titleFor(testInfo, 'Flagged Prints Only'),
        8500,
        [
            { label: 'A5', price: 1500 },
            { label: 'A4', price: 1500 },
        ],
        'not_for_sale',
    );
    const card = (title: string) => page.locator('main a', { hasText: title });

    await open(page, '/gallery?collection=stones');
    const filters = page.getByRole('group', { name: 'Filter the gallery' });
    const purchasing = filters.getByRole('button', { name: /^Purchasing/ });
    await expect(purchasing).toHaveAccessibleName('Purchasing: All');
    await expect(
        page.getByRole('link', { name: 'Clear filters' }),
    ).toHaveAttribute('href', '/gallery');

    // The dollar-sign menu, by keyboard: All, For sale, Has prints.
    await purchasing.focus();
    await page.keyboard.press('Enter');
    const menu = page.getByRole('menu');
    await expect(menu.getByRole('menuitemradio')).toHaveText([
        /^All\s*\d+$/,
        /^For sale\s*\d+$/,
        /^Has prints\s*\d+$/,
    ]);
    await expect(
        menu.getByRole('menuitemradio', { name: /^All/ }),
    ).toBeChecked();
    await page.keyboard.press('ArrowDown');
    await expect(
        menu.getByRole('menuitemradio', { name: /^For sale/ }),
    ).toBeFocused();
    await page.keyboard.press('Enter');

    await expect(page).toHaveURL(
        /\/gallery\?collection=stones&purchase=for-sale$/,
    );
    await expect(page.getByRole('status')).toContainText('Stones, For sale');
    await expect(purchasing).toHaveAccessibleName('Purchasing: For sale');
    await expect(purchasing).toContainText('For sale');
    await expectFits(page);

    // Every piece whose original is for sale, and only those: each says
    // "Original:" and none is the piece that is not for sale.
    await everyPiece(page);
    await expect(card(forSale.title)).toHaveCount(1);
    await expect(
        card(forSale.title).locator('[data-flag="original"]'),
    ).toHaveText('Original: $85');
    await expect(
        card(forSale.title).locator('[data-flag="print"]'),
    ).toHaveCount(0);
    await expect(card(prints.title)).toHaveCount(0);
    const cards = page.locator('main a[href^="/artwork/"]');
    await expect(
        cards.filter({ has: page.locator('[data-flag="original"]') }),
    ).toHaveCount(await cards.count());
    await page.evaluate(() => window.scrollTo(0, 0));
    await pictures(page);

    // Has prints, by pointer; the collection stays chosen.
    await purchasing.click();
    await page.getByRole('menuitemradio', { name: /^Has prints/ }).click();
    await expect(page).toHaveURL(
        /\/gallery\?collection=stones&purchase=prints$/,
    );
    await expect(page).toHaveTitle(
        'Stones · Has prints · Gallery · Cornelia Hull',
    );
    await everyPiece(page);
    // Not for sale, with prints at one price: no note for the original, no "from".
    await expect(card(prints.title)).toHaveCount(1);
    await expect(
        card(prints.title).locator('[data-flag="original"]'),
    ).toHaveCount(0);
    await expect(card(prints.title).locator('[data-flag="print"]')).toHaveText(
        'Print: $15',
    );
    await expect(card(forSale.title)).toHaveCount(0);
    await page.evaluate(() => window.scrollTo(0, 0));
    await pictures(page);

    // "Clear filters" takes every filter off.
    await page.getByRole('link', { name: 'Clear filters' }).click();
    await expect(page).toHaveURL(/\/gallery$/);
    await expect(purchasing).toHaveAccessibleName('Purchasing: All');
    await expect(page.getByRole('link', { name: 'Clear filters' })).toHaveCount(
        0,
    );

    expect(problems).toEqual([]);
});
