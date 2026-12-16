import type { APIRequestContext, Locator, Page } from '@playwright/test';
import { expect } from '@playwright/test';
import {
    dragPhoto,
    editUrl,
    photoTiles,
    saveState,
    tileOrder,
} from './artwork-support';
import { signedInAs } from './auth';
import { uniqueTitle } from './saving';
import { test } from './settings-lock';
import { settle, watchForProblems } from './support';

/**
 * What a collection shows on the home page (D-305), chosen in Site settings
 * and from a piece's own editor; and that words in a photograph's tile can
 * be selected without taking the tile along. Each test has a collection of
 * its own, off the home page unless the test shows it there.
 */

type Made = {
    id: number;
    name: string;
    pieces: { id: number; title: string; slug: string }[];
};

async function makeCollection(
    request: APIRequestContext,
    name: string,
): Promise<Made> {
    const response = await request.post('/e2e/fixtures/collections', {
        data: {
            name,
            pieces: [`${name} Ápple`, `${name} Birch`, `${name} Cedar`],
        },
    });
    expect(response.status()).toBe(201);

    return (await response.json()) as Made;
}

const choices = (page: Page, made: Made): Locator =>
    page.getByRole('group', { name: `${made.name} on the home page` });

const flags = (page: Page): Locator =>
    page.locator('[data-slot="piece-flags"]');

test.use({ storageState: signedInAs('administrator') });
test.describe.configure({ timeout: 120_000 });

