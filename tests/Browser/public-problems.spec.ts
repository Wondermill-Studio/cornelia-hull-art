import { expect, test } from '@playwright/test';
import type { Page, Route } from '@playwright/test';
import { fields, sendUntilTaken, thanks, visitor } from './contact-support';
import { settle } from './support';

/**
 * What a visitor is shown when something fails (D-163; the design audit's
 * AU-02), each failure forced here as the auditors forced it: a page that
 * cannot be opened, a form that cannot be sent, a session that ended, a
 * page whose script cannot be fetched, and a page that fails while being
 * drawn. A batch of the gallery that does not come is in
 * public-gallery.spec.ts; a look that cannot be loaded, in
 * public-theme-picker.spec.ts; the studio's side, in problems.spec.ts.
 *
 * Common to all: the page she is on stays, with what she typed; the
 * site's header and footer stay; the words are the site's own, never the
 * framework's window; and nothing is sent again unless she asks.
 */

const notice = (page: Page) => page.locator('[data-test="visit-problem"]');

/** The framework's own window over the page, which nobody should meet. */
const frameworkWindow = (page: Page) => page.locator('dialog, body > iframe');

/** As a visitor's press on a link of the site: a visit inside the page. */
async function follow(page: Page, path: string): Promise<void> {
    const found = await page.evaluate((path) => {
        const link = document.querySelector<HTMLAnchorElement>(
            `header a[href="${path}"], footer a[href="${path}"], main a[href="${path}"]`,
        );

        link?.click();

        return link !== null;
    }, path);

    expect(found, `a link to ${path}`).toBe(true);
}

/** Whether a request is a visit inside the page, not a page load. */
const isVisit = (route: Route) =>
    route.request().headers()['x-inertia'] === 'true';

const onPath = (path: string) => (url: URL) => url.pathname === path;

/** Marks the document, to tell later whether the page was loaded afresh. */
async function mark(page: Page): Promise<void> {
    await page.evaluate(() => {
        (window as unknown as { kept?: boolean }).kept = true;
    });
}

function stillMarked(page: Page): Promise<boolean> {
    return page.evaluate(
        () => (window as unknown as { kept?: boolean }).kept === true,
    );
}

const serverError = {
    status: 500,
    contentType: 'text/html',
    body: '<!DOCTYPE html><title>Server Error</title><h1>Server Error</h1>',
};

test.describe('a page that cannot be opened', () => {
    const cases = [
        {
            name: 'the server fails',
            answer: (route: Route) => route.fulfill(serverError),
            kind: 'failed',
            words: 'Something went wrong on the site, and that page could not be opened.',
        },
        {
            name: 'the site is away for a moment',
            answer: (route: Route) =>
                route.fulfill({ ...serverError, status: 503 }),
            kind: 'unavailable',
            words: 'The site can’t answer just now.',
        },
        {
            name: 'the connection is gone',
            answer: (route: Route) => route.abort('internetdisconnected'),
            kind: 'offline',
            words: 'That page could not be reached.',
        },
    ];

    for (const { name, answer, kind, words } of cases) {
        test(`${name}: the page she is on stays, and says so in the site’s words`, async ({
            page,
        }) => {
            let failing = true;
            let asked = 0;

            await page.route(onPath('/gallery'), async (route) => {
                if (failing && isVisit(route)) {
                    asked += 1;
                    await answer(route);

                    return;
                }

                await route.continue();
            });

            await page.goto('/contact');
            await settle(page);
            await mark(page);
            await follow(page, '/gallery');

            await expect(notice(page)).toBeVisible();
            await expect(notice(page)).toHaveAttribute('data-problem', kind);
            await expect(notice(page)).toHaveAttribute('role', 'alert');
            await expect(notice(page)).toContainText(words);
            // The page she was on, as it was, in the same header and footer.
            await expect(page).toHaveURL(/\/contact$/);
            await expect(
                page.getByRole('heading', { level: 1, name: 'Contact' }),
            ).toBeVisible();
            await expect(page.getByRole('banner')).toBeVisible();
            await expect(page.getByRole('contentinfo')).toHaveCount(1);
            await expect(frameworkWindow(page)).toHaveCount(0);
            expect(await stillMarked(page)).toBe(true);
            // Asked for once: trying again is hers to choose.
            await page.waitForTimeout(1_500);
            expect(asked).toBe(1);

            // The notice can be put away, and the page is still in use.
            await notice(page)
                .getByRole('button', { name: 'Close this message' })
                .click();
            await expect(notice(page)).toHaveCount(0);

            // Again, and this time she tries again from the notice.
            await follow(page, '/gallery');
            await expect(notice(page)).toBeVisible();
            expect(asked).toBe(2);
            failing = false;
            await notice(page)
                .getByRole('button', { name: 'Try again' })
                .click();
            await expect(
                page.getByRole('heading', { level: 1, name: 'Gallery' }),
            ).toBeVisible();
            await expect(page).toHaveURL(/\/gallery$/);
            await expect(notice(page)).toHaveCount(0);
            expect(await stillMarked(page)).toBe(true);
        });
    }
});

