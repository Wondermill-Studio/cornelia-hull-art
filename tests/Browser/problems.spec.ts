import { expect } from '@playwright/test';
import type { Page, Route } from '@playwright/test';
import { signedInAs, test } from './auth';
import { settle } from './support';

/**
 * What a person in the studio is shown when something fails (D-163; the
 * design audit's AU-02): an address that is missing or not hers to open,
 * in the studio's own frame; and a page that cannot be opened or a form
 * that cannot be sent, said in a notice over the page she is on, which
 * keeps what she typed. The public site's side is in
 * public-problems.spec.ts; saves by the editors' save queue have their
 * own answers (autosave.spec.ts, session-turns.spec.ts).
 */

const notice = (page: Page) => page.locator('[data-test="visit-problem"]');

/** The framework's own window over the page, which nobody should meet. */
const frameworkWindow = (page: Page) => page.locator('dialog, body > iframe');

const isVisit = (route: Route) =>
    route.request().headers()['x-inertia'] === 'true';

const onPath = (path: string) => (url: URL) => url.pathname === path;

const serverError = {
    status: 500,
    contentType: 'text/html',
    body: '<!DOCTYPE html><title>Server Error</title><h1>Server Error</h1>',
};

test.describe('an address in the studio', () => {
    test.describe('as an administrator', () => {
        test.use({ storageState: signedInAs('administrator') });

        test('with nothing at it: said in the studio’s frame, with the way back', async ({
            page,
        }) => {
            const answer = await page.goto('/studio/artwork/999999999/edit');
            await settle(page);

            expect(answer?.status()).toBe(404);
            await expect(page).toHaveTitle(/This page is not here/);
            await expect(
                page.getByRole('heading', {
                    level: 1,
                    name: 'This page is not here',
                }),
            ).toBeVisible();
            await expect(page.locator('main#main')).toContainText(
                'The address may be mistyped, or what was here has been removed.',
            );
            // The studio's frame: its menu is on the page.
            await expect(
                page.locator('a[href="/studio/artwork"]').first(),
            ).toBeAttached();

            await page
                .getByRole('link', { name: 'Go to the studio’s first page' })
                .click();
            await expect(page).toHaveURL(/\/studio$/);
        });
    });

    test.describe('as an editor', () => {
        test.use({ storageState: signedInAs('editor') });

        test('that is not hers to open: said in the studio’s frame', async ({
            page,
        }) => {
            const answer = await page.goto('/studio/people');
            await settle(page);

            expect(answer?.status()).toBe(403);
            await expect(
                page.getByRole('heading', {
                    level: 1,
                    name: 'You can’t open this page',
                }),
            ).toBeVisible();
            await expect(
                page.locator('a[href="/studio/artwork"]').first(),
            ).toBeAttached();
            // Nothing of what was refused.
            await expect(page.locator('main#main')).not.toContainText(
                /invite/i,
            );
        });
    });
});

