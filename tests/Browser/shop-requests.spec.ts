import { expect } from '@playwright/test';
import type { Browser, Page, TestInfo } from '@playwright/test';
import { accessibilityFindings } from './a11y-support';
import { newSignedInContext, signedInAs, test } from './auth';
import { latestEmailTo, linkIn } from './mailpit';
import { whole } from './public-support';
import {
    animals,
    expectAnswerInView,
    expectNoSidewaysScroll,
    expectPaid,
    open,
    openShop,
    titleFor,
    watchShop,
} from './shop-support';
import {
    findCroppedArtwork,
    settle,
    themed,
    themes,
    watchForProblems,
} from './support';

/**
 * Requests and quotes (Phase 5, work package 7), with the shop on: a
 * visitor asks for a piece from a series Cornelia agrees first, or for a
 * commission; Cornelia reads it in the studio, writes a quote and sends
 * it; the visitor opens the invitation from her email and pays on the
 * test payment page; the order is linked to the request. And the ways a
 * quote ends without being paid: declined, withdrawn, replaced. No money
 * moves, every requester is made up, and the emails land in the test
 * instance's own mail catcher.
 */

// A request's page and a quote's page are known only by their address.
// So nothing here keeps a trace or a picture of a failure, a secret
// address is never opened with page.goto (the report names its address)
// and never waited for with toHaveURL (a failure prints it). The pictures
// this spec takes itself are of the page alone, which never shows its
// own address.
test.use({ trace: 'off', screenshot: 'off', video: 'off' });

test.beforeAll(async ({ request }) => {
    await openShop(request);
    // The Contact page, which a paid order's page links to. On already
    // in a whole run (public.setup.ts), where asking again changes
    // nothing; asked so that this file can be run alone.
    expect((await request.post('/e2e/fixtures/contact')).ok()).toBe(true);
});

const SHOTS = 'storage/app/browser/screenshots/requests';

type Visitor = Awaited<ReturnType<typeof visitor>>;

/** A visitor in a browser of her own, signed in to nothing. */
async function visitor(browser: Browser) {
    const context = await browser.newContext({
        storageState: { cookies: [], origins: [] },
    });
    const page = await context.newPage();

    return { context, page, problems: watchShop(page) };
}

/** A made-up requester of this test's own, so her emails can be found. */
function requester(testInfo: TestInfo, label: string) {
    const mark = `${testInfo.project.name}-${testInfo.repeatEachIndex}-${testInfo.retry}-${Math.random().toString(36).slice(2, 8)}`;

    return {
        name: `${label} ${mark}`,
        email: `requester-${mark}@example.test`,
    };
}

async function shot(page: Page, name: string, project: string): Promise<void> {
    await page.screenshot({
        path: `${SHOTS}/${name}-${project.replace('shop-', '')}.png`,
        fullPage: true,
    });
}

/** Nothing wider than the window, and every photograph whole. */
async function expectFits(page: Page): Promise<void> {
    await expectNoSidewaysScroll(page);
    const artwork = await findCroppedArtwork(page, 'main img');
    expect(artwork.found).toEqual([]);
}

const thanks = (page: Page) =>
    page.getByRole('heading', {
        name: 'Thank you. Your request has been sent.',
    });

/**
 * Presses "Send request" until the request is taken. As with the Contact
 * form, the server asks a form sent within a few seconds of its page
 * being made to be sent again; a test types faster than a person, and the
 * refusal keeps what was typed.
 */
async function sendRequest(page: Page): Promise<void> {
    const send = page.getByRole('button', { name: 'Send request' });

    await expect(async () => {
        if (await thanks(page).isVisible()) {
            return;
        }

        await expect(send).toBeEnabled();
        const answered = page.waitForResponse(
            (response) => response.request().method() === 'POST',
        );
        await send.click();
        await answered;
        await expect(thanks(page).or(send)).toBeVisible();

        if (!(await thanks(page).isVisible())) {
            await expect(page.locator('main form [role="alert"]')).toHaveText(
                /That was very quick/,
            );
        }

        await expect(thanks(page)).toBeVisible({ timeout: 250 });
    }).toPass({ timeout: 30_000 });
}

/** Who is asking, and the acknowledgement about shipping. */
async function fillWho(
    page: Page,
    who: { name: string; email: string },
): Promise<void> {
    await page.getByLabel('Your name').fill(who.name);
    await page.getByLabel('Your email address').fill(who.email);
    await page
        .getByLabel(
            'I understand that Cornelia sends within the United States only.',
        )
        .check();
}

/** The commission form, filled in and sent. */
async function askForACommission(
    page: Page,
    who: { name: string; email: string },
    message: string,
): Promise<void> {
    await open(page, '/commissions');
    await page.getByLabel('A painted stone').check();
    await page.getByLabel(/^What should it show/).fill('A heron');
    await page.getByLabel(/^About how big/).selectOption('small');
    await page.getByLabel(/^Your budget/).selectOption('100-250');
    await page.getByLabel('Tell Cornelia about it').fill(message);
    await fillWho(page, who);
    await sendRequest(page);
}

/** The studio's page for the request of the person named. */
async function openInStudio(page: Page, name: string): Promise<void> {
    // Newest first, so this test's own is on the first page however many
    // other tests have asked.
    await page.goto('/studio/requests?show=all');
    await settle(page);
    const row = page
        .getByRole('list', { name: 'Requests' })
        .getByRole('listitem')
        .filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await row.getByRole('link').first().click();
    await page.waitForURL(/\/studio\/requests\/\d+$/);
    await settle(page);
}