test.describe('a form that cannot be sent', () => {
    test('keeps what was typed, says it may not have gone through, and is never sent again by itself', async ({
        page,
    }, testInfo) => {
        const who = visitor(testInfo, 'Unlucky');
        let failing = true;
        let sent = 0;

        await page.route(onPath('/contact'), async (route) => {
            if (route.request().method() !== 'POST') {
                await route.continue();

                return;
            }

            sent += 1;

            if (failing) {
                await route.fulfill(serverError);

                return;
            }

            await route.continue();
        });

        await page.goto('/contact');
        await settle(page);
        await mark(page);

        const form = fields(page);
        await form.name.fill(who.name);
        await form.email.fill(who.email);
        await form.message.fill(who.message);
        await form.send.click();

        await expect(notice(page)).toBeVisible();
        await expect(notice(page)).toHaveAttribute('data-problem', 'failed');
        await expect(notice(page)).toContainText(
            'Something went wrong on the site, so that may not have gone through.',
        );
        await expect(notice(page)).toContainText(
            'Anything you typed is still here.',
        );
        // Whether it arrived is not known: sending it again is hers to
        // decide, so the notice offers no button that would.
        await expect(
            notice(page).getByRole('button', { name: 'Try again' }),
        ).toHaveCount(0);
        await expect(frameworkWindow(page)).toHaveCount(0);

        // Everything she typed, and the form ready to be sent again.
        await expect(form.name).toHaveValue(who.name);
        await expect(form.email).toHaveValue(who.email);
        await expect(form.message).toHaveValue(who.message);
        await expect(form.send).toBeEnabled();
        expect(await stillMarked(page)).toBe(true);
        await page.waitForTimeout(2_000);
        expect(sent).toBe(1);

        // The site is mended; she sends it again and it is taken. The
        // notice goes as soon as she does.
        failing = false;
        await sendUntilTaken(page);
        await expect(thanks(page)).toBeVisible();
        await expect(notice(page)).toHaveCount(0);
    });

    test('refused because the page had been open too long: nothing is lost, nothing is sent again by itself, and sending again works', async ({
        page,
    }, testInfo) => {
        const who = visitor(testInfo, 'Patient');
        const answers: number[] = [];
        let refusing = true;

        page.on('response', (response) => {
            if (
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname === '/contact'
            ) {
                answers.push(response.status());
            }
        });
        // What the server answers when the form's token is no longer the
        // session's, to a browser that does not say where a request comes
        // from (the browsers of these tests do, and are let through:
        // the test below). That the answer brings a fresh token is checked
        // on the server (tests/Feature/ProblemPagesTest.php).
        await page.route(onPath('/contact'), async (route) => {
            if (route.request().method() === 'POST' && refusing) {
                await route.fulfill({
                    status: 419,
                    contentType: 'text/html',
                    body: '<!DOCTYPE html><title>Page expired</title>',
                });

                return;
            }

            await route.continue();
        });

        await page.goto('/contact');
        await settle(page);
        await mark(page);

        const form = fields(page);
        await form.name.fill(who.name);
        await form.email.fill(who.email);
        await form.message.fill(who.message);
        await form.send.click();

        await expect(notice(page)).toBeVisible();
        await expect(notice(page)).toHaveAttribute('data-problem', 'expired');
        await expect(notice(page)).toContainText(
            'This page had been open a long time, so that was not sent.',
        );
        await expect(notice(page)).toContainText(
            'Nothing you typed is lost. Please send it again.',
        );
        await expect(frameworkWindow(page)).toHaveCount(0);
        await expect(form.message).toHaveValue(who.message);
        expect(await stillMarked(page)).toBe(true);
        // Refused once, and not sent again behind her back.
        await page.waitForTimeout(2_000);
        expect(answers).toEqual([419]);

        // The same page, the same words, sent again by her, are taken.
        refusing = false;
        await sendUntilTaken(page);
        await expect(thanks(page)).toBeVisible();
        expect(answers.filter((status) => status === 419)).toHaveLength(1);
    });

    test('after the session ended, in a browser that says where its requests come from: the message simply goes', async ({
        page,
        context,
    }, testInfo) => {
        const who = visitor(testInfo, 'Late');

        await page.goto('/contact');
        await settle(page);
        await mark(page);

        const form = fields(page);
        await form.name.fill(who.name);
        await form.email.fill(who.email);
        await form.message.fill(who.message);

        // The page stayed open until its session was gone.
        const session = (await context.cookies()).find((cookie) =>
            cookie.name.endsWith('_session'),
        );
        expect(session, 'the session cookie').toBeDefined();
        await context.clearCookies({ name: session!.name });

        await sendUntilTaken(page);
        await expect(thanks(page)).toBeVisible();
        await expect(notice(page)).toHaveCount(0);
        expect(await stillMarked(page)).toBe(true);
    });
});

