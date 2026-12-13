import { expect, test } from '@playwright/test';
import { whole } from './public-support';
import {
    addOriginal,
    animals,
    checkOut,
    chooseStyle,
    makePiece,
    open,
    openShop,
    titleFor,
    watchShop,
} from './shop-support';
import { settle } from './support';

/**
 * The shop's pages among the others (docs/motion.md): moving between them
 * leaves one whole page each time, as everywhere on the site, and the
 * order's page stops asking about its payment once the visitor leaves it.
 */

test.beforeAll(async ({ request }) => {
    await openShop(request);
});

test('a piece, the cart, the gallery, and back: one whole page each time', async ({
    page,
    request,
}, testInfo) => {
    const problems = watchShop(page);
    const piece = await makePiece(
        request,
        titleFor(testInfo, 'Moving Stone'),
        7000,
    );

    await addOriginal(page, piece);

    await page.getByRole('link', { name: 'See your cart' }).click();
    await expect(page).toHaveURL(/\/cart$/);
    expect((await whole(page)).frames[0].identity).toBe('site/cart');
    await expect(
        page.getByRole('heading', { level: 1, name: 'Your cart' }),
    ).toBeVisible();

    await page.getByRole('link', { name: 'Keep looking' }).click();
    await expect(page).toHaveURL(/\/gallery$/);
    expect((await whole(page)).frames[0].identity).toBe('site/gallery');

    await page.goBack();
    await expect(page).toHaveURL(/\/cart$/);
    await whole(page);
    // The cart that came back is in use, and is the server's, not a memory.
    await expect(page.locator('[data-test="cart-line"]')).toHaveCount(1);
    await expect(page.getByRole('button', { name: 'Check out' })).toBeEnabled();

    await page
        .locator('[data-test="cart-line"]')
        .getByRole('link', { name: piece.title })
        .click();
    await expect(page).toHaveURL(new RegExp(`/artwork/${piece.slug}$`));
    expect((await whole(page)).frames[0].identity).toBe('site/artwork');

    // Removing the only line leaves the page where it is, empty.
    await page.goBack();
    await whole(page);
    await page.getByRole('button', { name: /^Remove/ }).click();
    await expect(page.locator('main')).toContainText('Your cart is empty.');
    await whole(page);

    expect(problems).toEqual([]);
});

test('with reduced motion the shop’s pages change at once and are whole', async ({
    page,
    request,
}, testInfo) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const problems = watchShop(page);
    const piece = await makePiece(
        request,
        titleFor(testInfo, 'Still Stone'),
        7000,
    );

    await addOriginal(page, piece);
    await page.getByRole('link', { name: 'See your cart' }).click();
    await expect(page).toHaveURL(/\/cart$/);
    await whole(page);
    await checkOut(page);
    await whole(page);
    await page.getByRole('button', { name: /^Pay \$.* \(test\)$/ }).click();
    await page.waitForURL(/\/order\//);
    await whole(page);

    expect(problems).toEqual([]);
});

