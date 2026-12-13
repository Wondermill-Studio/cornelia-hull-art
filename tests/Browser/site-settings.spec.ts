import type { Locator, Page } from '@playwright/test';
import { expect } from '@playwright/test';
import { createPiece, editUrl } from './artwork-support';
import { account, signedInAs } from './auth';
import { test } from './settings-lock';
import { uniqueTitle } from './saving';
import { settle, watchForProblems } from './support';

/**
 * Site settings (work package 10): the look of the site, the home page words,
 * the contact email, the collections and the subjects.
 *
 * Settings, collections and subjects are global, so every test that changes them takes a
 * lock (settings-lock.ts) and puts the settings back afterwards; they run on
 * the desktop project only, so the three viewports never change them at once.
 * Tests that only look (the leave question, the fit of the screen) change
 * nothing and run freely. Public pages are always asked for with ?theme= by
 * the other specs, so a changed saved theme cannot reach them.
 */
const SETTINGS = '/studio/site-settings';

function desktopOnly(projectName: string): void {
    test.skip(projectName !== 'desktop', 'behaviour, not layout');
}

function save(page: Page): Locator {
    return page.getByRole('button', { name: 'Save changes', exact: true });
}

function saveState(page: Page): Locator {
    return page.locator('[data-slot="save-state"]');
}

function look(page: Page, name: string | RegExp): Locator {
    return page
        .getByRole('group', { name: 'Choose the default look of your site' })
        .getByRole('radio', { name });
}

function headlineField(page: Page): Locator {
    return page.getByRole('textbox', { name: /^Headline/ });
}

/** Chooses a look by clicking its card, as she would. */
async function choose(page: Page, name: string): Promise<void> {
    await page
        .getByRole('group', { name: 'Choose the default look of your site' })
        .locator('label')
        .filter({ hasText: name })
        .click();
}

function subjectRow(page: Page, name: string): Locator {
    return page
        .getByRole('list', { name: 'Subjects', exact: true })
        .getByRole('listitem')
        .filter({ has: page.getByText(name, { exact: true }) });
}

/** The subjects showing now, in order. */
async function subjectNames(page: Page): Promise<string[]> {
    return page
        .getByRole('list', { name: 'Subjects', exact: true })
        .getByRole('listitem')
        .evaluateAll((items) =>
            items.map((item) => item.querySelector('p')?.textContent ?? ''),
        );
}

async function addSubject(page: Page, name: string): Promise<void> {
    await page.getByLabel('Add a subject').fill(name);
    await page.getByRole('button', { name: 'Add subject' }).click();
}

/** The theme the public sample home page shows, with no ?theme= override. */
async function publicTheme(page: Page): Promise<string | null> {
    const response = await page.request.get('/styleguide/home');
    const html = await response.text();

    return /<html[^>]*data-theme="([^"]+)"/.exec(html)?.[1] ?? null;
}

