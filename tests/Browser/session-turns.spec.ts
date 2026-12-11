import type { Page, Route } from '@playwright/test';
import { expect } from '@playwright/test';
import { signedInAs, test } from './auth';
import { uniqueTitle } from './saving';
import { settle, watchForProblems } from './support';

/**
 * Two requests of one browser at once, with real requests
 * (App\Http\Middleware\StartSession; the exact orders are in
 * tests/Feature/Security/SessionConcurrencyTest.php).
 *
 * A refused save's errors travel to the page in the server session. A slow
 * request of the same session that started before the save and ended after
 * it used to write back the session it had read, without the errors; the
 * screen then said "Saved" and put back the stored values over what she
 * typed. Now the save waits for the slow request to finish first.
 *
 * The slow request is the instance's fixture /e2e/fixtures/session/hold.
 * The save's answer is held back in the browser until the slow request has
 * finished, so the page reads the session only after both have written it,
 * every time.
 *
 * Nothing is saved (the save is refused), so the settings lock is not
 * needed.
 */
const SETTINGS = '/studio/site-settings';
const NOT_AN_ADDRESS = 'not an address';

test.use({ storageState: signedInAs('administrator') });

test.beforeEach(({ page: _page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
});

function headline(page: Page) {
    return page.getByRole('textbox', { name: /^Headline/ });
}

function contactEmail(page: Page) {
    return page.getByRole('textbox', {
        name: /Your email address for messages/,
    });
}

async function typeARefusedSave(page: Page): Promise<string> {
    const words = uniqueTitle('Typed while another request ran');

    await page.goto(SETTINGS);
    await settle(page);
    await headline(page).fill(words);
    await contactEmail(page).fill(NOT_AN_ADDRESS);

    return words;
}

test('a refused save keeps its message and her typing while another request of hers is running', async ({
    page,
}) => {
    const problems = watchForProblems(page);
    const words = await typeARefusedSave(page);

    // The other request, as the editor's autosave or session check sends
    // it: started first, still running when she saves. The page cannot see
    // when the server has begun it, so it is given a moment's start.
    const slow = page.request.get('/e2e/fixtures/session/hold?ms=2000', {
        headers: { Accept: 'application/json' },
    });
    await page.waitForTimeout(300);

    // The save goes to the server at once; its answer (a redirect to the
    // page, which reads the errors from the session) reaches the page only
    // after the slow request has ended.
    let saveAnswered = false;
    await page.route(SETTINGS, async (route: Route) => {
        if (route.request().method() !== 'PUT') {
            return route.fallback();
        }

        const response = await route.fetch({ maxRedirects: 0 });
        saveAnswered = true;
        expect((await slow).ok()).toBe(true);
        await route.fulfill({ response });
    });

    await page
        .getByRole('button', { name: 'Save changes', exact: true })
        .click();

    await expect(
        page.getByText("That doesn't look like an email address."),
    ).toBeVisible();
    expect(saveAnswered).toBe(true);
    await expect(contactEmail(page)).toHaveValue(NOT_AN_ADDRESS);
    await expect(headline(page)).toHaveValue(words);
    await expect(page.getByText('Your site settings are saved.')).toHaveCount(
        0,
    );
    await expect(page.locator('[data-slot="save-state"]')).toContainText(
        "Couldn't save",
    );
    expect(problems).toEqual([]);
});

test('an answer that does not confirm the save never replaces her typing', async ({
    page,
}) => {
    const problems = watchForProblems(page);
    const words = await typeARefusedSave(page);

    // Whatever the cause, the page the save lands on carries no errors: the
    // refusal looks like a success. The screen must not believe it.
    await page.route(SETTINGS, async (route: Route) => {
        if (route.request().method() !== 'PUT') {
            return route.fallback();
        }

        const refused = await route.fetch({ maxRedirects: 0 });
        expect(refused.status()).toBe(303);
        const landed = await route.fetch({
            method: 'GET',
            url: new URL(
                refused.headers()['location'],
                route.request().url(),
            ).toString(),
        });
        const body = (await landed.json()) as {
            props: { errors: Record<string, unknown> };
        };
        expect(Object.keys(body.props.errors)).not.toEqual([]);
        body.props.errors = {};

        await route.fulfill({
            response: landed,
            json: body,
        });
    });

    await page
        .getByRole('button', { name: 'Save changes', exact: true })
        .click();

    await expect(
        page.getByText('That may not have been saved', { exact: false }),
    ).toBeVisible();
    await expect(contactEmail(page)).toHaveValue(NOT_AN_ADDRESS);
    await expect(headline(page)).toHaveValue(words);
    await expect(page.getByText('Your site settings are saved.')).toHaveCount(
        0,
    );
    await expect(page.locator('[data-slot="save-state"]')).toContainText(
        "Couldn't save",
    );
    expect(problems).toEqual([]);
});
