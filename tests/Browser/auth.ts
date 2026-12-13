import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type {
    APIRequestContext,
    Browser,
    BrowserContext,
    BrowserContextOptions,
    Page,
} from '@playwright/test';
import { expect, test as base } from '@playwright/test';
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
 * Two ways in, and only two:
 *
 * - Start signed in as a fixture account: `test.use({ storageState:
 *   signedInAs(role) })` with the `test` exported here (or
 *   newSignedInContext() for a second browser). global-setup.ts signs in
 *   once per account per run through the real form and saves the session;
 *   each test then gets a copy of that session of its own (copySession), so
 *   no two tests share a server session. Tests run in parallel and Laravel
 *   writes a session whole at the end of each request: in one shared session
 *   a validation error flashed for one test was read or overwritten by
 *   another test's request (site-settings.spec.ts saw "saved" for a refused
 *   save). Use the `test` from '@playwright/test' with a saved session and
 *   that protection is gone.
 *
 * - Sign in through the form, as a person of the test's own: createPerson(),
 *   then submitSignInFor() and answerTwoFactorChallenge(). Every test that
 *   signs in, is refused, signs out, or signs in again does this. Never the
 *   fixture accounts: the server allows five sign-ins a minute per address
 *   and IP (all tests share one IP) and five codes a minute per account, and
 *   accepts each code once whoever sends it, so parallel or repeated tests
 *   signing in as one account refuse each other's codes ("Too many
 *   two-factor attempts", wrong-code entries in the activity log).
 *
 * signInAs() is for global-setup.ts only.
 *
 * Two-factor sign-in is required (D-065): every account has an
 * authenticator-app key (totpSecret) and the tests answer the code with
 * tests/Browser/totp.ts.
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

/** Whether a storage state is one of the sessions global-setup.ts saved. */
function isSavedSession(state: unknown): boolean {
    return (
        typeof state === 'string' &&
        roles.some((role) => state === signedInAs(role))
    );
}

/**
 * Swaps the saved session this browser started with for a copy of its own
 * (App\\Testing\\BrowserFixturesController::copySession). The saved session
 * itself is left as it was, for the other tests.
 */
export async function ownSession(context: BrowserContext): Promise<void> {
    const session = (cookies: Awaited<ReturnType<BrowserContext['cookies']>>) =>
        cookies.find((cookie) => cookie.name === 'cornelia_e2e_session')?.value;
    const before = await context.cookies();
    const xsrf = before.find((cookie) => cookie.name === 'XSRF-TOKEN');

    if (xsrf === undefined || session(before) === undefined) {
        throw new Error('The saved session has no session or CSRF cookie.');
    }

    const response = await context.request.post('/e2e/fixtures/session/copy', {
        headers: {
            'X-XSRF-TOKEN': decodeURIComponent(xsrf.value),
            Accept: 'application/json',
        },
        maxRedirects: 0,
    });

    if (response.status() !== 204) {
        throw new Error(`Could not copy the session: ${response.status()}`);
    }

    if (session(await context.cookies()) === session(before)) {
        throw new Error('The browser kept the saved session.');
    }
}

/**
 * `test` for every spec: a test started from a saved session
 * (`storageState: signedInAs(role)`) gets a session of its own.
 */
export const test = base.extend({
    context: async ({ context, storageState }, use) => {
        if (isSavedSession(storageState)) {
            await ownSession(context);
        }

        await use(context);
    },
});

/** A second browser signed in as a fixture account, in a session of its own. */
export async function newSignedInContext(
    browser: Browser,
    role: Role,
    options: BrowserContextOptions = {},
): Promise<BrowserContext> {
    const context = await browser.newContext({
        ...options,
        storageState: signedInAs(role),
    });
    await ownSession(context);

    return context;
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
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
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
                page
                    .getByRole('button', { name: 'Sign in', exact: true })
                    .click(),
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

            await expect(
                page.getByText(/That code did not work/),
            ).toBeVisible();
            await field.fill('');
        }

        try {
            base.info().setTimeout(base.info().timeout + 40_000);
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
    options: {
        role?: Role;
        twoFactor?: boolean;
        name?: string;
        disabled?: boolean;
    } = {},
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
 * its address, and the report is kept in the run folder. Assigning the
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
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
}