/**
 * Presses the button of a confirmation and waits for the server's answer
 * to it before anything is expected of the page: sending and withdrawing
 * a quote write an email and may close a payment page, which under a full
 * run takes longer than an expectation waits.
 */
async function confirm(page: Page, label: string, path: RegExp): Promise<void> {
    const answered = page.waitForResponse(
        (response) =>
            response.request().method() === 'POST' &&
            path.test(new URL(response.url()).pathname),
        { timeout: 60_000 },
    );
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: label })
        .click();
    const response = await answered;
    expect(response.status(), `the answer to "${label}"`).toBeLessThan(400);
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

/** Fills the quote's form and presses "Send to the buyer", then confirms. */
async function sendQuote(
    page: Page,
    quote: { title: string; description: string; price: string },
): Promise<void> {
    const form = page.locator('[data-test="quote-form"]');
    await form.getByRole('textbox', { name: /^Title/ }).fill(quote.title);
    await form
        .getByRole('textbox', { name: /^What you will make/ })
        .fill(quote.description);
    await form
        .getByRole('textbox', { name: /^Price, in dollars/ })
        .fill(quote.price);
    await form
        .getByRole('textbox', { name: /^Shipping, in dollars/ })
        .fill('12');
    await form.getByRole('button', { name: 'Send the quote…' }).click();
    await confirm(page, 'Send the quote', /\/quote\/send$/);
    await expect(page.locator('[data-test="request-answer"]')).toContainText(
        'The quote has been sent to',
        { timeout: 20_000 },
    );
    await settle(page);
}

/**
 * An order's page that waits for its payment asks the site about it by
 * itself, after 2, 3, 4, 6 and more seconds: a POST to its "check"
 * address, answered with the page again. Leaving for the payment page
 * while one of those is on its way cancels it, and watchShop() counts a
 * cancelled request, as it should. So a test that stays on that page for
 * a while and then leaves it watches the page's looks from before it
 * arrives, and leaves just after one has come back, when the next is
 * seconds away.
 */
function watchLooks(page: Page): { justBack: () => Promise<void> } {
    const own = /^\/order\/[A-Za-z0-9]{64}(\/check)?$/;
    const underWay = new Set<unknown>();
    let back = 0;
    let waiting: (() => void)[] = [];

    page.on('request', (request) => {
        if (
            request.resourceType() !== 'document' &&
            own.test(new URL(request.url()).pathname)
        ) {
            underWay.add(request);
        }
    });

    // The question, then the page it is answered with: a look is back
    // when neither is under way any more.
    const ended = (request: unknown) => {
        if (underWay.delete(request) && underWay.size === 0) {
            back += 1;
            const told = waiting;
            waiting = [];
            told.forEach((tell) => tell());
        }
    };
    page.on('requestfinished', ended);
    page.on('requestfailed', ended);

    return {
        /**
         * Comes back the moment the page's next look has, and not before
         * its second: after that one the page waits four seconds or more.
         */
        justBack: async () => {
            do {
                await new Promise<void>((resolve) => waiting.push(resolve));
            } while (back < 2);
        },
    };
}

const SECRET = /^\/(request|quote)\/[A-Za-z0-9]{64}$/;

/** Waits until the page is at a request's or a quote's own address. */
async function atSecret(page: Page, kind: 'request' | 'quote'): Promise<void> {
    await expect
        .poll(
            () => {
                const path = new URL(page.url()).pathname;

                return SECRET.test(path) && path.startsWith(`/${kind}/`);
            },
            { message: `the page should be a ${kind}'s own`, timeout: 30_000 },
        )
        .toBe(true);
}

/**
 * Opens a request's or a quote's page by its address. Not with page.goto:
 * the report names every page.goto with its address, and this address is
 * the secret (auth.ts, openSecretLink()).
 */
async function openSecret(page: Page, path: string): Promise<void> {
    await page.goto('/cart');
    await settle(page);
    await page.evaluate((target) => {
        setTimeout(() => window.location.assign(target), 0);
    }, path);
    await atSecret(page, path.startsWith('/quote/') ? 'quote' : 'request');
    await page.waitForLoadState('load');
    await settle(page);
    await whole(page);
}

/** The path of the quote's page, from the newest invitation sent to her. */
async function quoteLink(email: string, title: string): Promise<string> {
    const text = await latestEmailTo(email, /^Your quote from/, {
        containing: title,
    });

    return linkIn(text, '/quote/');
}

