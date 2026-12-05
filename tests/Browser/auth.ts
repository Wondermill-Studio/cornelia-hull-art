import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { APIRequestContext, Page } from '@playwright/test';
import { expect, test } from '@playwright/test';
import { settle } from './support';
import { totp, untilNextStep } from './totp';

/**
 * Signing in to the studio in browser tests.
 *
 * The accounts are listed once, in fixtures/accounts.json, which
 * database/seeders/BrowserTestingSeeder.php also reads to create them in the
 * isolated browser-testing instance (and nowhere else). The password there is
 * a throw-away, test-only value.
 *
 * Two ways in:
 *
 * - signInAs(page, role) signs in through the real sign-in form. Use it when
 *   signing in is what the test is about, or when the test signs out.
 * - test.use({ storageState: signedInAs(role) }) starts the test already
 *   signed in, with a session made once per run by global-setup.ts through
 *   the same form. Use it for everything else: the sign-in form allows five
 *   attempts a minute per address, so tests cannot each sign in afresh.
 *   Never sign out in such a test: the session is shared.
 *
 * Two-factor sign-in is required (D-065): every fixture account has an
 * authenticator-app key (totpSecret) and signInAs() answers the code with
 * tests/Browser/totp.ts. The server accepts each code once (replay
 * protection), so when two tests sign in as the same person within the same
 * 30 seconds, the second waits for the next code. A test that signs in
 * several times, or trusts a device, makes a person of its own with
 * createPerson() instead.
 */

export type Role = 'owner' | 'administrator' | 'editor';
export type AccountName = Role | 'disabled';

export type Account = {
    name: string;
    email: string;
    role: Role;
    roleLabel: string;
    totpSecret: string;
    disabled?: boolean;
};

type Fixtures = {
    password: string;
    accounts: Record<AccountName, Account>;
};

const fixtures = JSON.parse(
    readFileSync(
        join(import.meta.dirname, 'fixtures', 'accounts.json'),
        'utf8',
    ),
) as Fixtures;

export const roles: Role[] = ['owner', 'administrator', 'editor'];

export function account(name: AccountName): Account {
    return fixtures.accounts[name];
}

/** The test-only password of every fixture account. */
export const password = fixtures.password;

/** Where global-setup.ts keeps each role's signed-in session for this run. */
export function signedInAs(role: Role): string {
    const run = process.env.E2E_RUN_ID ?? 'local';

    return `storage/app/browser/runs/${run}/auth/${role}.json`;
}

/**
 * Fills in and sends the sign-in form. Does not check the outcome, so a
 * test can expect a refusal too.
 */
export async function submitSignIn(
    page: Page,
    name: AccountName,
): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(account(name).email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Log in' }).click();
}

/**
 * Answers the two-factor challenge with the code for `key`, ticking "Trust
 * this device" if asked.
 *
 * The server accepts each code once, and accepts the code of the 30 seconds
 * before and after now (for clocks that differ a little). So when the
 * current code was just used by another sign-in as the same person, the next
 * one is tried; if that was used too, the helper waits for the next 30
 * seconds (and gives the test that much longer). The field is emptied after
 * a refusal, so no code is left on the page for a failure's snapshot.
 */
