import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { accessibilityFindings } from './a11y-support';
import { whole } from './public-support';
import {
    addPrint,
    animals,
    checkOut,
    expectNoSidewaysScroll,
    expectPaid,
    makePiece,
    open,
    openShop,
    pictures,
    titleFor,
    watchShop,
} from './shop-support';
import { settle } from './support';

/**
 * What she types in her cart and what she orders (design audit AU-01 and
 * AU-28). "Check out" orders the cart as the server has it and sends
 * nothing typed on the page, so a number or a note she changed and did
 * not save must never be paid for unseen: the button waits and says what
 * to save. And a number the cart cannot take is refused at its field,
 * which goes back to what the cart holds. No money moves and every buyer
 * is made up.
 */

test.beforeAll(async ({ request }) => {
    await openShop(request);
});

const lines = (page: Page) => page.locator('[data-test="cart-line"]');
const total = (page: Page) => page.locator('[data-test="cart-total"]');
const unsaved = (page: Page) => page.locator('[data-test="cart-unsaved"]');
const checkOutButton = (page: Page) =>
    page.getByRole('button', { name: 'Check out' });

test('what she changed in her cart and did not save is never ordered: "Check out" waits and says what to save', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(180_000);
    const problems = watchShop(page);
    const printed = titleFor(testInfo, 'Edited Stone');
    const made = titleFor(testInfo, 'Edited Animals');
    const piece = await makePiece(request, printed, 30000, [
        { label: 'A4', price: 4500, stock: 5 },
    ]);
    const series = await animals(request, made);

    // One print, and one pig with a note.
    await open(page, `/artwork/${piece.slug}`);
    await addPrint(page, printed, 'A4', 1);
    await expect(
        page.locator('[data-test="cart-answer"] [role="status"]'),
    ).toContainText('in your cart');
    await open(page, `/made-to-order/${series.slug}?style=pig`);
    await page
        .getByRole('textbox', {
            name: /Anything you would like Cornelia to know/,
        })
        .fill('A red ribbon, please.');
    await pictures(page);
    await page.getByRole('button', { name: `Add ${made} to cart` }).click();
    await expect(
        page.locator('[data-test="cart-answer"] [role="status"]'),
    ).toContainText('in your cart');

    await open(page, '/cart');
    const print = lines(page).filter({ hasText: printed });
    const pig = lines(page).filter({ hasText: made });
    const howMany = print.getByLabel(/How many/);
    const note = pig.getByRole('textbox');
    await expect(lines(page)).toHaveCount(2);
    await expect(total(page)).toHaveText('$145.00');

    // As it arrives: nothing to save, and nothing in the way.
    await expect(unsaved(page)).toBeEmpty();
    await expect(checkOutButton(page)).toBeEnabled();
    await expect(
        pig.getByRole('button', { name: /^Save note/ }),
    ).toBeDisabled();

    // A number typed and not saved: the cart still holds one, so the
    // total has not moved, the field says so, and "Check out" waits.
    await howMany.fill('3');
    await expect(
        print.locator('[data-test="cart-quantity-status"]'),
    ).toHaveText('Not saved yet. Press “Update” to save it.');
    await expect(total(page)).toHaveText('$145.00');
    await expect(checkOutButton(page)).toBeDisabled();
    await expect(unsaved(page)).toHaveText(
        `You changed how many of “${printed}” and have not saved it. Press “Update” first, so that you order what you see on this page.`,
    );
    await expect(checkOutButton(page)).toHaveAccessibleDescription(
        /have not saved it/,
    );

    // A note typed and not saved as well: both are named, in the cart's order.
    await note.fill('A blue ribbon instead.');
    await expect(pig.locator('[data-test="cart-note-status"]')).toHaveText(
        'Not saved yet.',
    );
    await expect(unsaved(page)).toHaveText(
        `You changed how many of “${printed}” and your note for “${made}” and have not saved them. Press “Update” and “Save note” first, so that you order what you see on this page.`,
    );
    await expectNoSidewaysScroll(page);
    expect(await accessibilityFindings(page)).toEqual([]);

    // Typing the saved number back is nothing to save.
    await howMany.fill('1');
    await expect(unsaved(page)).toHaveText(
        `You changed your note for “${made}” and have not saved it. Press “Save note” first, so that you order what you see on this page.`,
    );
    await expect(
        print.locator('[data-test="cart-quantity-status"]'),
    ).toBeEmpty();
    await howMany.fill('3');

    // "Update" saves the number and says so. The note she is still
    // writing is kept in its box, and still waits.
    await print.getByRole('button', { name: 'Update' }).click();
    await expect(
        print.locator('[data-test="cart-quantity-status"]'),
    ).toHaveText('Your cart now has 3.');
    await expect(total(page)).toHaveText('$235.00');
    await expect(note).toHaveValue('A blue ribbon instead.');
    await expect(checkOutButton(page)).toBeDisabled();
    await expect(unsaved(page)).toContainText(`your note for “${made}”`);
    await expect(unsaved(page)).not.toContainText('how many');

    await pig.getByRole('button', { name: /^Save note/ }).click();
    await expect(pig.locator('[data-test="cart-note-status"]')).toHaveText(
        'Your note is saved.',
    );
    await expect(unsaved(page)).toBeEmpty();
    await expect(checkOutButton(page)).toBeEnabled();
    await expectNoSidewaysScroll(page);
    expect(await accessibilityFindings(page)).toEqual([]);

    // What she pays for is what the page showed.
    await checkOut(page);
    await expect(page.locator('[data-test="fake-total"]')).toHaveText(
        '$235.00',
    );
    await page.getByRole('button', { name: 'Pay $235.00 (test)' }).click();
    await expectPaid(page);
    await settle(page);
    const ordered = page.locator('[data-test="order-line"]');
    await expect(ordered.filter({ hasText: printed })).toContainText(
        '3 at $45.00 each',
    );
    await expect(
        ordered
            .filter({ hasText: made })
            .locator('[data-test="order-line-note"]'),
    ).toHaveText('Your note: A blue ribbon instead.');
    await expect(page.locator('[data-test="order-total"]')).toHaveText(
        '$235.00',
    );

    expect(problems).toEqual([]);
});