test.describe('a page that cannot be shown', () => {
    test('its script cannot be fetched: the header and footer stay, and the page says how to load it again', async ({
        page,
    }) => {
        let cut = false;

        await page.route(/\/build\/assets\//, async (route) => {
            if (cut) {
                await route.abort('internetdisconnected');

                return;
            }

            await route.continue();
        });

        await page.goto('/contact');
        await settle(page);

        // The connection drops for the files of the next page only.
        cut = true;
        await follow(page, '/gallery');

        const problem = page.locator('main [data-test="page-problem"]');
        await expect(problem).toBeVisible();
        await expect(problem).toHaveAttribute('data-cause', 'not-loaded');
        await expect(
            page.getByRole('heading', {
                level: 1,
                name: 'This page did not load',
            }),
        ).toBeVisible();
        await expect(page).toHaveURL(/\/gallery$/);
        await expect(page.getByRole('banner')).toBeVisible();
        await expect(page.getByRole('contentinfo')).toBeVisible();
        await expect(frameworkWindow(page)).toHaveCount(0);

        // The connection is back; loading the page again shows it.
        cut = false;
        await problem
            .getByRole('link', { name: 'Load this page again' })
            .click();
        await expect(
            page.getByRole('heading', { level: 1, name: 'Gallery' }),
        ).toBeVisible();
        await expect(page.locator('[data-test="page-problem"]')).toHaveCount(0);
    });

    test('it fails while being drawn: the header and footer stay, and the site goes on working', async ({
        page,
    }) => {
        // The gallery is given something it cannot draw.
        await page.route(onPath('/gallery'), async (route) => {
            if (!isVisit(route)) {
                await route.continue();

                return;
            }

            const response = await route.fetch();
            const answer = await response.json();
            answer.props.pieces = null;
            await route.fulfill({ response, json: answer });
        });

        await page.goto('/contact');
        await settle(page);
        await mark(page);
        await follow(page, '/gallery');

        const problem = page.locator('main [data-test="page-problem"]');
        await expect(problem).toBeVisible();
        await expect(problem).toHaveAttribute('data-cause', 'failed');
        await expect(problem).toHaveAttribute('role', 'alert');
        await expect(
            page.getByRole('heading', {
                level: 1,
                name: 'Something went wrong on this page',
            }),
        ).toBeVisible();
        await expect(page.getByRole('banner')).toBeVisible();
        await expect(page.getByRole('contentinfo')).toBeVisible();
        await expect(
            problem.getByRole('link', { name: 'Load this page again' }),
        ).toHaveAttribute('href', /\/gallery$/);
        expect(await stillMarked(page)).toBe(true);

        // On to another page, as from any page.
        await problem.getByRole('link', { name: 'Home' }).click();
        await expect(page).toHaveURL(/\/$/);
        await expect(page.locator('[data-test="page-problem"]')).toHaveCount(0);
        await follow(page, '/contact');
        await expect(
            page.getByRole('heading', { level: 1, name: 'Contact' }),
        ).toBeVisible();
        expect(await stillMarked(page)).toBe(true);
    });
});