test('the order’s page stops asking about its payment when the visitor leaves it', async ({
    page,
    request,
}, testInfo) => {
    test.setTimeout(90_000);
    const problems = watchShop(page);
    const piece = await makePiece(
        request,
        titleFor(testInfo, 'Waiting Stone'),
        7000,
    );

    await addOriginal(page, piece);
    await open(page, '/cart');
    await checkOut(page);
    await page.getByRole('button', { name: 'Leave without paying' }).click();
    await page.waitForURL(/\/cart$/);
    await whole(page);

    const asked: string[] = [];
    page.on('request', (request) => {
        if (/\/order\/[A-Za-z0-9]{64}\/check$/.test(request.url())) {
            asked.push(request.method());
        }
    });

    // On the order's page, it asks by itself (first after two seconds).
    await page.getByRole('link', { name: 'See that order' }).click();
    await expect(page).toHaveURL(/\/order\//);
    await whole(page);
    await expect
        .poll(() => asked.length, { timeout: 20_000 })
        .toBeGreaterThan(0);
    // Asking changed nothing a visitor sees: still one page, still waiting.
    await expect(page.locator('main article')).toHaveAttribute(
        'data-state',
        'confirming',
    );
    await whole(page);

    // She leaves for her cart. The page that left asks no more.
    await page.getByRole('link', { name: 'Back to your cart' }).click();
    await expect(page).toHaveURL(/\/cart$/);
    await whole(page);
    await settle(page);
    const before = asked.length;

    // Longer than the wait before any of its next three looks (3, 4, 6 s).
    await expect
        .poll(() => asked.length, { timeout: 8_000, intervals: [8_500] })
        .toBe(before);
    await expect(page).toHaveURL(/\/cart$/);
    expect((await whole(page)).frames[0].identity).toBe('site/cart');

    expect(problems).toEqual([]);
});

for (const reduced of [false, true]) {
    test(`made to order${reduced ? ' with reduced motion' : ''}: the list, a series, a style and the cart are one whole page each time`, async ({
        page,
        request,
    }, testInfo) => {
        test.setTimeout(90_000);

        if (reduced) {
            await page.emulateMedia({ reducedMotion: 'reduce' });
        }

        const problems = watchShop(page);
        const title = titleFor(testInfo, 'Moving Animals');
        const series = await animals(request, title);

        await open(page, '/made-to-order');
        expect((await whole(page)).frames[0].identity).toBe(
            'site/made-to-order',
        );
        // Pressed on the tile's title: on a phone the middle of the tile
        // is its row of dots, which change the photograph instead.
        await page
            .locator('[data-test="series-card"]')
            .filter({ hasText: title })
            .getByRole('link')
            .first()
            .getByText(title)
            .click();
        await expect(page).toHaveURL(
            new RegExp(`/made-to-order/${series.slug}$`),
        );
        expect((await whole(page)).frames[0].identity).toBe('site/series');

        // Choosing a style is the same page: nothing leaves, nothing
        // enters, and what she typed stays.
        const note = page.getByRole('textbox', {
            name: /Anything you would like Cornelia to know/,
        });
        await note.fill('Typed before choosing');
        const picture = page.locator('main figure img').first();
        const before = await picture.getAttribute('src');
        await chooseStyle(page, 'Sheep');
        await expect(page).toHaveURL(/\?style=sheep$/);
        expect((await whole(page)).frames[0].identity).toBe('site/series');
        await expect(picture).not.toHaveAttribute('src', before ?? '');
        await expect(picture).toHaveCSS('opacity', '1');
        await expect(note).toHaveValue('Typed before choosing');
        await chooseStyle(page, 'Pig');
        await expect(page).toHaveURL(/\?style=pig$/);
        await whole(page);

        // Back leaves the series (a style replaces the address, it does
        // not pile up in the history).
        await page.goBack();
        await expect(page).toHaveURL(/\/made-to-order$/);
        expect((await whole(page)).frames[0].identity).toBe(
            'site/made-to-order',
        );
        await page.goForward();
        await expect(page).toHaveURL(/\?style=pig$/);
        await whole(page);

        await page
            .getByRole('button', { name: `Add ${title} to cart` })
            .click();
        await expect(
            page.locator('[data-test="cart-answer"] [role="status"]'),
        ).toContainText('in your cart.');
        await whole(page);
        await page.getByRole('link', { name: 'See your cart' }).click();
        await expect(page).toHaveURL(/\/cart$/);
        expect((await whole(page)).frames[0].identity).toBe('site/cart');
        await page
            .locator('[data-test="cart-line"]')
            .getByRole('link', { name: title })
            .first()
            .click();
        await expect(page).toHaveURL(/\?style=pig$/);
        expect((await whole(page)).frames[0].identity).toBe('site/series');

        expect(problems).toEqual([]);
    });
}