test.describe('covers', () => {
    let made: Made;

    test.beforeEach(async ({ request }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
        made = await makeCollection(request, uniqueTitle(testInfo, 'Covers'));
    });

    test.afterEach(async ({ request }) => {
        if (made) {
            await request.delete(`/e2e/fixtures/collections/${made.id}`);
        }
    });

    test('a collection is shown on the home page with the cover she chooses', async ({
        page,
    }) => {
        const problems = watchForProblems(page);
        const [first, second, third] = made.pieces;
        const card = page
            .locator('section[aria-labelledby="collections-title"]')
            .getByRole('link', { name: new RegExp(made.name) });
        const picture = async () => {
            await page.goto('/');

            return (await card.locator('img').getAttribute('src'))
                ?.split('/')
                .at(-2);
        };

        await page.goto('/');
        await expect(card).toHaveCount(0);

        await page.goto('/studio/site-settings');
        const own = choices(page, made);
        await expect(own).toContainText(`Cover: ${first.title}`);
        await expect(own).toContainText('None is chosen');
        const shown = own.getByRole('checkbox', { name: 'Show on home page' });
        await expect(shown).not.toBeChecked();
        await shown.click();
        await expect(shown).toBeChecked();
        const before = await picture();

        // The list: the pieces with their pictures, the one chosen marked.
        await page.goto('/studio/site-settings');
        const open = own.getByRole('button', {
            name: `Choose cover of ${made.name}`,
        });
        await open.click();
        const search = page.getByRole('combobox', { name: /Find a piece/ });
        const options = page
            .getByRole('listbox', { name: `Pieces in ${made.name}` })
            .getByRole('option');
        await expect(options).toHaveCount(4);
        await expect(options.locator('img')).toHaveCount(3);
        await expect(options.first()).toHaveAttribute('aria-selected', 'true');
        await expect(search).toBeFocused();

        // Found by a title without its accent, chosen by the keyboard.
        await search.fill('apple');
        await expect(options).toHaveCount(1);
        await search.fill('no such piece');
        await expect(options).toHaveCount(0);
        await search.fill('cedar');
        await search.press('Enter');
        await expect(own).toContainText(`Cover: ${third.title}`);
        await expect(own).toContainText('The chosen cover.');
        await expect(open).toBeFocused();
        const after = await picture();
        expect(after).toBeTruthy();
        expect(after).not.toBe(before);

        // Another by the pointer, then none again.
        await page.goto('/studio/site-settings');
        await open.click();
        await options.filter({ hasText: second.title }).click();
        await expect(own).toContainText(`Cover: ${second.title}`);
        await open.click();
        await expect(options.filter({ hasText: second.title })).toHaveAttribute(
            'aria-selected',
            'true',
        );
        await options.filter({ hasText: 'No choice' }).click();
        await expect(own).toContainText('None is chosen');
        expect(await picture()).toBe(before);

        expect(problems).toEqual([]);
    });

    test('a piece is made the cover from its editor, after a question', async ({
        page,
        context,
    }) => {
        const [first, second] = made.pieces;
        const button = page.getByRole('button', {
            name: 'Make this the collection’s cover',
        });
        const dialog = page.getByRole('alertdialog');

        await page.goto(editUrl(second.id));
        await expect(flags(page)).not.toContainText('Collection cover');

        // Unsaved words stay unsaved through it.
        const title = page.getByRole('textbox', { name: 'Title' });
        await title.fill(`${second.title} changed`);
        const stateBefore = await saveState(page).textContent();

        await button.click();
        await expect(dialog).toContainText('No cover has been chosen');
        await expect(
            dialog.locator('[data-slot="current-cover"]'),
        ).toContainText(first.title);
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(flags(page)).not.toContainText('Collection cover');

        await button.click();
        await dialog.getByRole('button', { name: 'Make it the cover' }).click();
        await expect(flags(page)).toContainText('Collection cover');
        await expect(
            page.getByRole('button', { name: 'The collection’s cover' }),
        ).toBeFocused();
        await expect(
            page.locator('[data-slot="collection-cover-field"]'),
        ).toContainText(`This piece is the cover of “${made.name}”.`);
        await expect(title).toHaveValue(`${second.title} changed`);
        expect(await saveState(page).textContent()).toBe(stateBefore);

        // And they save afterwards as if nothing had been done.
        await page
            .getByRole('button', { name: 'Save changes', exact: true })
            .first()
            .click();
        await expect(saveState(page)).toContainText(/Saved|All changes/i);
        await expect(flags(page)).toContainText('Collection cover');

        // Another piece takes its place: the question shows which, with
        // its picture.
        const other = await context.newPage();
        await other.goto(editUrl(first.id));
        await other
            .getByRole('button', { name: 'Make this the collection’s cover' })
            .click();
        const question = other.getByRole('alertdialog');
        await expect(question).toContainText(
            `Replace the cover of “${made.name}”?`,
        );
        await expect(question).toContainText(`${second.title} changed`);
        const square = question.locator('[data-slot="cover-picture"]');
        await expect(square.locator('img').first()).toBeVisible();
        const box = await square.boundingBox();
        expect(box?.width).toBeCloseTo(box?.height ?? 0, 0);
        await question
            .getByRole('button', { name: 'Replace the cover' })
            .click();
        await expect(flags(other)).toContainText('Collection cover');
        // Moving the cover elsewhere says what becomes of the collection.
        await other.getByRole('radio', { name: 'Stones' }).check();
        await expect(
            other.getByText(
                `the piece that was added first to “${made.name}” becomes its cover`,
            ),
        ).toBeVisible();
        await other.close();

        await page.reload();
        await expect(flags(page)).not.toContainText('Collection cover');
    });

    test('a cover changed meanwhile is not replaced unseen', async ({
        page,
        context,
    }) => {
        const [first, second, third] = made.pieces;
        const name = 'Make this the collection’s cover';

        await page.goto(editUrl(first.id));
        await page.getByRole('button', { name }).click();
        await expect(page.getByRole('alertdialog')).toBeVisible();

        const other = await context.newPage();
        await other.goto(editUrl(second.id));
        await other.getByRole('button', { name }).click();
        await other.getByRole('button', { name: 'Make it the cover' }).click();
        await expect(flags(other)).toContainText('Collection cover');
        await other.close();

        await page.getByRole('button', { name: 'Make it the cover' }).click();
        await expect(
            page.getByText(/changed somewhere else meanwhile/),
        ).toBeVisible();
        await expect(flags(page)).not.toContainText('Collection cover');
        await page.getByRole('button', { name }).click();
        await expect(page.locator('[data-slot="current-cover"]')).toContainText(
            second.title,
        );
        await page.keyboard.press('Escape');

        // A collection only chosen, not saved, is asked to be saved first.
        await page.getByRole('radio', { name: 'Stones' }).check();
        await expect(page.getByRole('button', { name })).toBeDisabled();
        await expect(
            page.getByText('Save the change of collection first.'),
        ).toBeVisible();
        expect(third.id).toBeGreaterThan(0);
    });

    test('words in a photo’s tile are selected without moving the photo', async ({
        page,
    }) => {
        await page.goto(editUrl(made.pieces[0].id));
        const tiles = photoTiles(page);
        await expect(tiles).toHaveCount(2);
        const order = await tileOrder(page);
        const field = tiles
            .nth(0)
            .getByRole('textbox', { name: 'What the photo shows' });
        await field.fill('A heron standing in still water at dawn');
        await field.evaluate((element) =>
            element.scrollIntoView({ block: 'center' }),
        );
        await page.evaluate(() => {
            (window as unknown as { drags: number }).drags = 0;
            document.addEventListener('dragstart', () => {
                (window as unknown as { drags: number }).drags++;
            });
        });
        const drags = () =>
            page.evaluate(() => (window as unknown as { drags: number }).drags);
        const selected = () =>
            field.evaluate((element: HTMLTextAreaElement) =>
                element.value.slice(
                    element.selectionStart,
                    element.selectionEnd,
                ),
            );
        const box = await field.boundingBox();
        const next = await tiles.nth(1).boundingBox();

        if (!box || !next) {
            throw new Error('No field');
        }

        // From the words out over the other photo, and let go there.
        const line = box.y + 18;
        await page.mouse.move(box.x + 30, line);
        await page.mouse.down();
        await page.mouse.move(box.x + 120, line, { steps: 8 });
        expect((await selected()).length).toBeGreaterThan(3);
        await page.mouse.move(next.x + 60, next.y + 60, { steps: 12 });
        await page.mouse.up();
        expect((await selected()).length).toBeGreaterThan(3);
        expect(await drags()).toBe(0);
        expect(await tileOrder(page)).toEqual(order);

        // Nor from the blank end of the line back over the words, which
        // took the tile in every browser before.
        // (Pressed once first: words still selected are carried off by the
        // browser as words, which is right.)
        await page.mouse.click(box.x + 30, line);
        await page.mouse.move(box.x + box.width - 30, line);
        await page.mouse.down();
        await page.mouse.move(box.x + 60, line, { steps: 12 });
        await page.mouse.up();
        expect((await selected()).length).toBeGreaterThan(3);
        expect(await drags()).toBe(0);
        expect(await tileOrder(page)).toEqual(order);

        // A click puts the caret there, and typing goes in at it.
        await field.click({ position: { x: 5, y: 18 } });
        await page.keyboard.press('Home');
        await page.keyboard.type('See: ');
        await expect(field).toHaveValue(
            'See: A heron standing in still water at dawn',
        );

        // Nor do the buttons carry the tile off.
        const button = tiles.nth(0).getByRole('button').first();
        await button.scrollIntoViewIfNeeded();
        const press = await button.boundingBox();

        if (press) {
            await page.mouse.move(press.x + 8, press.y + 8);
            await page.mouse.down();
            await page.mouse.move(press.x + 160, press.y + 60, { steps: 8 });
            await page.mouse.up();
        }

        expect(await drags()).toBe(0);
        expect(await tileOrder(page)).toEqual(order);

        // Anywhere else on the tile still takes it.
        await dragPhoto(page, 0, 1);
        expect(await drags()).toBe(1);
        expect(await tileOrder(page)).toEqual([...order].reverse());
    });
});

test('the choices fit the screen, the list of pieces included', async ({
    page,
    request,
}, testInfo) => {
    const made = await makeCollection(request, uniqueTitle(testInfo, 'Fits'));

    try {
        await page.goto('/studio/site-settings');
        await settle(page);
        await choices(page, made)
            .getByRole('button', { name: /^Choose cover/ })
            .click();
        const list = page.locator('[data-slot="cover-picker"]');
        await expect(list.getByRole('option')).toHaveCount(4);
        const box = await list.boundingBox();
        const viewport = page.viewportSize();
        expect(box?.x).toBeGreaterThanOrEqual(0);
        expect((box?.x ?? 0) + (box?.width ?? 0)).toBeLessThanOrEqual(
            viewport?.width ?? 0,
        );
        expect((box?.y ?? 0) + (box?.height ?? 0)).toBeLessThanOrEqual(
            viewport?.height ?? 0,
        );
        await page.keyboard.press('Escape');
        await expect(list).toHaveCount(0);
    } finally {
        await request.delete(`/e2e/fixtures/collections/${made.id}`);
    }
});
