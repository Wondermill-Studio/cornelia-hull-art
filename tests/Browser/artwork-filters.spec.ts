import type { Page } from '@playwright/test';
import { expect } from '@playwright/test';
import { createPiece, editUrl, saveState } from './artwork-support';
import { signedInAs, test } from './auth';
import { uniqueTitle } from './saving';
import { watchForProblems } from './support';

/**
 * The Artwork list's four filters (status, collection, subject, purchasing):
 * small menus, the gallery's own (FilterMenu) in the studio's size. Each
 * choice is a link, so the filtered list has an address; they combine with
 * each other and with the search, and "Clear filters" is the way out.
 *
 * Every test finds its own pieces by a name of its own, so the rest of the
 * catalog does not matter.
 */
test.use({ storageState: signedInAs('editor') });
test.describe.configure({ timeout: 120_000 });

function filter(page: Page, name: string) {
    return page
        .getByRole('group', { name: 'Show' })
        .getByRole('button', { name: new RegExp(`^${name}:`) });
}

async function choose(page: Page, name: string, choice: RegExp) {
    await filter(page, name).click();
    await page.getByRole('menuitemradio', { name: choice }).click();
}

function rows(page: Page) {
    return page.getByRole('list', { name: /^Pieces/ }).getByRole('listitem');
}

test('the list is narrowed by status, collection and purchasing together, with the search, and cleared', async ({
    page,
    request,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
    // Moving a piece to the trash lands on the whole list, every other
    // test's pieces included, and the test goes straight on to another
    // address: the list's small pictures still on their way are cancelled
    // by that page load, as a font is. A picture cancelled with no page
    // load to explain it, or refused, is still a problem.
    const problems = watchForProblems(page, { leftBehind: ['font', 'image'] });
    const word = uniqueTitle(testInfo, 'Filtered');
    const plain = await createPiece(request, { title: `${word} plain` });
    const selling = await createPiece(request, { title: `${word} selling` });
    const onSite = await createPiece(request, {
        title: `${word} on site`,
        status: 'published',
    });

    // One of the drafts is put up for sale (a draft saves itself).
    await page.goto(editUrl(selling.id));
    await page.getByRole('radio', { name: 'For sale', exact: true }).check();
    await page.getByRole('textbox', { name: /^Price/ }).fill('64');
    await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
        timeout: 20_000,
    });

    await page.goto(`/studio/artwork?search=${encodeURIComponent(word)}`);
    await expect(rows(page)).toHaveCount(3);

    // Each menu is a named button; open, it lists its choices with counts
    // and marks the one chosen.
    await expect(filter(page, 'Status')).toHaveAccessibleName('Status: All');
    await filter(page, 'Status').click();
    const menu = page.getByRole('menu');
    await expect(
        menu.getByRole('menuitemradio', { name: /^All/ }),
    ).toHaveAttribute('aria-checked', 'true');
    await expect(menu.getByRole('menuitemradio')).toHaveText([
        /^All\s*3$/,
        /^Drafts\s*2$/,
        /^On the site\s*1$/,
        /^Hidden\s*0$/,
        /^Trash\s*0$/,
    ]);

    // By keyboard: arrow to Drafts and choose it. The open menu takes the
    // focus a moment after it is drawn; an arrow pressed before that is
    // lost, and Enter then chooses "All".
    await expect(menu).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/state=draft/);
    await expect(page).toHaveURL(/search=/);
    await expect(rows(page)).toHaveCount(2);
    await expect(filter(page, 'Status')).toHaveAccessibleName('Status: Drafts');
    await expect(filter(page, 'Status')).toContainText('Drafts');

    // With purchasing: one piece, and both filters in the address.
    await filter(page, 'Purchasing').click();
    await expect(page.getByRole('menuitemradio')).toHaveText([
        /^All\s*2$/,
        /^For sale\s*1$/,
        /^Has prints\s*0$/,
    ]);
    await page.getByRole('menuitemradio', { name: /^For sale/ }).click();
    await expect(page).toHaveURL(/state=draft/);
    await expect(page).toHaveURL(/purchase=for-sale/);
    await expect(rows(page)).toHaveCount(1);
    await expect(rows(page)).toContainText(`${word} selling`);
    await expect(rows(page)).toContainText('Available · $64');

    // And a collection: all three are in the first one.
    await choose(page, 'Collection', /^Stones/);
    await expect(page).toHaveURL(/collection=stones/);
    await expect(rows(page)).toHaveCount(1);

    // Nothing fits: said in words, with the way out.
    await choose(page, 'Purchasing', /^Has prints/);
    await expect(
        page.getByRole('heading', { name: 'Nothing matches' }),
    ).toBeVisible();
    await expect(page.getByRole('main')).toContainText(
        `No piece here has “${word}” in its title and fits the filters you chose.`,
    );

    // "Clear filters" keeps the search and drops the rest.
    await page.getByRole('link', { name: 'Clear filters' }).click();
    await expect(page).not.toHaveURL(/state=|purchase=|collection=/);
    await expect(page).toHaveURL(/search=/);
    await expect(rows(page)).toHaveCount(3);
    await expect(page.getByRole('link', { name: 'Clear filters' })).toHaveCount(
        0,
    );

    // The Trash is a place of its own, and takes the other filters too.
    await page.goto(editUrl(plain.id));
    await page.getByRole('button', { name: 'Move to trash' }).click();
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Move to trash' })
        .click();
    await expect(page).toHaveURL(/\/studio\/artwork$/);
    await page.goto(`/studio/artwork?search=${encodeURIComponent(word)}`);
    await expect(rows(page)).toHaveCount(2);
    await choose(page, 'Status', /^Trash\s*1/);
    await expect(page.locator('[data-slot="trash-note"]')).toBeVisible();
    await expect(rows(page)).toHaveCount(1);
    await expect(
        page.getByRole('button', { name: `Restore ${word} plain` }),
    ).toBeVisible();
    await choose(page, 'Purchasing', /^For sale/);
    await expect(page.getByRole('main')).toContainText(
        `No piece in the trash has “${word}” in its title and fits the filters you chose.`,
    );
    await page
        .getByRole('button', { name: 'Clear filters and show all pieces' })
        .click();
    await expect(page).toHaveURL(/\/studio\/artwork$/);

    expect(onSite.id).toBeGreaterThan(0);
    expect(problems).toEqual([]);
});

test('the filters fit, and can be reached, at every width', async ({
    page,
}) => {
    const problems = watchForProblems(page);

    await page.goto('/studio/artwork?state=draft&purchase=for-sale');
    const group = page.getByRole('group', { name: 'Show' });
    await expect(group.getByRole('button')).toHaveCount(4);
    await expect(
        group.getByRole('link', { name: 'Clear filters' }),
    ).toBeVisible();

    await filter(page, 'Subject').click();
    await expect(page.getByRole('menu')).toBeVisible();
    await expect(
        page.getByRole('menuitemradio', { name: /^All/ }),
    ).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(filter(page, 'Subject')).toBeFocused();

    const sideways = await page.evaluate(
        () =>
            document.documentElement.scrollWidth >
            document.documentElement.clientWidth,
    );
    expect(sideways).toBe(false);
    expect(problems).toEqual([]);
});
