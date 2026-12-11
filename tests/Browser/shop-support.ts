import { expect } from '@playwright/test';
import type {
    APIRequestContext,
    Locator,
    Page,
    TestInfo,
} from '@playwright/test';
import { whole } from './public-support';
import { settle, watchForProblems } from './support';

/**
 * For the shop's tests (shop-*.spec.ts). The shop is on for all of them
 * (shop.setup.ts), payments go through the fake gateway's test payment
 * page, which takes no money, and every buyer is made up. Each test makes
 * and buys a piece of its own, so tests never wait on each other.
 */

/** The flat shipping rate the shop's tests run with: $15.00. */
export const shipping = 1500;

export type ShopPiece = {
    id: number;
    title: string;
    slug: string;
    availability: string;
    price_cents: number;
    prints: { label: string; price_cents: number; stock: number | null }[];
};

export async function openShop(request: APIRequestContext): Promise<void> {
    // "Take commission requests" goes on and off with the shop here.
    const response = await request.put('/e2e/fixtures/shop', {
        data: { enabled: true, shipping },
    });

    expect(response.ok()).toBe(true);
    expect(await response.json()).toEqual({ enabled: true, shipping });
}

export async function closeShop(request: APIRequestContext): Promise<void> {
    const response = await request.put('/e2e/fixtures/shop', {
        data: { enabled: false, shipping: 0 },
    });

    expect(response.ok()).toBe(true);
}

/** A title no other test, window or repeat uses. */
export function titleFor(testInfo: TestInfo, label: string): string {
    return `${label} ${testInfo.project.name.replace('shop-', '')} ${testInfo.repeatEachIndex}-${testInfo.retry} ${Math.random().toString(36).slice(2, 7)}`;
}

/** A piece on the site, for sale at a set price (in cents), with any prints. */
export async function makePiece(
    request: APIRequestContext,
    title: string,
    price: number,
    prints: { label: string; price: number; stock?: number }[] = [],
    /** `sold` or `not_for_sale` for a piece whose original cannot be bought. */
    availability: 'available' | 'sold' | 'not_for_sale' = 'available',
): Promise<ShopPiece> {
    const response = await request.post('/e2e/fixtures/shop/pieces', {
        data: { title, price, prints, availability },
        timeout: 60_000,
    });

    if (!response.ok()) {
        throw new Error(
            `The piece could not be made: ${response.status()} ${await response.text()}`,
        );
    }

    return (await response.json()) as ShopPiece;
}

export async function storedPiece(
    request: APIRequestContext,
    id: number,
): Promise<ShopPiece> {
    return (await (
        await request.get(`/e2e/fixtures/artwork/${id}`)
    ).json()) as ShopPiece;
}

/** The studio changes a price while a visitor has the piece in her cart. */
export async function changePrice(
    request: APIRequestContext,
    id: number,
    price: number,
    print?: string,
): Promise<void> {
    const response = await request.patch(`/e2e/fixtures/shop/pieces/${id}`, {
        data: { price, print },
    });

    expect(response.ok()).toBe(true);
}

export type ShopSeries = {
    id: number;
    title: string;
    slug: string;
    price_cents: number;
    styles: { label: string; adds_cents: number }[];
};

/**
 * A made-to-order series on the site, bought directly unless `direct` is
 * false. Prices in cents. Each photograph names the styles it shows.
 */
export async function makeSeries(
    request: APIRequestContext,
    title: string,
    options: {
        price?: number;
        direct?: boolean;
        notes?: boolean;
        lead_time?: string;
        styles?: { label: string; adds?: number }[];
        /** `label` is the studio's working word; only `caption` is shown on the site. */
        photos?: { label: string; caption?: string; shows?: string[] }[];
    } = {},
): Promise<ShopSeries> {
    const response = await request.post('/e2e/fixtures/shop/series', {
        data: { title, ...options },
        timeout: 60_000,
    });

    if (!response.ok()) {
        throw new Error(
            `The series could not be made: ${response.status()} ${await response.text()}`,
        );
    }

    return (await response.json()) as ShopSeries;
}