test.describe('the look, the words and the email', () => {
    test.use({ storageState: signedInAs('administrator') });
    test.describe.configure({ timeout: 120_000 });

    test.beforeEach(({ page: _page }, testInfo) =>
        desktopOnly(testInfo.project.name),
    );

    test('the page opens with links to its parts, grouped by how each is saved', async ({
        page,
    }) => {
        await page.goto(SETTINGS);
        await settle(page);

        const parts = page.getByRole('navigation', { name: 'On this page' });
        await expect(parts).toContainText('Saved with “Save changes”');
        await expect(parts).toContainText('Saved at once');
        await expect(parts.getByRole('link')).toHaveText([
            'The look',
            'Words on the home page',
            'Contact email',
            'Shop',
            'Collections',
            'Subjects',
        ]);

        // A link brings its part into the window and gives it the keyboard;
        // the address does not change, so Back still leaves the page.
        for (const name of ['Collections', 'Shop', 'Subjects']) {
            await parts.getByRole('link', { name, exact: true }).click();
            const heading = page.getByRole('heading', {
                level: 2,
                name,
                exact: true,
            });
            await expect(heading).toBeFocused();
            await expect(heading).toBeInViewport({ ratio: 1 });
        }

        await parts.getByRole('link', { name: 'The look' }).click();
        await expect(page.locator('#site-look')).toBeFocused();
        await expect(page).toHaveURL(/\/studio\/site-settings$/);

        // Where the second way of saving begins is said, between the Save
        // button and the collections.
        const divide = page.locator('[data-slot="settings-saved-at-once"]');
        await expect(divide).toContainText(
            'From here on, changes are saved at once.',
        );
        const order = await page.evaluate(() => {
            const at = (selector: string) =>
                document.querySelector(selector)!.getBoundingClientRect().top +
                window.scrollY;

            return [
                at('[data-slot="action-bar"]'),
                at('[data-slot="settings-saved-at-once"]'),
                at('#collections-heading'),
            ];
        });
        expect(order[0]).toBeLessThan(order[1]);
        expect(order[1]).toBeLessThan(order[2]);

        // How to try a look before choosing it: the site itself, in a new
        // tab, where its own picker is.
        const tryFirst = page.locator('[data-slot="theme-try-first"]');
        await expect(tryFirst).toContainText(
            'It changes the look for you alone, in this browser.',
        );
        const site = tryFirst.getByRole('link', { name: /open your site/ });
        await expect(site).toHaveAttribute('href', '/');
        await expect(site).toHaveAttribute('target', '_blank');
    });

    test('a look is chosen with its picture and changes nothing until Save, then the public site uses it', async ({
        page,
    }) => {
        const problems = watchForProblems(page);

        await page.goto(SETTINGS);
        await settle(page);

        await expect(
            page.getByRole('heading', { level: 1, name: 'Site settings' }),
        ).toBeVisible();

        // Five large choices, each with its name and a picture, on Morning Mist & Spruce.
        const group = page.getByRole('group', {
            name: 'Choose the default look of your site',
        });
        await expect(group.getByRole('radio')).toHaveCount(5);
        await expect(group.getByRole('img')).toHaveCount(0); // pictures are decoration
        await expect(group.locator('img')).toHaveCount(5);
        await expect(look(page, /Morning Mist & Spruce/)).toBeChecked();
        await expect(group.getByText('Default on your site now')).toHaveCount(
            1,
        );
        await expect(save(page)).toBeDisabled();
        await expect(saveState(page)).toContainText('Saved');

        // The sample pages open in a new tab, in the look chosen.
        const preview = page.getByRole('link', {
            name: /See it on the site with the Blue Hour & Deep Pines look/,
        });
        await expect(preview).toHaveAttribute('target', '_blank');
        await expect(preview).toHaveAttribute(
            'href',
            /\/styleguide\/home\?theme=blue-hour$/,
        );

        // Choose, by clicking the card: nothing is saved yet.
        await choose(page, 'Blue Hour & Deep Pines');
        await expect(look(page, /Blue Hour & Deep Pines/)).toBeChecked();
        await expect(saveState(page)).toContainText('Not saved yet');
        await expect(save(page)).toBeEnabled();
        expect(await publicTheme(page)).toBe('morning-mist');

        await save(page).click();

        await expect(
            page.getByText('Your site settings are saved.'),
        ).toBeVisible();
        await expect(saveState(page)).toContainText(/Saved\s+at \d/);
        await expect(save(page)).toBeDisabled();

        // Now the public pages use it with no override at all.
        expect(await publicTheme(page)).toBe('blue-hour');
        await page.goto('/styleguide/home');
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'blue-hour',
        );
        await expect(page.locator('html')).toHaveAttribute(
            'data-scheme',
            'dark',
        );

        // A preview link still shows another look, without saving it.
        await page.goto('/styleguide/home?theme=birch-shore');
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            'birch-shore',
        );
        expect(await publicTheme(page)).toBe('blue-hour');

        // The screen remembers it, and the studio itself stays neutral.
        await page.goto(SETTINGS);
        await expect(look(page, /Blue Hour & Deep Pines/)).toBeChecked();
        await expect(
            page.getByRole('group', {
                name: 'Choose the default look of your site',
            }),
        ).toContainText('Default on your site now');
        await expect(page.locator('html')).not.toHaveAttribute(
            'data-theme',
            /.+/,
        );

        expect(problems).toEqual([]);
    });

    test('the words and the email are kept, and mistakes are explained without losing what was typed', async ({
        page,
    }) => {
        await page.goto(SETTINGS);
        await settle(page);

        const headline = headlineField(page);
        const words = page.getByLabel('A few words under the headline');
        const email = page.getByLabel('Your email address for messages');
        // What the address is for, as it is now: order and request emails are sent.
        await expect(
            page.getByText('Questions about your work, and the emails'),
        ).toHaveText(
            'Questions about your work, and the emails that tell you about orders and requests, are sent to this address.',
        );
        await expect(page.getByText('Nothing is sent to it yet')).toHaveCount(
            0,
        );

        // The headline suggestion follows the look chosen here, before saving.
        await expect(
            page.getByText('Leave it empty to use the headline'),
        ).toContainText('Stillness, painted on stone');
        await expect(headline).toHaveAttribute(
            'placeholder',
            'Stillness, painted on stone',
        );
        await choose(page, 'Blue Hour & Deep Pines');
        await expect(headline).toHaveAttribute(
            'placeholder',
            'Where the evening light lingers',
        );
        await choose(page, 'Meadow & River Stone');
        await expect(headline).toHaveAttribute(
            'placeholder',
            'Small wild worlds, painted on stone',
        );

        // The email's hint says what it is for.
        await expect(email).toHaveAccessibleDescription(
            /emails that tell you about orders and requests, are sent to this address/,
        );

        // Not an email: the server refuses in plain words, the
        // screen keeps everything typed and says it could not save.
        // The field itself stops at the limit, so more cannot be typed.
        await headline.fill('x'.repeat(101));
        await expect(headline).toHaveValue('x'.repeat(100));
        await words.fill('A few\nwords.');
        await email.fill('not an email');
        await save(page).click();

        await expect(
            page.getByText('That doesn’t look like an email address.'),
        ).toBeVisible();
        await expect(saveState(page)).toContainText('Couldn’t save');
        await expect(email).toHaveAttribute('aria-invalid', 'true');
        await expect(email).toBeFocused();
        await expect(words).toHaveValue('A few\nwords.');
        await expect(look(page, /Meadow & River Stone/)).toBeChecked();

        // Put right and save.
        await headline.fill('  Little worlds  ');
        await email.fill('studio@example.com');
        await save(page).click();

        await expect(
            page.getByText('Your site settings are saved.'),
        ).toBeVisible();
        // The screen shows what was kept: spaces tidied.
        await expect(headline).toHaveValue('Little worlds');
        await expect(saveState(page)).toContainText(/Saved\s+at \d/);

        await page.reload();
        await expect(headline).toHaveValue('Little worlds');
        await expect(words).toHaveValue('A few\nwords.');
        await expect(email).toHaveValue('studio@example.com');
        await expect(look(page, /Meadow & River Stone/)).toBeChecked();

        // Emptying the headline goes back to the look's own.
        await headline.fill('');
        await save(page).click();
        await expect(
            page.getByText('Your site settings are saved.'),
        ).toBeVisible();
        await page.reload();
        await expect(headline).toHaveValue('');
    });

    test('every change is on the activity screen, by name and without the words or the address', async ({
        page,
    }) => {
        await page.goto(SETTINGS);
        await choose(page, 'Blue Hour & Deep Pines');
        await headlineField(page).fill('A private headline');
        await page
            .getByLabel('Your email address for messages')
            .fill('private-address@example.com');
        await save(page).click();
        await expect(
            page.getByText('Your site settings are saved.'),
        ).toBeVisible();

        await page.goto('/studio/activity?action=settings_changed');
        const latest = page
            .getByRole('list', { name: 'Changes' })
            .getByRole('listitem')
            .first();

        await expect(latest).toContainText('Changed site settings');
        await expect(latest).toContainText(
            'Theme: Morning Mist & Spruce to Blue Hour & Deep Pines; Home headline changed; Contact email changed',
        );
        await expect(latest).toContainText(account('administrator').name);
        await expect(latest).toContainText(/Today at \d/);
        await expect(page.getByText('A private headline')).toHaveCount(0);
        await expect(page.getByText('private-address@example.com')).toHaveCount(
            0,
        );
    });
});