test.describe('in the studio', () => {
    test.use({ storageState: signedInAs('administrator') });

    test('a page that cannot be opened: the page she is on stays, and trying again is hers to choose', async ({
        page,
    }) => {
        let failing = true;
        let asked = 0;

        await page.route(onPath('/studio/activity'), async (route) => {
            if (failing && isVisit(route)) {
                asked += 1;
                await route.fulfill(serverError);

                return;
            }

            await route.continue();
        });

        await page.goto('/studio/account/profile');
        await settle(page);
        await page
            .getByLabel('Name', { exact: true })
            .fill('A name half typed');

        await page.evaluate(() =>
            document
                .querySelector<HTMLAnchorElement>('a[href="/studio/activity"]')
                ?.click(),
        );

        await expect(notice(page)).toBeVisible();
        await expect(notice(page)).toHaveAttribute('data-problem', 'failed');
        await expect(notice(page)).toHaveAttribute('role', 'alert');
        await expect(notice(page)).toContainText(
            'Something went wrong in the studio, and that page could not be opened.',
        );
        await expect(frameworkWindow(page)).toHaveCount(0);
        await expect(page).toHaveURL(/\/studio\/account\/profile$/);
        await expect(page.getByLabel('Name', { exact: true })).toHaveValue(
            'A name half typed',
        );
        await page.waitForTimeout(1_500);
        expect(asked).toBe(1);

        failing = false;
        await notice(page).getByRole('button', { name: 'Try again' }).click();
        await expect(
            page.getByRole('heading', { level: 1, name: 'Activity' }),
        ).toBeVisible();
        await expect(notice(page)).toHaveCount(0);
    });

    test('on a phone, a page from the menu that cannot be opened: the menu closes and the notice is in reach', async ({
        page,
    }, testInfo) => {
        test.skip(
            testInfo.project.name !== 'mobile',
            'The menu over the page is the phone’s',
        );

        await page.route(onPath('/studio/activity'), async (route) => {
            if (isVisit(route)) {
                await route.fulfill(serverError);

                return;
            }

            await route.continue();
        });

        await page.goto('/studio/account/profile');
        await settle(page);
        await page.getByRole('button', { name: 'Menu' }).click();
        const menu = page.getByRole('dialog');
        await expect(menu).toBeVisible();
        await menu.locator('a[href="/studio/activity"]').click();

        // Before, the menu stayed open over the notice until a page came.
        await expect(menu).toHaveCount(0);
        await expect(notice(page)).toBeVisible();
        await expect(notice(page)).toHaveAttribute('data-problem', 'failed');
        await expect(
            notice(page).getByRole('button', { name: 'Try again' }),
        ).toBeVisible();
        // In the page assistive technology reads, not under a dialog.
        expect(
            await notice(page).evaluate(
                (element) => element.closest('[aria-hidden="true"]') === null,
            ),
        ).toBe(true);
    });

    test('a form the server fails: what she typed stays, and it is not sent again by itself', async ({
        page,
    }) => {
        let sent = 0;

        await page.route(onPath('/studio/account/profile'), async (route) => {
            if (route.request().method() === 'GET') {
                await route.continue();

                return;
            }

            sent += 1;
            await route.fulfill(serverError);
        });

        await page.goto('/studio/account/profile');
        await settle(page);
        await page.getByLabel('Name', { exact: true }).fill('A name not saved');
        await page.getByRole('button', { name: 'Save name' }).click();

        await expect(notice(page)).toBeVisible();
        await expect(notice(page)).toHaveAttribute('data-problem', 'failed');
        await expect(notice(page)).toContainText(
            'so that may not have gone through',
        );
        await expect(
            notice(page).getByRole('button', { name: 'Try again' }),
        ).toHaveCount(0);
        await expect(frameworkWindow(page)).toHaveCount(0);
        await expect(page.getByLabel('Name', { exact: true })).toHaveValue(
            'A name not saved',
        );
        await expect(
            page.getByRole('button', { name: 'Save name' }),
        ).toBeEnabled();
        await page.waitForTimeout(2_000);
        expect(sent).toBe(1);
    });

    test('a form refused because the page’s token grew old, while she is still signed in: said for what it is, with her typing kept', async ({
        page,
    }) => {
        let sent = 0;

        // What the server answers to a browser that does not say where a
        // request comes from (these tests' browsers do, and are let
        // through).
        const profile = onPath('/studio/account/profile');

        await page.route(profile, async (route) => {
            if (route.request().method() === 'GET') {
                await route.continue();

                return;
            }

            sent += 1;
            await route.fulfill({
                status: 419,
                contentType: 'text/html',
                body: '<!DOCTYPE html><title>Page Expired</title>',
            });
        });

        await page.goto('/studio/account/profile');
        await settle(page);
        const before = await page
            .getByLabel('Name', { exact: true })
            .inputValue();
        await page.getByLabel('Name', { exact: true }).fill('A name for later');
        await page.getByRole('button', { name: 'Save name' }).click();

        // The studio is asked who is signed in: she still is.
        await expect(notice(page)).toBeVisible();
        await expect(notice(page)).toHaveAttribute('data-problem', 'expired');
        await expect(notice(page)).toContainText(
            'This page had been open a long time, so that was not sent.',
        );
        await expect(
            notice(page).getByRole('link', { name: 'Sign in again' }),
        ).toHaveCount(0);
        await expect(frameworkWindow(page)).toHaveCount(0);
        await expect(page.getByLabel('Name', { exact: true })).toHaveValue(
            'A name for later',
        );
        await page.waitForTimeout(2_000);
        expect(sent).toBe(1);

        // The refusal renewed the token: pressed again, the same form is
        // accepted, and what she typed is what is kept.
        await page.unroute(profile);
        const accepted = page.waitForResponse(
            (response) =>
                response.request().method() !== 'GET' &&
                new URL(response.url()).pathname === '/studio/account/profile',
        );
        await page.getByRole('button', { name: 'Save name' }).click();
        expect((await accepted).status()).toBeLessThan(400);
        await expect(notice(page)).toHaveCount(0);
        await page.reload();
        await expect(page.getByLabel('Name', { exact: true })).toHaveValue(
            'A name for later',
        );

        // Her name as it was, for the tests after this one.
        await page.getByLabel('Name', { exact: true }).fill(before);
        await page.getByRole('button', { name: 'Save name' }).click();
        await expect(page.getByLabel('Name', { exact: true })).toHaveValue(
            before,
        );
        await page.reload();
        await expect(page.getByLabel('Name', { exact: true })).toHaveValue(
            before,
        );
    });

    test('a form sent after she was signed out: her page and her typing stay, and signing in again is offered in a tab of its own', async ({
        page,
        context,
    }) => {
        const answers: number[] = [];

        page.on('response', (response) => {
            if (
                response.request().method() !== 'GET' &&
                new URL(response.url()).pathname === '/studio/account/profile'
            ) {
                answers.push(response.status());
            }
        });

        await page.goto('/studio/account/profile');
        await settle(page);
        await page.getByLabel('Name', { exact: true }).fill('A name for later');

        // The page stayed open until her session was gone.
        const session = (await context.cookies()).find((cookie) =>
            cookie.name.endsWith('_session'),
        );
        expect(session, 'the session cookie').toBeDefined();
        await context.clearCookies({ name: session!.name });

        await page.getByRole('button', { name: 'Save name' }).click();

        await expect(notice(page)).toBeVisible();
        await expect(notice(page)).toHaveAttribute(
            'data-problem',
            'signed-out',
        );
        await expect(notice(page)).toContainText(
            'You were signed out while this page was open, so that was not saved.',
        );
        await expect(notice(page)).toContainText(
            'Anything you typed is still here.',
        );
        // (Before, the sign-in page took the place of this one.)
        await expect(page).toHaveURL(/\/studio\/account\/profile$/);
        await expect(page.getByLabel('Name', { exact: true })).toHaveValue(
            'A name for later',
        );
        await expect(frameworkWindow(page)).toHaveCount(0);

        const signIn = notice(page).getByRole('link', {
            name: 'Sign in again',
        });
        await expect(signIn).toHaveAttribute('target', '_blank');
        await expect(signIn).toHaveAttribute(
            'href',
            /\/studio\/signed-in-again\?for=\d+$/,
        );

        await page.waitForTimeout(2_000);
        expect(answers).toEqual([401]);
    });
});