/** The pig-and-sheep series most tests use: three photographs, one of them showing both. */
export function animals(
    request: APIRequestContext,
    title: string,
    options: Parameters<typeof makeSeries>[2] = {},
): Promise<ShopSeries> {
    return makeSeries(request, title, {
        price: 8500,
        styles: [{ label: 'Pig' }, { label: 'Sheep', adds: 1000 }],
        photos: [
            { label: 'pig crop', caption: 'Pig alone', shows: ['Pig'] },
            { label: 'sheep crop', caption: 'Sheep alone', shows: ['Sheep'] },
            {
                label: 'pair, retake',
                caption: 'Both together',
                shows: ['Pig', 'Sheep'],
            },
        ],
        ...options,
    });
}

/** The studio changes a series' price while a visitor has a piece from it in her cart. */
export async function changeSeriesPrice(
    request: APIRequestContext,
    id: number,
    price: number,
): Promise<void> {
    const response = await request.patch(`/e2e/fixtures/shop/series/${id}`, {
        data: { price },
    });

    expect(response.ok()).toBe(true);
}

/** On a series' page: chooses the style by its link and waits for its page. */
export async function chooseStyle(page: Page, label: string): Promise<void> {
    await page
        .getByRole('navigation', { name: 'Styles' })
        .getByRole('link', { name: new RegExp(`^${label}\\b`) })
        .click();
    await expect(
        page
            .getByRole('navigation', { name: 'Styles' })
            .getByRole('heading', { name: `Style: ${label}` }),
    ).toBeVisible();
    await settle(page);
    await pictures(page);
}

/**
 * Waits until every picture the page has asked for has arrived. Going to the payment
 * page and back is a whole new page each time, and the browser cancels
 * whatever the page being left was still fetching: a cart's small picture
 * cancelled that way is the page being left, not a fault, but
 * watchForProblems() cannot tell. So a test lets the pictures arrive
 * before a press that leaves the page (seen once in thirty runs without).
 */
export async function pictures(page: Page): Promise<void> {
    await page.waitForFunction(() =>
        Array.from(document.images)
            .filter((image) => {
                // One further down that loads only when scrolled near
                // has not been asked for, so nothing of it can be cancelled.
                const box = image.getBoundingClientRect();

                return (
                    image.getClientRects().length > 0 &&
                    (image.loading !== 'lazy' ||
                        (box.bottom > 0 && box.top < window.innerHeight))
                );
            })
            .every((image) => image.complete),
    );
}

/** The page of the address, whole and at rest. */
export async function open(page: Page, path: string): Promise<void> {
    // The page being left first: see pictures().
    await pictures(page);
    await page.goto(path);
    await settle(page);
    await whole(page);
    await pictures(page);
}

/** Opens the piece's page and presses "Add to cart" for the original. */
export async function addOriginal(page: Page, piece: ShopPiece): Promise<void> {
    await open(page, `/artwork/${piece.slug}`);
    await page
        .getByRole('button', { name: `Add ${piece.title} to cart` })
        .click();
    await expect(
        page.locator('[data-test="cart-answer"] [role="status"]'),
    ).toContainText(`“${piece.title}” is in your cart.`);
}

/** "Buy a print" on a piece's page, and the panel it opens. */
export const buyAPrint = (page: Page) =>
    page.getByRole('button', { name: 'Buy a print' });
export const printPanel = (page: Page) =>
    page.locator('[data-test="print-panel"]');

/** "Add print to cart" for a size of a piece, by its whole name. */
export function addPrintButton(page: Page, title: string, label: string) {
    return page.getByRole('button', {
        name: `Add print (the ${label} print of ${title}) to cart`,
    });
}

/** Opens the print panel of the piece's page, unless it is open already. */
export async function openPrints(page: Page): Promise<void> {
    if ((await buyAPrint(page).getAttribute('aria-expanded')) !== 'true') {
        await buyAPrint(page).click();
    }

    await expect(buyAPrint(page)).toHaveAttribute('aria-expanded', 'true');
    await expect(printPanel(page)).toBeVisible();
}