function collectionRow(page: Page, name: string): Locator {
    return page
        .getByRole('list', { name: 'Collections', exact: true })
        .getByRole('listitem')
        .filter({ has: page.getByText(name, { exact: true }) });
}

/** The collections showing now, in order. */
async function collectionNames(page: Page): Promise<string[]> {
    return page
        .getByRole('list', { name: 'Collections', exact: true })
        .getByRole('listitem')
        .evaluateAll((items) =>
            items.map((item) => item.querySelector('p')?.textContent ?? ''),
        );
}

function collectionsSection(page: Page): Locator {
    return page.getByRole('region', { name: 'Collections', exact: true });
}

async function addCollection(
    page: Page,
    name: string,
    singular = '',
): Promise<void> {
    const section = collectionsSection(page);

    await section.getByRole('textbox', { name: /^Name/ }).fill(name);
    await section
        .getByRole('textbox', { name: /^What one piece is called/ })
        .fill(singular);
    await section.getByRole('button', { name: 'Add collection' }).click();
}

/** Removes a collection through its question. */
async function removeCollection(page: Page, name: string): Promise<void> {
    await page.getByRole('button', { name: `Remove ${name}` }).click();
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Remove collection' })
        .click();
    // The question closes once it is done; behind it the list is hidden.
    await expect(page.getByRole('alertdialog')).toHaveCount(0);
    await expect(collectionRow(page, name)).toHaveCount(0);
}