test.describe('as the artist', () => {
    test.use({ storageState: signedInAs('administrator') });

    test('a request for a piece from a series is quoted, paid from the invitation, and becomes an order linked to it', async ({
        page,
        browser,
        request,
    }, testInfo) => {
        test.setTimeout(240_000);
        const project = testInfo.project.name;
        const problems = watchForProblems(page);
        const title = titleFor(testInfo, 'Request Animals');
        const series = await animals(request, title, { direct: false });
        const who = requester(testInfo, 'Sam Asker');
        const asker = await visitor(browser);

        try {
            // The series' page leads to its request form, with the style kept.
            await open(asker.page, `/made-to-order/${series.slug}?style=sheep`);
            await asker.page
                .locator('[data-test="series-by-request"]')
                .getByRole('link', { name: 'Ask for one' })
                .click();
            await expect(asker.page).toHaveURL(
                new RegExp(
                    `/made-to-order/${series.slug}/request\\?style=sheep$`,
                ),
            );
            await settle(asker.page);
            await whole(asker.page);
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: `Ask for a piece from ${title}`,
                }),
            ).toBeVisible();
            await expect(asker.page.getByLabel('Which style')).toHaveValue(
                'sheep',
            );
            await expect(asker.page.locator('main')).toContainText(
                'Photographs cannot be sent through this form.',
            );
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'series-request-form', project);

            // Sent empty: each field that needs something says so, and the
            // first is focused. Nothing is lost.
            await asker.page.getByLabel('How many').fill('9');
            await asker.page
                .getByRole('button', { name: 'Send request' })
                .click();
            await expect(asker.page.locator('main form')).toContainText(
                'please ask for between 1 and 5',
            );
            await expect(asker.page.locator('main form')).toContainText(
                'Please tell us your name.',
            );
            await expect(asker.page.getByLabel('How many')).toBeFocused();
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'series-request-refused', project);

            await asker.page.getByLabel('How many').fill('2');
            await asker.page
                .getByRole('textbox', { name: /\(optional\)$/ })
                .fill('With black faces, please.');
            await fillWho(asker.page, who);
            await sendRequest(asker.page);
            await expect(
                asker.page.locator('[data-test="request-thanks"]'),
            ).toContainText('Nothing is paid, and nothing is owed');
            await expect(
                asker.page.locator('[data-test="request-thanks"]'),
            ).toContainText('send them by email');
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'series-request-thanks', project);

            // Her own page for the request.
            await asker.page
                .getByRole('link', { name: 'See where your request stands' })
                .click();
            await atSecret(asker.page, 'request');
            await settle(asker.page);
            await whole(asker.page);
            const requestUrl = asker.page.url();
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: 'Cornelia has your request',
                }),
            ).toBeVisible();
            await expect(asker.page.locator('main')).toContainText(title);
            await expect(asker.page.locator('main')).toContainText(
                'With black faces, please.',
            );
            await expect(asker.page.locator('main')).not.toContainText('$');
            await expect(
                asker.page.locator('meta[name="robots"]'),
            ).toHaveAttribute('content', /noindex/);
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'request-page-received', project);

            // The acknowledgement arrived, and repeats nothing she typed.
            const received = await latestEmailTo(
                who.email,
                /^Your request has reached/,
            );
            expect(received).toContain(title);
            expect(received).not.toContain('black faces');
            expect(
                linkIn(received, '/request/') === new URL(requestUrl).pathname,
                'the email leads to the same page',
            ).toBe(true);

            // In the studio: listed as new, waiting for her.
            await page.goto('/studio/requests');
            await settle(page);
            await expect(
                page.getByRole('heading', { level: 1, name: 'Requests' }),
            ).toBeVisible();
            await expect(
                page.locator('[data-test="requests-to-do"]'),
            ).toContainText(/waiting for you/);
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);
            await shot(page, 'studio-requests-list', project);

            await openInStudio(page, who.name);
            await expect(
                page.locator('[data-slot="request-status"]'),
            ).toHaveText('New');
            await expect(
                page.locator('[data-test="request-message"]'),
            ).toHaveText('With black faces, please.');
            await expect(page.locator('main')).toContainText(who.email);
            await expect(
                page.getByRole('link', { name: 'Reply by email' }),
            ).toHaveAttribute('href', /^mailto:/);
            // The quote's form starts from what was asked: two at the
            // series' price for a sheep, and the shop's shipping.
            const form = page.locator('[data-test="quote-form"]');
            await expect(
                form.getByRole('textbox', { name: /^Price, in dollars/ }),
            ).toHaveValue('190');
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);
            await shot(page, 'studio-request-new', project);

            // A private note.
            await page
                .getByRole('textbox', { name: /^A note about this request/ })
                .fill('Asked for a photo of her sheep.');
            await page.getByRole('button', { name: 'Save the note' }).click();
            await expect(
                page.locator('[data-test="request-answer"]'),
            ).toHaveText('The note is saved.');

            // Saved first, without sending: the buyer is sent nothing.
            await form
                .getByRole('textbox', { name: /^Title/ })
                .fill(`Two sheep for ${who.name}`);
            await form
                .getByRole('button', { name: 'Save without sending' })
                .click();
            await expect(
                page.locator('[data-test="request-answer"]'),
            ).toContainText(
                'Nothing has been sent to the person who asked yet.',
            );
            await expect(
                page.locator('[data-slot="request-status"]'),
            ).toHaveText('Quote not sent yet');

            const quoteTitle = `Two felted sheep ${who.name}`;
            await sendQuote(page, {
                title: quoteTitle,
                description:
                    'Two felted sheep with black faces, each about four inches tall.',
                price: '180',
            });
            await expect(
                page.locator('[data-slot="request-status"]'),
            ).toHaveText('Quote sent, not paid yet');
            await expect(
                page.locator('[data-test="sent-quote-total"]'),
            ).toContainText('$192.00');
            await expect(
                page.locator('[data-test="sent-quote"]'),
            ).toContainText('The person who asked has not opened it yet.');
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);
            await shot(page, 'studio-request-quoted', project);

            // Her request's page says a quote is on its way, without its price.
            await openSecret(asker.page, new URL(requestUrl).pathname);
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: 'Cornelia has sent you a quote',
                }),
            ).toBeVisible();
            await expect(asker.page.locator('main')).not.toContainText('$');

            // The invitation, from her email.
            await openSecret(
                asker.page,
                await quoteLink(who.email, quoteTitle),
            );
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: 'Your quote from Cornelia',
                }),
            ).toBeVisible();
            const terms = asker.page.locator('[data-test="quote-terms"]');
            await expect(terms).toContainText(quoteTitle);
            await expect(terms).toContainText('Made to order, Sheep');
            await expect(terms).toContainText(
                'Two felted sheep with black faces',
            );
            await expect(
                asker.page.locator('[data-test="quote-total"]'),
            ).toHaveText('$192.00');
            await expect(
                asker.page.locator('meta[name="robots"]'),
            ).toHaveAttribute('content', /noindex/);
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'quote-open', project);

            // Paid on the test payment page: exactly the quote's total.
            await asker.page
                .getByRole('button', { name: 'Pay for this' })
                .click();
            await asker.page.waitForURL(/\/fake-gateway\/pay\//);
            await settle(asker.page);
            await expect(
                asker.page.locator('[data-test="fake-total"]'),
            ).toHaveText('$192.00');

            // She leaves without paying, and arrives at the order's page.
            // It began from a quote, not a cart: it speaks of the quote
            // and how to get back to it, and offers no cart (design
            // audit AU-29).
            const looks = watchLooks(asker.page);
            await asker.page
                .getByRole('button', { name: 'Leave without paying' })
                .click();
            await asker.page.waitForURL(/\/order\/[A-Za-z0-9]{64}$/);
            await settle(asker.page);
            await whole(asker.page);
            await expect(asker.page.locator('main article')).toHaveAttribute(
                'data-state',
                'confirming',
            );
            await expect(
                asker.page.locator('[data-test="order-quote"]'),
            ).toHaveText(
                /^Your quote from Cornelia stays open until [A-Z][a-z]+ \d{1,2}, \d{4}\. The link in her email takes you back to your quote\.$/,
            );
            await expect(
                asker.page.getByRole('link', { name: 'Back to your cart' }),
            ).toHaveCount(0);
            await expect(asker.page.locator('main')).not.toContainText(
                'your cart',
            );
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'order-from-quote-waiting', project);
            // On to the payment page between two of the page's own looks,
            // so that none is cut off on its way (watchLooks()).
            const toPayment = asker.page.getByRole('button', {
                name: 'Go to the payment page',
            });
            await expect(toPayment).toBeEnabled();
            await looks.justBack();
            await toPayment.click();
            await asker.page.waitForURL(/\/fake-gateway\/pay\//);
            await settle(asker.page);

            await asker.page
                .getByRole('button', { name: 'Pay $192.00 (test)' })
                .click();
            await expectPaid(asker.page);
            await settle(asker.page);
            const line = asker.page.locator('[data-test="order-line"]');
            await expect(line).toContainText(quoteTitle);
            await expect(line).toContainText('Made for you, then sent.');
            await expect(
                asker.page.locator('[data-test="order-line-agreed"]'),
            ).toContainText('Two felted sheep with black faces');
            await expect(
                asker.page.locator('[data-test="order-total"]'),
            ).toHaveText('$192.00');
            // Paid: the country by its name, and the one link for when
            // something is not right.
            await expect(
                asker.page.locator('[data-test="order-help"]'),
            ).toHaveText('Something not right? Write to Cornelia.');
            await expect(asker.page.locator('main')).toContainText(
                'United States',
            );
            await expect(
                asker.page.locator('[data-test="order-quote"]'),
            ).toHaveCount(0);
            const paidPage = await asker.page
                .locator('main article')
                .innerText();
            const number = /Order (\d{4}-\d{4})/.exec(paidPage)?.[1] as string;
            expect(number).toBeTruthy();
            const buyer = /Email address given: (\S+@\S+)/.exec(
                paidPage,
            )?.[1] as string;
            expect(buyer).toBeTruthy();

            // That a confirmation was emailed is said once the site has
            // recorded sending it, which the queue does a moment after
            // the payment: so when she looks at the page again. The
            // email itself is waited for first (it is recorded before it
            // leaves, and its subject has the order's number), and then
            // the page is loaded again, once.
            await latestEmailTo(
                buyer,
                new RegExp(`^Your order ${number} from `),
            );
            await asker.page.reload();
            await settle(asker.page);
            await whole(asker.page);
            await expect(
                asker.page.locator('[data-test="order-confirmation-sent"]'),
            ).toHaveText(
                'A confirmation was emailed to that address. If you cannot find it, look in your spam folder.',
            );
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'order-from-quote', project);

            // The studio sees that it was paid, and the order leads back.
            await page.reload();
            await settle(page);
            await expect(
                page.locator('[data-slot="request-status"]'),
            ).toHaveText('Paid');
            await expect(
                page.locator('[data-test="request-history"]'),
            ).toContainText(`The quote was paid: order ${number}.`);
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);
            await shot(page, 'studio-request-paid', project);

            await page.locator('[data-test="quote-order"]').click();
            await page.waitForURL(/\/studio\/orders\/\d+$/);
            await settle(page);
            await expect(
                page.getByRole('heading', {
                    level: 1,
                    name: `Order ${number}`,
                }),
            ).toBeVisible();
            await expect(page.locator('[data-slot="order-status"]')).toHaveText(
                'To send',
            );
            await expect(
                page.locator('[data-test="order-line"]').first(),
            ).toContainText('To make, then send');
            await expect(
                page.locator('[data-test="order-line-agreed"]'),
            ).toContainText('Two felted sheep with black faces');
            const back = page.locator('[data-test="order-request"]');
            await expect(back).toContainText(title);
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);
            await shot(page, 'studio-order-from-quote', project);
            await back.click();
            await page.waitForURL(/\/studio\/requests\/\d+$/);

            // The paid quote's page, opened again, leads to the order and offers no second payment.
            await openSecret(
                asker.page,
                await quoteLink(who.email, quoteTitle),
            );
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: 'This quote has been paid',
                }),
            ).toBeVisible();
            await expect(
                asker.page.getByRole('button', { name: 'Pay for this' }),
            ).toHaveCount(0);

            expect(asker.problems).toEqual([]);
            expect(problems).toEqual([]);
        } finally {
            await asker.context.close();
        }
    });

    test('a commission request is declined with a message, which the requester is emailed and sees on her page', async ({
        page,
        browser,
    }, testInfo) => {
        test.setTimeout(180_000);
        const project = testInfo.project.name;
        const problems = watchForProblems(page);
        const who = requester(testInfo, 'Rita Asker');
        const asker = await visitor(browser);

        try {
            // "Commissions" is in the menu while requests are taken.
            await open(asker.page, '/commissions');
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: 'Commissions',
                }),
            ).toBeVisible();
            await expect(asker.page.locator('main')).toContainText(
                'Photographs cannot be sent through this form.',
            );
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'commission-form', project);

            // Sent with nothing chosen: the form says what it needs.
            await asker.page
                .getByRole('button', { name: 'Send request' })
                .click();
            await expect(asker.page.locator('main form')).toContainText(
                'Please choose what kind of piece you have in mind.',
            );
            await expect(asker.page.locator('main form')).toContainText(
                'Please tell Cornelia what you have in mind.',
            );
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'commission-form-refused', project);

            await askForACommission(
                asker.page,
                who,
                'A heron on a flat river stone, for my mother.',
            );
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'commission-thanks', project);
            await asker.page
                .getByRole('link', { name: 'See where your request stands' })
                .click();
            await atSecret(asker.page, 'request');
            const requestPath = new URL(asker.page.url()).pathname;

            await openInStudio(page, who.name);
            await expect(page.locator('main')).toContainText('A painted stone');
            await expect(page.locator('main')).toContainText('$100 to $250');
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);
            await shot(page, 'studio-commission-new', project);

            await page
                .getByRole('textbox', {
                    name: /^A message to the person who asked/,
                })
                .fill('I am sorry: my year is full.');
            await page
                .getByRole('button', { name: 'Decline this request…' })
                .click();
            await page
                .getByRole('alertdialog')
                .getByRole('button', { name: 'Decline and email them' })
                .click();
            await expect(
                page.locator('[data-test="request-answer"]'),
            ).toContainText(
                'The request is declined, and the person who asked has been emailed with your message.',
            );
            await expect(
                page.locator('[data-slot="request-status"]'),
            ).toHaveText('Declined');
            await expect(page.locator('[data-test="quote-form"]')).toHaveCount(
                0,
            );
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);
            await shot(page, 'studio-commission-declined', project);

            const declined = await latestEmailTo(
                who.email,
                /^About your request to/,
            );
            expect(declined).toContain('I am sorry: my year is full.');

            await openSecret(asker.page, requestPath);
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: 'Cornelia could not take this request',
                }),
            ).toBeVisible();
            await expect(
                asker.page.locator('[data-test="request-decline-note"]'),
            ).toHaveText('I am sorry: my year is full.');
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'request-page-declined', project);

            expect(asker.problems).toEqual([]);
            expect(problems).toEqual([]);
        } finally {
            await asker.context.close();
        }
    });

    test('the quote’s total shows while she writes it and is read back before it is sent, and each answer shows where she pressed', async ({
        page,
        browser,
    }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'shop-desktop',
            'at a laptop screen: what is asserted is where things are on it',
        );
        test.setTimeout(180_000);
        // A short laptop screen: a request's page is several screens long.
        await page.setViewportSize({ width: 1366, height: 768 });
        const problems = watchForProblems(page);
        const who = requester(testInfo, 'Tess Asker');
        const asker = await visitor(browser);

        try {
            await askForACommission(
                asker.page,
                who,
                'A heron on a flat river stone.',
            );
            expect(asker.problems).toEqual([]);
        } finally {
            await asker.context.close();
        }

        await openInStudio(page, who.name);
        const form = page.locator('[data-test="quote-form"]');
        const price = form.getByRole('textbox', { name: /^Price, in dollars/ });
        const total = form.locator('[data-test="quote-total"]');
        const quoteTitle = `Heron stone for ${who.name}`;

        await form.getByRole('textbox', { name: /^Title/ }).fill(quoteTitle);
        await form
            .getByRole('textbox', { name: /^What you will make/ })
            .fill('A heron painted on a flat river stone, about five inches.');
        await form
            .getByRole('textbox', { name: /^Shipping, in dollars/ })
            .fill('12.5');

        // The total follows what she types, read as the server reads it.
        await price.fill('1,500');
        await expect(total).toHaveText(
            'Total to pay: $1,512.50, before any tax the payment page adds.',
        );
        await total.scrollIntoViewIfNeeded();
        await page.screenshot({
            path: `${SHOTS}/studio-quote-total-laptop.png`,
        });
        // A decimal comma is not guessed at: no total, here or below.
        await price.fill('12,50');
        await expect(total).toHaveText(
            'The total to pay shows here once the price and the shipping are both amounts.',
        );
        await expectNoSidewaysScroll(page);
        expect(await accessibilityFindings(page)).toEqual([]);

        const send = form.getByRole('button', { name: 'Send the quote…' });
        const question = page.getByRole('alertdialog');
        await send.click();
        await expect(
            question.locator('[data-test="quote-read-back"]'),
        ).toContainText(
            'The price or the shipping is not an amount yet, so there is no total to read back.',
        );
        // The question waits for the server's answer and leaves after it:
        // while it leaves it still holds the focus, and gives it to "Send
        // to the buyer…" once it has gone. The field at fault has to have
        // the focus after that, not before.
        await confirm(page, 'Send the quote', /\/quote\/send$/);

        // Refused: the field at fault has the focus and is on the screen,
        // with the reason above it. Nothing was sent.
        await expect(form).toContainText(
            'Use a point before the cents, such as 12.50.',
        );
        await expect(question).toHaveCount(0);
        await expect(price).toBeFocused();
        await expect(price).toBeInViewport({ ratio: 1 });
        await expect(form).toContainText(
            'Use a point before the cents, such as 12.50.',
        );
        await expect(page.locator('[data-test="sent-quote"]')).toHaveCount(0);

        // Put right: the question reads the piece and the amounts back.
        await price.fill('1,500');
        await send.click();
        const readBack = question.locator('[data-test="quote-read-back"]');
        await expect(readBack).toContainText(`“${quoteTitle}”`);
        await expect(readBack).toContainText(
            '$1,500.00 + $12.50 shipping = $1,512.50, before any tax the payment page adds.',
        );
        await expect(question).toContainText(`It is emailed to ${who.email}`);
        expect(await accessibilityFindings(page)).toEqual([]);
        await page.screenshot({
            path: `${SHOTS}/studio-quote-read-back-laptop.png`,
        });
        // While the server is asked, the question stays and says so.
        await confirmWhileItWaits(page, 'Send the quote', /\/quote\/send$/);

        // The answer is in the quote's own part of the page, in view,
        // and what was sent is what was read back.
        const quote = page.getByRole('region', { name: 'The quote' });
        await expectAnswerInView(page, 'The quote has been sent to', quote);
        await expect(
            quote.locator('[data-test="sent-quote-total"]'),
        ).toHaveText(
            '$1,500.00 + $12.50 shipping = $1,512.50, before any tax the payment page adds.',
        );
        await page.screenshot({
            path: `${SHOTS}/studio-quote-answer-in-place-laptop.png`,
        });

        // The private note, at the foot of the page.
        const own = page.getByRole('region', { name: 'Your own note' });
        await own
            .getByRole('textbox', { name: /^A note about this request/ })
            .fill('Wants it by June.');
        await own.getByRole('button', { name: 'Save the note' }).click();
        await expectAnswerInView(page, 'The note is saved.', own);

        // Withdrawing, from the sent quote's own box.
        await quote
            .getByRole('button', { name: 'Withdraw this quote…' })
            .click();
        await confirm(page, 'Withdraw the quote', /\/quote\/withdraw$/);
        await expectAnswerInView(page, /withdrawn/, quote);

        // Closing, from "Decline or close".
        const ending = page.getByRole('region', { name: 'Decline or close' });
        await ending
            .getByRole('button', { name: 'Close without telling them' })
            .click();
        await expectAnswerInView(page, /closed/i, ending);
        await expectNoSidewaysScroll(page);
        expect(await accessibilityFindings(page)).toEqual([]);

        expect(problems).toEqual([]);
    });

    test('an unsent quote is discarded only once she has said so: keeping it changes nothing', async ({
        page,
        browser,
    }, testInfo) => {
        test.setTimeout(180_000);
        const problems = watchForProblems(page);
        const who = requester(testInfo, 'Dora Asker');
        const asker = await visitor(browser);

        try {
            await askForACommission(
                asker.page,
                who,
                'A wren on a round grey stone.',
            );
            expect(asker.problems).toEqual([]);
        } finally {
            await asker.context.close();
        }

        await openInStudio(page, who.name);
        const form = page.locator('[data-test="quote-form"]');
        const title = form.getByRole('textbox', { name: /^Title/ });
        const status = page.locator('[data-slot="request-status"]');
        const quoteTitle = `Wren stone for ${who.name}`;

        await title.fill(quoteTitle);
        await form
            .getByRole('textbox', { name: /^What you will make/ })
            .fill('A wren painted on a round grey stone.');
        await form
            .getByRole('textbox', { name: /^Price, in dollars/ })
            .fill('1,500');
        await form
            .getByRole('textbox', { name: /^Shipping, in dollars/ })
            .fill('12.5');
        await form
            .getByRole('button', { name: 'Save without sending' })
            .click();
        await expect(
            page.locator('[data-test="request-answer"]'),
        ).toContainText('Nothing has been sent to the person who asked yet.');
        await expect(status).toHaveText('Quote not sent yet');

        // Asked first, in words that name what would be lost.
        const discard = form.getByRole('button', {
            name: 'Discard this draft…',
        });
        const question = page.getByRole('alertdialog');
        await discard.click();
        await expect(question).toContainText('Discard this unsent quote?');
        const lost = question.locator('[data-test="quote-to-discard"]');
        await expect(lost).toContainText(`“${quoteTitle}”`);
        await expect(lost).toContainText(
            '$1,500.00 + $12.50 shipping = $1,512.50',
        );
        await expect(question).toContainText(
            'its price, its shipping and everything you wrote for it',
        );
        await expect(question).toContainText('This cannot be undone');
        expect(await accessibilityFindings(page)).toEqual([]);
        await shot(
            page,
            'studio-quote-discard-question',
            testInfo.project.name,
        );

        // "Keep the draft": nothing is asked of the server, and the draft
        // is still there after the page is read again.
        await question.getByRole('button', { name: 'Keep the draft' }).click();
        await expect(question).toHaveCount(0);
        await expect(discard).toBeFocused();
        await expect(title).toHaveValue(quoteTitle);
        await page.reload();
        await settle(page);
        await expect(title).toHaveValue(quoteTitle);
        await expect(status).toHaveText('Quote not sent yet');

        // "Discard the draft": the question waits for the server, then
        // the answer is in the quote's own part of the page.
        await discard.click();
        await confirmWhileItWaits(
            page,
            'Discard the draft',
            /\/quote$/,
            'Keep the draft',
        );
        await expectAnswerInView(
            page,
            'The unsent quote is discarded. Nothing was sent to the person who asked.',
            page.getByRole('region', { name: 'The quote' }),
        );
        await expect(discard).toHaveCount(0);
        await expect(title).not.toHaveValue(quoteTitle);
        await expect(status).not.toHaveText('Quote not sent yet');
        await expectNoSidewaysScroll(page);

        expect(problems).toEqual([]);
    });

    test('a quote that is replaced or withdrawn can no longer be paid, and its page says only that', async ({
        page,
        browser,
    }, testInfo) => {
        test.setTimeout(240_000);
        const project = testInfo.project.name;
        const problems = watchForProblems(page);
        const who = requester(testInfo, 'Wanda Asker');
        const asker = await visitor(browser);

        try {
            await askForACommission(
                asker.page,
                who,
                'A fox asleep, on a stone for the garden.',
            );

            await openInStudio(page, who.name);
            const first = `A fox asleep ${who.name}`;
            await sendQuote(page, {
                title: first,
                description: 'A sleeping fox on a river stone.',
                price: '150',
            });
            const firstLink = await quoteLink(who.email, first);

            // She opens it, and starts paying.
            await openSecret(asker.page, firstLink);
            await expect(
                asker.page.locator('[data-test="quote-total"]'),
            ).toHaveText('$162.00');
            await asker.page
                .getByRole('button', { name: 'Pay for this' })
                .click();
            await asker.page.waitForURL(/\/fake-gateway\/pay\//);
            await settle(asker.page);
            const paymentPage = asker.page.url();

            // Meanwhile Cornelia replaces it with a different offer.
            await page.reload();
            await settle(page);
            await expect(
                page.locator('[data-test="sent-quote"]'),
            ).toContainText('They have started paying and have not finished.');
            await page
                .getByRole('button', {
                    name: 'Write a new quote to replace it',
                })
                .click();
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);
            await shot(page, 'studio-request-replacing', project);
            const second = `A fox and a cub ${who.name}`;
            await sendQuote(page, {
                title: second,
                description: 'A sleeping fox with her cub, on a larger stone.',
                price: '210',
            });
            await expect(
                page.locator('[data-test="request-answer"]'),
            ).toContainText('replaces the earlier quote');
            await expect(page.locator('main')).toContainText(
                'Replaced by a newer quote',
            );

            // The payment page she had open was closed: nothing can be paid there.
            await asker.page.goto(paymentPage);
            await settle(asker.page);
            await expect(
                asker.page.locator('[data-test="fake-closed"]'),
            ).toBeVisible();
            await expect(
                asker.page.getByRole('button', { name: /^Pay \$/ }),
            ).toHaveCount(0);

            // The old link says only that it is no longer open.
            await openSecret(asker.page, firstLink);
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: 'This quote is no longer open',
                }),
            ).toBeVisible();
            await expect(
                asker.page.locator('[data-test="quote-terms"]'),
            ).toHaveCount(0);
            await expect(asker.page.locator('main')).not.toContainText('$');
            await expect(
                asker.page.getByRole('button', { name: 'Pay for this' }),
            ).toHaveCount(0);
            await expectFits(asker.page);
            expect(await accessibilityFindings(asker.page)).toEqual([]);
            await shot(asker.page, 'quote-closed', project);

            // The new one's email says it replaces, and its page can be paid.
            const invitation = await latestEmailTo(
                who.email,
                /^Your quote from/,
                { containing: second },
            );
            expect(invitation).toContain(
                'This quote replaces the one sent to you before.',
            );
            const secondLink = linkIn(invitation, '/quote/');
            expect(secondLink === firstLink, 'a link of its own').toBe(false);
            await openSecret(asker.page, secondLink);
            await expect(
                asker.page.locator('[data-test="quote-total"]'),
            ).toHaveText('$222.00');
            await expect(
                asker.page.getByRole('button', { name: 'Pay for this' }),
            ).toBeVisible();

            // Then she withdraws that one too.
            await page
                .getByRole('button', { name: 'Withdraw this quote…' })
                .click();
            await confirm(page, 'Withdraw the quote', /\/quote\/withdraw$/);
            await expect(
                page.locator('[data-test="request-answer"]'),
            ).toContainText(
                'The quote is withdrawn and can no longer be paid.',
                { timeout: 20_000 },
            );
            await expect(
                page.locator('[data-slot="request-status"]'),
            ).toHaveText('Quote withdrawn');
            await expectNoSidewaysScroll(page);
            expect(await accessibilityFindings(page)).toEqual([]);
            await shot(page, 'studio-request-withdrawn', project);

            const withdrawn = await latestEmailTo(
                who.email,
                /has been withdrawn$/,
            );
            expect(withdrawn).not.toContain('$');

            // The page she still has open: pressing "Pay for this" now
            // makes no order and says the quote is no longer open.
            await asker.page
                .getByRole('button', { name: 'Pay for this' })
                .click();
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: 'This quote is no longer open',
                }),
            ).toBeVisible();
            await atSecret(asker.page, 'quote');

            expect(asker.problems).toEqual([]);
            expect(problems).toEqual([]);
        } finally {
            await asker.context.close();
        }
    });
});