/**
 * On the piece's page: opens the print panel, chooses the size, says how
 * many and presses "Add print to cart". The answer is the caller's to
 * check: it may be a refusal.
 */
export async function addPrint(
    page: Page,
    title: string,
    label: string,
    quantity: number | string = 1,
): Promise<void> {
    await openPrints(page);
    await printPanel(page).getByRole('radio', { name: label }).check();
    await printPanel(page).getByLabel('How many').fill(String(quantity));
    await addPrintButton(page, title, label).click();
}

/** Presses "Check out" in the cart and arrives at the test payment page. */
export async function checkOut(page: Page): Promise<void> {
    await pictures(page);
    await page.getByRole('button', { name: 'Check out' }).click();
    await page.waitForURL(/\/fake-gateway\/pay\//);
    await settle(page);
    await expect(
        page.getByRole('heading', {
            level: 1,
            name: 'TEST PAYMENT PAGE — no money moves',
        }),
    ).toBeVisible();
}

/** The order's page, once the shop has recorded the payment. */
export async function expectPaid(page: Page): Promise<void> {
    await page.waitForURL(/\/order\/[A-Za-z0-9]{64}$/);
    await expect(
        page.getByRole('heading', {
            level: 1,
            name: 'Thank you. Your order is paid.',
        }),
    ).toBeVisible({ timeout: 30_000 });
}

/**
 * The studio's answer to the action just pressed (useActionAnswer): one
 * answer on the page, with these words, wholly inside the window, holding
 * the keyboard focus, and, when `where` is given, inside that part of the
 * page: where she pressed, not at the top of a long page.
 */
export async function expectAnswerInView(
    page: Page,
    words: string | RegExp,
    where?: Locator,
): Promise<void> {
    const answer = page.locator('[data-test="action-answer"]');

    await expect(answer).toHaveCount(1);
    await expect(answer).toContainText(words, { timeout: 20_000 });
    await expect(answer).toBeFocused();
    await expect(answer).toBeInViewport({ ratio: 1 });

    if (where) {
        await expect(where.locator('[data-test="action-answer"]')).toHaveCount(
            1,
        );
    }
}

/** No part of the page is wider than the window. */
export async function expectNoSidewaysScroll(page: Page): Promise<void> {
    expect(
        await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        ),
    ).toBeLessThanOrEqual(0);
}

/**
 * watchForProblems() for a page that goes to the payment page and back.
 * Going from the site to the payment provider is a whole new page, which
 * Inertia asks for with the answer 409 and the address to go to
 * (Inertia::location). Those answers, at the four addresses that send a
 * buyer to or from the payment page, are the visit working, and are
 * expected. Everything else still counts.
 */
export function watchShop(page: Page): string[] {
    return watchForProblems(page, {
        // A buyer's way goes through whole new pages (the payment page
        // and back). A page left that way has whatever it was still
        // fetching cancelled, and two things were seen cancelled so when
        // the whole suite ran (work package 5): the small picture of
        // another piece under "more pieces", which the browser asks for
        // before it is scrolled to and pictures() therefore does not
        // wait for, and the animation code, which every page asks for
        // only after it is shown. Cancelled by a page load begun after
        // they were asked for, they are the page being left; cancelled
        // with no page load to explain it, they still count.
        leftBehind: ['font', 'image', 'script'],
        expected: [
            { status: 409, path: '/checkout' },
            { status: 409, path: /^\/fake-gateway\/pay\/[A-Za-z0-9_]+$/ },
            { status: 409, path: /^\/order\/[A-Za-z0-9]{64}\/pay$/ },
            // "Pay for this" on a quote's page (work package 7): the same
            // answer, at the fourth address that sends a buyer to payment.
            { status: 409, path: /^\/quote\/[A-Za-z0-9]{64}\/pay$/ },
        ],
    });
}