test.describe('collections', () => {
    test.use({ storageState: signedInAs('administrator') });
    test.describe.configure({ timeout: 120_000 });

    test.beforeEach(({ page: _page }, testInfo) =>
        desktopOnly(testInfo.project.name),
    );

    test('a collection is added, renamed and moved, and duplicates are refused', async ({
        page,
    }, testInfo) => {
        const problems = watchForProblems(page);
        const first = uniqueTitle(testInfo, 'Murals');
        const second = uniqueTitle(testInfo, 'Cards');
        const renamed = uniqueTitle(testInfo, 'Wall paintings');

        await page.goto(SETTINGS);
        await settle(page);

        // The starting collections, each saying how many pieces are in it
        // and what one of them is called.
        const before = await collectionNames(page);
        expect(before.slice(0, 3)).toEqual([
            'Stones',
            'Painted objects',
            'Paintings and drawings',
        ]);
        await expect(collectionRow(page, 'Stones')).toContainText(
            'one is called “Stone”',
        );

        await addCollection(page, first, 'Mural');
        await expect(
            page.getByText(`“${first}” is added to your collections.`),
        ).toBeVisible();
        await expect(collectionRow(page, first)).toContainText(
            'No pieces yet · one is called “Mural”',
        );
        await expect(
            collectionsSection(page).getByRole('textbox', { name: /^Name/ }),
        ).toHaveValue('');
        // Left empty, the word for one piece is the name.
        await addCollection(page, second);
        await expect(collectionRow(page, second)).toContainText(
            `one is called “${second}”`,
        );
        expect((await collectionNames(page)).slice(-2)).toEqual([
            first,
            second,
        ]);

        // Collections save at once: the page is not "unsaved".
        await expect(save(page)).toBeDisabled();

        // The same name again, whatever its case, is refused in words.
        await addCollection(page, `  ${first.toUpperCase()} `);
        await expect(
            page.getByText(`You already have a collection called “${first}”.`),
        ).toBeVisible();
        expect(
            (await collectionNames(page)).filter((name) => name === first),
        ).toHaveLength(1);

        // Moved by keyboard: the focus stays on the button that moved it.
        const up = page.getByRole('button', { name: `Move up: ${second}` });
        await up.focus();
        await page.keyboard.press('Enter');
        await expect
            .poll(async () => (await collectionNames(page)).slice(-2))
            .toEqual([second, first]);
        await expect(up).toBeFocused();
        await page
            .getByRole('button', { name: `Move down: ${second}` })
            .click();
        await expect
            .poll(async () => (await collectionNames(page)).slice(-2))
            .toEqual([first, second]);

        // Renamed, with what one piece is called; Escape leaves it alone.
        await page.getByRole('button', { name: `Rename ${first}` }).click();
        const name = page.getByLabel(`New name for ${first}`);
        await expect(name).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(collectionRow(page, first)).toBeVisible();

        await page.getByRole('button', { name: `Rename ${first}` }).click();
        await page.getByLabel(`New name for ${first}`).fill(second);
        await page
            .getByRole('button', { name: 'Save', exact: true })
            .last()
            .click();
        await expect(
            page.getByText(`You already have a collection called “${second}”.`),
        ).toBeVisible();
        await page.getByLabel(`New name for ${first}`).fill(renamed);
        await collectionRow(page, first)
            .getByRole('textbox', { name: /^What one piece is called/ })
            .fill('Wall painting');
        await page.keyboard.press('Enter');
        await expect(collectionRow(page, renamed)).toContainText(
            'one is called “Wall painting”',
        );
        await expect(collectionRow(page, first)).toHaveCount(0);

        // Tidy up: remove both (they stay under Removed collections).
        for (const added of [renamed, second]) {
            await removeCollection(page, added);
        }

        await expect.poll(() => collectionNames(page)).toEqual(before);
        expect(problems).toEqual([]);
    });

    test('removing a collection says what becomes of its pieces, keeps them, and can be undone', async ({
        page,
        request,
    }, testInfo) => {
        const problems = watchForProblems(page);
        const name = uniqueTitle(testInfo, 'Painted furniture');
        const piece = await createPiece(request, {
            title: uniqueTitle(testInfo, 'Blue chair'),
        });

        await page.goto(SETTINGS);
        await settle(page);
        await addCollection(page, name, 'Chair');
        await expect(collectionRow(page, name)).toBeVisible();
        const places = await collectionNames(page);

        // The piece goes into the new collection (a draft saves itself).
        await page.goto(editUrl(piece.id));
        await page
            .getByRole('group', { name: 'Collection' })
            .getByRole('radio', { name, exact: true })
            .check();
        await expect(page.locator('[data-slot="save-state"]')).toHaveAttribute(
            'data-status',
            'saved',
            { timeout: 20_000 },
        );

        await page.goto(SETTINGS);
        await settle(page);
        await expect(collectionRow(page, name)).toContainText('1 piece');

        // Remove asks first, in words, with the safe choice focused.
        await page.getByRole('button', { name: `Remove ${name}` }).click();
        const dialog = page.getByRole('alertdialog');
        await expect(dialog).toContainText(`Remove “${name}”?`);
        await expect(dialog).toContainText(
            '1 piece is in it. It stays in your gallery and in your studio, without a collection, until you bring this collection back or give the piece another one. Nothing is deleted.',
        );
        await expect(
            dialog.getByRole('button', { name: 'Keep it' }),
        ).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(collectionRow(page, name)).toBeVisible();

        await removeCollection(page, name);
        const message = page.locator('[data-slot="undo-message"]');
        await expect(message).toContainText(
            `“${name}” was removed from your collections. Its pieces are kept, and are back in it if you undo this.`,
        );
        await message
            .getByRole('button', { name: 'Close this message' })
            .click();
        const removed = page.getByRole('list', {
            name: 'Removed collections',
            exact: true,
        });
        await expect(removed).toContainText(name);
        await expect(removed).toContainText('1 piece');

        // The piece still opens and saves; it says where it stands, and
        // the removed collection is not a choice.
        await page.goto(editUrl(piece.id));
        const collection = page.getByRole('group', { name: 'Collection' });
        await expect(
            collection.locator('[data-slot="removed-collection"]'),
        ).toContainText(`This piece is in “${name}”`);
        await expect(
            collection.getByRole('radio', { name, exact: true }),
        ).toHaveCount(0);
        await page
            .getByRole('textbox', { name: /^A sentence about it/ })
            .fill('Still here.');
        await expect(page.locator('[data-slot="save-state"]')).toHaveAttribute(
            'data-status',
            'saved',
            { timeout: 20_000 },
        );
        await expect(
            collection.locator('[data-slot="removed-collection"]'),
        ).toBeVisible();

        // Adding the same name offers the removed one back, pieces and all.
        await page.goto(SETTINGS);
        await settle(page);
        await addCollection(page, name.toLowerCase());
        await expect(
            page.getByText(
                `“${name}” was removed earlier. You can bring it back instead.`,
            ),
        ).toBeVisible();
        await page.getByRole('button', { name: 'Bring it back' }).click();
        await expect(collectionRow(page, name)).toContainText('1 piece');
        expect(await collectionNames(page)).toEqual(places);

        await page.goto(editUrl(piece.id));
        await expect(
            page
                .getByRole('group', { name: 'Collection' })
                .getByRole('radio', { name, exact: true }),
        ).toBeChecked();

        // Tidy up: undo from the message works too; then leave it removed.
        await page.goto(SETTINGS);
        await settle(page);
        await removeCollection(page, name);
        await message.getByRole('button', { name: 'Undo' }).click();
        await expect(collectionRow(page, name)).toBeVisible();
        await removeCollection(page, name);

        expect(problems).toEqual([]);
    });
});