test('a number her cart cannot take is refused at its field, which goes back to what the cart holds', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(120_000);
    const problems = watchShop(page);
    const title = titleFor(testInfo, 'Scarce Stone');
    const piece = await makePiece(request, title, 30000, [
        { label: 'A4', price: 4500, stock: 3 },
    ]);

    await open(page, `/artwork/${piece.slug}`);
    await addPrint(page, title, 'A4', 2);
    await expect(
        page.locator('[data-test="cart-answer"] [role="status"]'),
    ).toContainText('in your cart');

    await open(page, '/cart');
    const line = lines(page);
    const howMany = line.getByLabel(/How many/);
    const refusal = line.locator('[data-test="cart-quantity-error"]');
    const status = line.locator('[data-test="cart-quantity-status"]');
    await expect(line).toHaveCount(1);
    await expect(howMany).toHaveValue('2');
    // The field's own limit is what is left, not the most a cart may hold.
    await expect(howMany).toHaveAttribute('max', '3');
    await expect(total(page)).toHaveText('$105.00');

    // More than are left: the reason beside the field and tied to it,
    // the field back at the cart's number, and nothing left unsaved.
    await howMany.fill('5');
    await line.getByRole('button', { name: 'Update' }).click();
    await expect(refusal).toContainText('Only 3 of');
    await expect(refusal).toContainText('are left');
    await expect(howMany).toHaveValue('2');
    await expect(howMany).toHaveAttribute('aria-invalid', 'true');
    await expect(howMany).toHaveAccessibleDescription(/Only 3 of/);
    await expect(status).toBeEmpty();
    await expect(line).toContainText('$90.00');
    await expect(total(page)).toHaveText('$105.00');
    await expect(unsaved(page)).toBeEmpty();
    await expect(checkOutButton(page)).toBeEnabled();
    await expectNoSidewaysScroll(page);
    expect(await accessibilityFindings(page)).toEqual([]);

    // None at all is not a number of prints: "Remove" is for that.
    await howMany.fill('0');
    await line.getByRole('button', { name: 'Update' }).click();
    await expect(refusal).toContainText('Choose how many, from 1 to');
    await expect(howMany).toHaveValue('2');

    // The last of them: taken, said, and the refusal is gone.
    await howMany.fill('3');
    await line.getByRole('button', { name: 'Update' }).click();
    await expect(status).toHaveText('Your cart now has 3.');
    await expect(refusal).toHaveCount(0);
    await expect(howMany).toHaveValue('3');
    await expect(howMany).not.toHaveAttribute('aria-invalid', 'true');
    await expect(total(page)).toHaveText('$150.00');
    await whole(page);

    expect(problems).toEqual([]);
});
