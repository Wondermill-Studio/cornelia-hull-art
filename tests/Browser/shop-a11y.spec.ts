import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { accessibilityFindings } from './a11y-support';
import { whole } from './public-support';
import {
    addPrint,
    animals,
    makePiece,
    openPrints,
    openShop,
    titleFor,
} from './shop-support';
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

        // The gallery with the shop on: what can be bought noted on each
        // card, a purchasing filter on, and its menu open.
        await page.goto(themed('/gallery', theme) + '&purchase=for-sale');
        await check(page, theme);
        await page
            .getByRole('group', { name: 'Filter the gallery' })
            .getByRole('button', { name: 'Purchasing: For sale' })
            .click();
        await expect(page.getByRole('menu')).toBeVisible();
        await check(page, theme);
        await page.keyboard.press('Escape');
        await expect(page.getByRole('menu')).toHaveCount(0);

        // A piece with its price, "Add to cart" for it and for a print.
        await page.goto(themed(`/artwork/${piece.slug}`, theme));
        await check(page, theme);

        // The print panel, open; a refusal (more prints than a cart may
        // hold), then what was added.
        await openPrints(page);
        await check(page, theme);
        await addPrint(page, title, 'A4', 999);
        await expect(
            page.locator('[data-test="print-quantity-error"]'),
        ).not.toBeEmpty();
        await check(page, theme);

        await addPrint(page, title, 'A4', 2);
        // One answer at a time, as a person reads them: the print's first.
        await expect(
            page.locator('[data-test="cart-answer"] [role="status"]'),
        ).toContainText('A4 print');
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

for (const theme of themes) {
    test(`made to order in ${theme}: the list, a series, its styles, a note refused, the cart, the order`, async ({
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
        await page.emulateMedia({ reducedMotion: 'reduce' });

        const title = titleFor(testInfo, 'Checked Animals');
        const series = await animals(request, title);
        const asked = await animals(request, `${title} asked`, {
            direct: false,
        });
        const path = `/made-to-order/${series.slug}`;

        // The list of series, with prices.
        await page.goto(themed('/made-to-order', theme));
        await expect(
            page.locator('[data-test="series-card"]').first(),
        ).toBeVisible();
        await check(page, theme);

        // A series before a style is chosen, and what it says when
        // "Add to cart" is pressed without one.
        await page.goto(themed(path, theme));
        await check(page, theme);
        await page
            .getByRole('button', { name: `Add ${title} to cart` })
            .click();
        await expect(
            page.locator('[data-test="cart-answer"] [role="alert"]'),
        ).not.toBeEmpty();
        await check(page, theme);

        // A style chosen; a note too long; a note refused; then added.
        await page.goto(`${themed(path, theme)}&style=sheep`);
        await check(page, theme);
        const note = page.getByRole('textbox', {
            name: /Anything you would like Cornelia to know/,
        });
        await note.fill('x'.repeat(520));
        await expect(page.locator('[data-test="note-count"]')).toContainText(
            'too many',
        );
        await check(page, theme);
        await note.fill('xxx');
        await page
            .getByRole('button', { name: `Add ${title} to cart` })
            .click();
        await expect(page.locator('[data-test="note-error"]')).not.toBeEmpty();
        await check(page, theme);
        await note.fill('A pink ribbon, please.');
        await page
            .getByRole('button', { name: `Add ${title} to cart` })
            .click();
        await expect(
            page.locator('[data-test="cart-answer"] [role="status"]'),
        ).toContainText('in your cart.');
        await check(page, theme);

        // A series she agrees first: the way to ask, and nothing to pay.
        await page.goto(themed(`/made-to-order/${asked.slug}`, theme));
        await expect(
            page.locator('[data-test="series-by-request"]'),
        ).toBeVisible();
        await check(page, theme);

        // The cart with a note; the note refused; the note saved.
        await page.goto(themed('/cart', theme));
        const line = page.locator('[data-test="cart-line"]');
        await expect(line).toHaveCount(1);
        await check(page, theme);
        await line.getByRole('textbox').fill('xxx');
        await line.getByRole('button', { name: /^Save note/ }).click();
        await expect(line.locator('[data-test="note-error"]')).not.toBeEmpty();
        await check(page, theme);
        await line.getByRole('textbox').fill('A blue ribbon, please.');
        await line.getByRole('button', { name: /^Save note/ }).click();
        await expect(line.locator('[data-test="cart-note-status"]')).toHaveText(
            'Your note is saved.',
        );
        await check(page, theme);

        // Paid: the order's page with the style, the note and "made for you".
        await page.getByRole('button', { name: 'Check out' }).click();
        await page.waitForURL(/\/fake-gateway\/pay\//);
        await settle(page);
        await page.getByRole('button', { name: /^Pay \$.* \(test\)$/ }).click();
        await page.waitForURL(/\/order\//);
        const orderPath = new URL(page.url()).pathname;
        await page.goto(themed(orderPath, theme));
        await expect(page.locator('main article')).toHaveAttribute(
            'data-state',
            'paid',
        );
        await expect(
            page.locator('[data-test="order-line-note"]'),
        ).toBeVisible();
        await check(page, theme);
    });
}

test("the commission form's choices show the site's ring to the keyboard", async ({
    page,
}, testInfo) => {
    test.skip(
        testInfo.project.name !== 'shop-desktop',
        'one window is enough for a focus ring',
    );

    for (const theme of ['morning-mist', 'blue-hour'] as const) {
        await page.goto(themed('/commissions', theme));
        await settle(page);
        const first = page.getByLabel('A painted stone');
        const ring = await page.evaluate(() => {
            const probe = document.createElement('span');
            probe.style.color = 'var(--ring)';
            document.body.append(probe);
            const colour = getComputedStyle(probe).color;
            probe.remove();

            return colour;
        });

        // By the keyboard, from the field before it.
        await first.focus();
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('ArrowUp');
        await expect(first).toBeFocused();
        // The whole ring, not the half-strength default outline.
        await expect(first).toHaveCSS('outline-style', 'solid');
        await expect(first).toHaveCSS('outline-width', '2px');
        await expect(first).toHaveCSS('outline-color', ring);
    }
});