test.describe('subjects', () => {
    test.use({ storageState: signedInAs('administrator') });
    test.describe.configure({ timeout: 120_000 });

    test.beforeEach(({ page: _page }, testInfo) =>
        desktopOnly(testInfo.project.name),
    );

    test('a subject is added, renamed and moved, and duplicates are refused', async ({
        page,
    }, testInfo) => {
        const problems = watchForProblems(page);
        const first = uniqueTitle(testInfo, 'Birds');
        const second = uniqueTitle(testInfo, 'Bees');
        const renamed = uniqueTitle(testInfo, 'Insects');

        await page.goto(SETTINGS);
        await settle(page);

        // The first four starting subjects, each saying how many pieces use it.
        const before = await subjectNames(page);
        expect(before.slice(0, 4)).toEqual([
            'Landscapes',
            'Wildlife',
            'Animals and Pets',
            'Whimsy',
        ]);
        await expect(subjectRow(page, 'Landscapes')).toContainText('pieces');

        // Add: it goes to the end and says no piece uses it yet.
        await addSubject(page, first);
        await expect(
            page.getByText(`“${first}” is added to your subjects.`),
        ).toBeVisible();
        await expect(subjectRow(page, first)).toContainText('No pieces yet');
        await expect(page.getByLabel('Add a subject')).toHaveValue('');
        await addSubject(page, second);
        await expect(subjectRow(page, second)).toBeVisible();
        expect((await subjectNames(page)).slice(-2)).toEqual([first, second]);

        // Subjects save at once: no Save is needed, and the page is not "unsaved".
        await expect(saveState(page)).toContainText('Saved');

        // The same name again, in other case and spacing, is refused.
        await addSubject(page, `  ${first.toUpperCase()} `);
        await expect(
            page.getByText(`You already have a subject called “${first}”.`),
        ).toBeVisible();
        await expect(page.getByLabel('Add a subject')).toHaveAttribute(
            'aria-invalid',
            'true',
        );
        expect(
            (await subjectNames(page)).filter((n) => n === first),
        ).toHaveLength(1);

        // Move the second above the first, and back; the ends are disabled.
        await page.getByRole('button', { name: `Move up: ${second}` }).click();
        await expect
            .poll(async () => (await subjectNames(page)).slice(-2))
            .toEqual([second, first]);
        // The keyboard stays on the button that was used.
        await expect(
            page.getByRole('button', { name: `Move up: ${second}` }),
        ).toBeFocused();
        await expect(
            page.getByRole('button', { name: `Move down: ${first}` }),
        ).toBeDisabled();
        await expect(
            page.getByRole('button', { name: 'Move up: Landscapes' }),
        ).toBeDisabled();
        await page
            .getByRole('button', { name: `Move down: ${second}` })
            .click();
        await expect
            .poll(async () => (await subjectNames(page)).slice(-2))
            .toEqual([first, second]);

        // Rename: the field opens on the name; Cancel changes nothing.
        await page.getByRole('button', { name: `Rename ${first}` }).click();
        const rename = page.getByLabel(`New name for ${first}`);
        await expect(rename).toBeFocused();
        await expect(rename).toHaveValue(first);
        await page.getByRole('button', { name: 'Cancel' }).click();
        await expect(subjectRow(page, first)).toBeVisible();

        // Renaming to a name in use is refused, in words, inside the row.
        await page.getByRole('button', { name: `Rename ${first}` }).click();
        await page.getByLabel(`New name for ${first}`).fill(second);
        await page.getByRole('button', { name: 'Save name' }).click();
        await expect(
            page.getByText(`You already have a subject called “${second}”.`),
        ).toBeVisible();

        await page.getByLabel(`New name for ${first}`).fill(renamed);
        await page.getByRole('button', { name: 'Save name' }).click();
        await expect(page.getByText(`Renamed to “${renamed}”.`)).toBeVisible();
        await expect(subjectRow(page, renamed)).toBeVisible();
        await expect(subjectRow(page, first)).toHaveCount(0);
        // It kept its place.
        expect((await subjectNames(page)).slice(-2)).toEqual([renamed, second]);

        // It all survives a reload.
        await page.reload();
        expect((await subjectNames(page)).slice(-2)).toEqual([renamed, second]);

        // Tidy up: remove both (they stay under Removed subjects).
        for (const name of [renamed, second]) {
            await page.getByRole('button', { name: `Remove ${name}` }).click();
            await expect(subjectRow(page, name)).toHaveCount(0);
        }

        expect(problems).toEqual([]);
    });

    test('removing a subject can be undone, and a removed one can always be brought back', async ({
        page,
    }, testInfo) => {
        const name = uniqueTitle(testInfo, 'Seascapes');

        await page.goto(SETTINGS);
        await settle(page);
        await addSubject(page, name);
        await expect(subjectRow(page, name)).toBeVisible();
        const places = await subjectNames(page);

        // Remove, then Undo from the message: back in the same place.
        await page.getByRole('button', { name: `Remove ${name}` }).click();
        await expect(subjectRow(page, name)).toHaveCount(0);
        const message = page.locator('[data-slot="undo-message"]');
        await expect(message).toContainText(
            `“${name}” was removed from your subjects.`,
        );
        await message.getByRole('button', { name: 'Undo' }).click();
        await expect(subjectRow(page, name)).toBeVisible();
        expect(await subjectNames(page)).toEqual(places);

        // Remove again and let the message go: it waits under Removed subjects.
        await page.getByRole('button', { name: `Remove ${name}` }).click();
        await expect(subjectRow(page, name)).toHaveCount(0);
        await message
            .getByRole('button', { name: 'Close this message' })
            .click();
        const removed = page.getByRole('list', {
            name: 'Removed subjects',
            exact: true,
        });
        await expect(removed).toContainText(name);

        // Adding the same name offers to bring the removed one back instead.
        await addSubject(page, name.toLowerCase());
        await expect(
            page.getByText(
                `“${name}” was removed earlier. You can bring it back instead.`,
            ),
        ).toBeVisible();
        expect(await subjectNames(page)).not.toContain(name);
        await page.getByRole('button', { name: 'Bring it back' }).click();
        await expect(subjectRow(page, name)).toBeVisible();
        await expect(removed.getByText(name)).toHaveCount(0);
        await expect(page.getByLabel('Add a subject')).toHaveValue('');

        // Remove for the last time, and bring it back from the list.
        await page.getByRole('button', { name: `Remove ${name}` }).click();
        await page.getByRole('button', { name: `Bring back ${name}` }).click();
        await expect(subjectRow(page, name)).toBeVisible();

        await page.getByRole('button', { name: `Remove ${name}` }).click();
    });

    test('the activity screen lists a subject change just made, linked to Site settings', async ({
        page,
    }, testInfo) => {
        const name = uniqueTitle(testInfo, 'Mountains');

        await page.goto(SETTINGS);
        await addSubject(page, name);
        await expect(subjectRow(page, name)).toBeVisible();

        await page.goto('/studio/activity');
        const entry = page
            .getByRole('list', { name: 'Changes' })
            .getByRole('listitem')
            .filter({ hasText: `Subjects: added “${name}”` });

        await expect(entry).toHaveCount(1);
        await expect(entry).toContainText('Changed site settings');
        await expect(entry).toContainText(account('administrator').name);
        await expect(entry).toContainText(/Today at \d/);

        // The whole row leads to the screen where it happened.
        await entry.getByRole('link').click();
        await expect(page).toHaveURL(/\/studio\/site-settings$/);

        await page.getByRole('button', { name: `Remove ${name}` }).click();
    });
});