for (const theme of themes) {
    test(`the request pages in ${theme}: both forms, a request's page and a quote in each state`, async ({
        browser,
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
        test.setTimeout(240_000);
        const project = testInfo.project.name;
        const who = requester(testInfo, 'Thea Asker');
        const series = await animals(
            request,
            titleFor(testInfo, 'Themed Animals'),
            { direct: false },
        );
        const asker = await visitor(browser);
        // A session of its own: one shared with the other tests would
        // have its answers ("The quote has been sent…") shown to them.
        const studio = await newSignedInContext(browser, 'administrator');
        const desk = await studio.newPage();

        const check = async (page: Page, name: string): Promise<void> => {
            await settle(page);
            await whole(page);
            await expect(page.locator('html')).toHaveAttribute(
                'data-theme',
                theme,
            );
            await expectFits(page);
            expect(await accessibilityFindings(page)).toEqual([]);
            await shot(page, `${name}-${theme}`, project);
        };

        try {
            // The page at rest, not a moment of an entrance.
            await asker.page.emulateMedia({ reducedMotion: 'reduce' });

            await asker.page.goto(
                themed(`/made-to-order/${series.slug}/request`, theme),
            );
            await check(asker.page, 'themed-series-request');

            await asker.page.goto(themed('/commissions', theme));
            await check(asker.page, 'themed-commissions');

            // A request of her own, to have its page and a quote.
            await asker.page.getByLabel('A painted object').check();
            await asker.page
                .getByLabel('Tell Cornelia about it')
                .fill('A wren on a wooden spoon.');
            await fillWho(asker.page, who);
            await sendRequest(asker.page);
            await check(asker.page, 'themed-thanks');
            const requestPath = new URL(
                (await asker.page
                    .getByRole('link', {
                        name: 'See where your request stands',
                    })
                    .getAttribute('href')) as string,
                asker.page.url(),
            ).pathname;

            await openSecret(asker.page, themed(requestPath, theme));
            await check(asker.page, 'themed-request');

            await openInStudio(desk, who.name);
            const quoteTitle = `A wren on a spoon ${who.name}`;
            await sendQuote(desk, {
                title: quoteTitle,
                description: 'A wren painted on the bowl of a wooden spoon.',
                price: '90',
            });
            const link = await quoteLink(who.email, quoteTitle);

            await openSecret(asker.page, themed(link, theme));
            await check(asker.page, 'themed-quote-open');

            // A payment started and not finished.
            await asker.page
                .getByRole('button', { name: 'Pay for this' })
                .click();
            await asker.page.waitForURL(/\/fake-gateway\/pay\//);
            await settle(asker.page);
            await openSecret(asker.page, themed(link, theme));
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: 'You started paying for this quote',
                }),
            ).toBeVisible();
            await check(asker.page, 'themed-quote-paying');

            // Withdrawn in the studio: no longer open.
            await desk
                .getByRole('button', { name: 'Withdraw this quote…' })
                .click();
            await confirm(desk, 'Withdraw the quote', /\/quote\/withdraw$/);
            await expect(
                desk.locator('[data-test="request-answer"]'),
            ).toContainText('The quote is withdrawn', { timeout: 20_000 });
            await openSecret(asker.page, themed(link, theme));
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: 'This quote is no longer open',
                }),
            ).toBeVisible();
            await check(asker.page, 'themed-quote-closed');

            await openSecret(asker.page, themed(requestPath, theme));
            await expect(
                asker.page.getByRole('heading', {
                    level: 1,
                    name: 'Cornelia is looking at your request again',
                }),
            ).toBeVisible();
            await check(asker.page, 'themed-request-reviewing');

            expect(asker.problems).toEqual([]);
        } finally {
            await asker.context.close();
            await studio.close();
        }
    });
}