export async function answerTwoFactorChallenge(
    page: Page,
    key: string,
    { trust = false }: { trust?: boolean } = {},
): Promise<void> {
    await page.waitForURL(/\/two-factor-challenge$/);
    const field = page.locator('input[name="code"]');

    for (let round = 1; round <= 2; round++) {
        for (const offset of [0, 30_000]) {
            await field.fill(totp(key, Date.now() + offset));

            if (trust) {
                await page
                    .getByRole('checkbox', { name: /Trust this device/ })
                    .check();
            }

            const [response] = await Promise.all([
                page.waitForResponse(
                    (candidate) =>
                        candidate.request().method() === 'POST' &&
                        new URL(candidate.url()).pathname ===
                            '/two-factor-challenge',
                ),
                page.getByRole('button', { name: 'Continue' }).click(),
            ]);

            if (response.status() === 429) {
                throw new Error('Too many two-factor attempts.');
            }

            const next = new URL(
                response.headers()['location'] ?? '/',
                'http://localhost',
            );

            if (!next.pathname.endsWith('/two-factor-challenge')) {
                return;
            }

            await expect(page.getByText(/code was invalid/)).toBeVisible();
            await field.fill('');
        }

        try {
            test.info().setTimeout(test.info().timeout + 40_000);
        } catch {
            // Outside a test (global set-up): no test time limit applies.
        }

        await new Promise((resolve) =>
            setTimeout(resolve, untilNextStep() + 500),
        );
    }

    throw new Error('Every two-factor code was refused.');
}

/** Signs in through the real form, answers the code, waits for studio Home. */
export async function signInAs(page: Page, role: Role): Promise<void> {
    await submitSignIn(page, role);
    await answerTwoFactorChallenge(page, account(role).totpSecret);
    await page.waitForURL(/\/studio$/);
}

/** A person made for one test (BrowserFixturesController::createPerson). */
export type Person = {
    id: number;
    name: string;
    email: string;
    /** Null for a person made without an authenticator app. */
    totpSecret: string | null;
    recoveryCodes: string[];
    /**
     * For a person made without a second factor: their set-up link, as it
     * would be emailed (App\\Security\\SetUpLinks). Such an account signs in
     * with its password only in a browser that has opened it first.
     */
    setUpUrl: string | null;
};

export async function createPerson(
    request: APIRequestContext,
    options: { role?: Role; twoFactor?: boolean; name?: string } = {},
): Promise<Person> {
    const response = await request.post('/e2e/fixtures/people', {
        data: options,
    });

    if (!response.ok()) {
        throw new Error(`Could not make a person: ${response.status()}`);
    }

    return (await response.json()) as Person;
}

/**
 * Opens a person's set-up link in this browser, as she would from her email,
 * so that her first password sign-in may go on to setting up a second step.
 * The link works once, at that sign-in.
 */
export async function openSetUpLink(
    page: Page,
    url: string | null,
): Promise<void> {
    if (url === null) {
        throw new Error('This person has no set-up link.');
    }

    await openSecretLink(page, new URL(url).pathname);
    await expectPath(page, '/login');
    await settle(page);
    await expect(
        page.getByText(/Now sign in with your email address/),
    ).toBeVisible();
}

/**
 * Opens an address that holds a token (an emailed link), on this test
 * instance. Not with page.goto: the HTML report names every page.goto with
 * its address, and the report is kept (and uploaded by CI). Assigning the
 * address from inside the page is reported only as "Evaluate".
 */
export async function openSecretLink(page: Page, path: string): Promise<void> {
    // Start from a page no link leads to, so that arriving is a change of
    // address. Its fonts in first: leaving while they load would abort them.
    await page.goto('/forgot-password');
    await settle(page);

    await page.evaluate((target) => {
        setTimeout(() => window.location.assign(target), 0);
    }, path);
    await expect
        .poll(() => new URL(page.url()).pathname !== '/forgot-password', {
            message: 'the link should lead somewhere',
        })
        .toBe(true);
    await page.waitForLoadState('load');
}

/**
 * Waits until the page is at `path`. Unlike toHaveURL, a failure prints only
 * true or false, never the address: after opening an emailed link, the
 * address it is stuck at would hold the link's token.
 */
export async function expectPath(page: Page, path: string): Promise<void> {
    await expect
        .poll(() => new URL(page.url()).pathname === path, {
            message: `the page should be at ${path}`,
        })
        .toBe(true);
}

/** Fills in and sends the sign-in form for a person made with createPerson(). */
export async function submitSignInFor(
    page: Page,
    person: Person,
): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(person.email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Log in' }).click();
}