test.describe('leaving with changes that are not saved', () => {
    test.use({ storageState: signedInAs('administrator') });

    test.beforeEach(({ page: _page }, testInfo) =>
        desktopOnly(testInfo.project.name),
    );

    test('the menu asks first; staying keeps the changes and leaving drops them', async ({
        page,
    }) => {
        await page.goto(SETTINGS);
        await settle(page);

        // Nothing changed: leaving is free.
        await page
            .getByRole('link', { name: 'Pages', exact: true })
            .first()
            .click();
        await expect(page).toHaveURL(/\/studio\/pages$/);

        await page.goto(SETTINGS);
        await choose(page, 'Birch Shore & Quiet Water');
        await headlineField(page).fill('Typed but not saved');

        await page
            .getByRole('link', { name: 'Pages', exact: true })
            .first()
            .click();
        const question = page.getByRole('alertdialog', {
            name: 'Your changes aren’t saved yet.',
        });
        await expect(question).toBeVisible();
        await expect(question).toContainText('Your site stays as it is.');
        // The safe answer has the keyboard.
        await expect(
            question.getByRole('button', { name: 'Stay on this page' }),
        ).toBeFocused();

        await question
            .getByRole('button', { name: 'Stay on this page' })
            .click();
        await expect(question).toBeHidden();
        await expect(page).toHaveURL(/\/studio\/site-settings$/);
        await expect(headlineField(page)).toHaveValue('Typed but not saved');
        await expect(look(page, /Birch Shore & Quiet Water/)).toBeChecked();

        // Saving the same screen's subjects is not leaving: no question.
        // Leave for real.
        await page
            .getByRole('link', { name: 'Pages', exact: true })
            .first()
            .click();
        await question
            .getByRole('button', { name: 'Leave without saving' })
            .click();
        await expect(page).toHaveURL(/\/studio\/pages$/);

        // Nothing was saved.
        expect(await publicTheme(page)).not.toBe('birch-shore');
        await page.goto(SETTINGS);
        await expect(headlineField(page)).toHaveValue('');
    });

    test('the Back button asks too, and so does signing out', async ({
        page,
    }) => {
        // Arrive by the menu, so Back is a step between two studio screens
        // of one page (a full page load could only get the browser's own question).
        await page.goto('/studio/pages');
        await page
            .getByRole('link', { name: 'Site settings', exact: true })
            .first()
            .click();
        await expect(page).toHaveURL(/\/studio\/site-settings$/);
        await headlineField(page).fill('Typed but not saved');

        // As the save-queue's own test does: a step back inside the page.
        await page.evaluate(() => window.history.back());
        const question = page.getByRole('alertdialog', {
            name: 'Your changes aren’t saved yet.',
        });
        await expect(question).toBeVisible();
        await expect(page).toHaveURL(/\/studio\/site-settings$/);
        await question
            .getByRole('button', { name: 'Stay on this page' })
            .click();
        await expect(headlineField(page)).toHaveValue('Typed but not saved');

        // Signing out is a way of leaving. (The menu's Sign out must not
        // actually run in this shared session, so only the question is checked.)
        await page
            .getByRole('button', { name: /Sign out|Log out/ })
            .first()
            .click();
        await expect(question).toBeVisible();
        await question
            .getByRole('button', { name: 'Stay on this page' })
            .click();
        await expect(page).toHaveURL(/\/studio\/site-settings$/);
    });
});

test.describe('who can reach it', () => {
    test.use({ storageState: signedInAs('editor') });

    test('an editor cannot open Site settings or Activity, or change anything there', async ({
        page,
    }, testInfo) => {
        desktopOnly(testInfo.project.name);

        for (const path of [SETTINGS, '/studio/activity']) {
            const response = await page.goto(path);

            expect(response?.status(), path).toBe(403);
        }

        // Nor by sending the requests directly.
        const csrf = (await page.context().cookies()).find(
            (cookie) => cookie.name === 'XSRF-TOKEN',
        );
        const headers = {
            'X-XSRF-TOKEN': decodeURIComponent(csrf?.value ?? ''),
            Accept: 'application/json',
        };

        expect(
            (
                await page.request.put(SETTINGS, {
                    headers,
                    data: { theme: 'blue-hour' },
                })
            ).status(),
        ).toBe(403);
        expect(
            (
                await page.request.post(`${SETTINGS}/subjects`, {
                    headers,
                    data: { name: 'Sneaky' },
                })
            ).status(),
        ).toBe(403);
    });
});