test('moving between the request pages leaves one whole page each time, with or without motion', async ({
    browser,
    request,
}, testInfo) => {
    test.setTimeout(120_000);
    const series = await animals(
        request,
        titleFor(testInfo, 'Moving Animals'),
        {
            direct: false,
        },
    );

    for (const reducedMotion of ['no-preference', 'reduce'] as const) {
        const asker: Visitor = await visitor(browser);

        try {
            await asker.page.emulateMedia({ reducedMotion });
            await open(asker.page, `/made-to-order/${series.slug}`);

            await asker.page
                .locator('[data-test="series-by-request"]')
                .getByRole('link', { name: 'Ask for one' })
                .click();
            await expect(asker.page).toHaveURL(/\/request$/);
            expect((await whole(asker.page)).frames[0].identity).toBe(
                'site/series-request',
            );

            // The menu's "Commissions" on a wide window; its address otherwise.
            if (testInfo.project.name === 'shop-desktop') {
                await asker.page
                    .getByRole('navigation', { name: 'Main' })
                    .getByRole('link', { name: 'Commissions' })
                    .click();
            } else {
                await asker.page.goto('/commissions');
            }
            await expect(asker.page).toHaveURL(/\/commissions$/);
            expect((await whole(asker.page)).frames[0].identity).toBe(
                'site/commissions',
            );
            // In use at once: the form can be typed in.
            await asker.page
                .getByLabel('Tell Cornelia about it')
                .fill('Typed straight away.');
            await expect(
                asker.page.getByLabel('Tell Cornelia about it'),
            ).toHaveValue('Typed straight away.');

            await asker.page.goBack();
            await expect(asker.page).toHaveURL(/\/request$/);
            expect((await whole(asker.page)).frames[0].identity).toBe(
                'site/series-request',
            );
            await expect(
                asker.page.getByRole('button', { name: 'Send request' }),
            ).toBeEnabled();
            await expectNoSidewaysScroll(asker.page);

            expect(asker.problems).toEqual([]);
        } finally {
            await asker.context.close();
        }
    }
});
