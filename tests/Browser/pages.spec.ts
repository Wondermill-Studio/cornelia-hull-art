import type { Locator, Page } from '@playwright/test';
import { expect } from '@playwright/test';
import { signedInAs, test } from './auth';
import {
    createPage,
    editUrl,
    isSave,
    saveState,
    sleep,
    storedPage,
    titleField,
    uniqueTitle,
} from './saving';
import { settle, watchForProblems } from './support';

/**
 * Pages in the studio (work package 9): the main text in the real editor,
 * through the save queue, the server and the database and back (journey 7,
 * the persistence round trip); Discard on a page that is on the site; adding
 * a page; the trash; the system pages; Home's "Edit my About page"; and the
 * page screen's fit at every viewport, with the phone toolbar.
 *
 * Each test makes the pages it changes through the fixture routes, under a
 * name of its own. About and Contact are only looked at, never changed.
 */
test.use({ storageState: signedInAs('editor') });

function desktopOnly(projectName: string): void {
    test.skip(projectName !== 'desktop', 'behaviour, not layout');
}

function mainText(page: Page) {
    const textbox = page.getByRole('textbox', { name: 'Main text' });
    const root = page
        .locator('[data-slot="rich-text-editor"]')
        .filter({ has: textbox });

    return {
        textbox,
        root,
        toolbar: root.getByRole('toolbar', { name: 'Text formatting' }),
        button: (name: string) =>
            root
                .getByRole('toolbar', { name: 'Text formatting' })
                .getByRole('button', { name, exact: true }),
    };
}

function preview(page: Page): Locator {
    return page.locator('[data-slot="page-preview-body"]');
}

async function openPageEditor(page: Page, id: number): Promise<void> {
    await page.goto(editUrl(id));
    await expect(titleField(page)).toBeVisible();
    // The editor's code arrives after the page (LazyRichTextEditor).
    await expect(mainText(page).toolbar).toBeVisible();
}

/**
 * Sends a save of one page from inside the signed-in page, as the save queue
 * does (same headers and form token), with values of our choosing: what
 * anyone could send to the endpoint, without the editor.
 */
async function sendSave(
    page: Page,
    id: number,
    lockVersion: number,
    values: Record<string, unknown>,
): Promise<{ status: number; json: Record<string, unknown> }> {
    return page.evaluate(
        async ({ id, lockVersion, values }) => {
            const cookie = document.cookie
                .split('; ')
                .find((part) => part.startsWith('XSRF-TOKEN='));
            const response = await fetch(`/studio/pages/${id}`, {
                method: 'PUT',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': decodeURIComponent(
                        (cookie ?? '').slice('XSRF-TOKEN='.length),
                    ),
                },
                body: JSON.stringify({
                    save_id: crypto.randomUUID(),
                    lock_version: lockVersion,
                    values,
                }),
                credentials: 'same-origin',
            });

            return {
                status: response.status,
                json: (await response.json()) as Record<string, unknown>,
            };
        },
        { id, lockVersion, values },
    );
}

/**
 * What the editor offers (all but pictures), as stored once cleaned. The
 * sanitizer writes `<br />` and `&#64;` where the editor wrote `<br>` and
 * `@`: the same document, written differently.
 */
const EXPECTED_BODY =
    '<h2>My studio</h2>' +
    '<h3>Where I work</h3>' +
    '<p>I paint <strong>small stones</strong> and <em>larger panels</em>.<br />A second line.</p>' +
    '<p>See <a target="_blank" rel="noopener noreferrer" href="https://example.com">my old site</a> or <a rel="noopener noreferrer" href="mailto:me&#64;example.com">write to me</a>.</p>' +
    '<ul><li><p>Foxes</p></li><li><p>Herons</p></li></ul>' +
    '<ol><li><p>Collect the stone</p></li><li><p>Paint it</p></li></ol>' +
    '<blockquote><p>Every stone has a face.</p></blockquote>';

/** HTML parsed and written out again by the browser, to compare documents. */
function asTheBrowserWritesIt(page: Page, html: string): Promise<string> {
    return page.evaluate((source) => {
        const template = document.createElement('template');
        template.innerHTML = source;

        return template.innerHTML;
    }, html);
}

/** Only what RichText::clean() keeps for a page's main text. */
function expectOnlyAllowedMarkup(html: string): void {
    const allowed = new Set([
        'p',
        'br',
        'h2',
        'h3',
        'strong',
        'em',
        'ul',
        'ol',
        'li',
        'blockquote',
        'a',
    ]);

    for (const [, name, attributes] of html.matchAll(
        /<\/?([a-zA-Z0-9]+)([^>]*)>/g,
    )) {
        expect(allowed, `<${name}> is allowed`).toContain(name);

        for (const [, attribute] of attributes.matchAll(/([a-zA-Z-]+)=/g)) {
            expect(name, `${attribute} only on links`).toBe('a');
            expect(['href', 'target', 'rel']).toContain(attribute);
        }
    }
}

/** The same content, whether in the editor or the read-only renderer. */
async function expectTheWrittenContent(area: Locator): Promise<void> {
    await expect(area.locator('h2')).toHaveText(['My studio']);
    await expect(area.locator('h3')).toHaveText(['Where I work']);
    await expect(area.locator('strong')).toHaveText(['small stones']);
    await expect(area.locator('em')).toHaveText(['larger panels']);
    await expect(area.locator('p', { hasText: 'A second line.' })).toHaveCount(
        1,
    );
    await expect(
        area.locator('p', { hasText: 'A second line.' }).locator('br'),
    ).not.toHaveCount(0);
    await expect(
        area.locator('a[href="https://example.com"][target="_blank"]'),
    ).toHaveText('my old site');
    await expect(area.locator('a[href="mailto:me@example.com"]')).toHaveText(
        'write to me',
    );
    await expect(area.locator('ul > li')).toHaveText(['Foxes', 'Herons']);
    await expect(area.locator('ol > li')).toHaveText([
        'Collect the stone',
        'Paint it',
    ]);
    await expect(area.locator('blockquote')).toHaveText(
        'Every stone has a face.',
    );
    await expect(area.locator('img')).toHaveCount(0);
}

test.describe('the persistence round trip', () => {
    test(
        'every kind of formatting goes from the editor to the database and back unchanged, and saving it again changes nothing',
        { tag: '@gate' },
        async ({ page, request }, testInfo) => {
            desktopOnly(testInfo.project.name);
            // About two hundred steps, most of them typing: 22 to 28
            // seconds beside seven other workers, which is too near the
            // 30 a test is given. It once ran to 34 with nothing wrong.
            test.setTimeout(90_000);
            const problems = watchForProblems(page);
            const created = await createPage(request, {
                title: uniqueTitle(testInfo, 'Round trip'),
            });
            const saves: string[] = [];
            page.on('request', (r) => {
                if (isSave(created.id, r.method(), r.url())) {
                    saves.push(r.postData() ?? '');
                }
            });

            await openPageEditor(page, created.id);
            const editor = mainText(page);
            // Pictures are the page's own photographs (pages-pictures.spec.ts).
            await expect(editor.button('Picture')).toHaveCount(1);

            // Write it as she would, with the toolbar and the keyboard.
            await editor.textbox.click();
            await page.keyboard.type('My studio');
            await editor.button('Heading').click();
            await page.keyboard.press('End');
            await page.keyboard.press('Enter');
            await page.keyboard.type('Where I work');
            await editor.button('Subheading').click();
            await page.keyboard.press('End');
            await page.keyboard.press('Enter');
            await expect(editor.button('Subheading')).toHaveAttribute(
                'aria-pressed',
                'false',
            );
            await page.keyboard.type('I paint ');
            await editor.button('Bold').click();
            await page.keyboard.type('small stones');
            await editor.button('Bold').click();
            await page.keyboard.type(' and ');
            await page.keyboard.press('ControlOrMeta+i');
            await page.keyboard.type('larger panels');
            await page.keyboard.press('ControlOrMeta+i');
            await page.keyboard.type('.');
            await page.keyboard.press('Shift+Enter');
            await page.keyboard.type('A second line.');
            await page.keyboard.press('Enter');

            const dialog = page.getByRole('dialog');
            await page.keyboard.type('See ');
            await editor.button('Link').click();
            await dialog.getByLabel('Words to show').fill('my old site');
            await dialog.getByLabel('Web address or email').fill('example.com');
            await dialog.getByLabel('Open in a new tab').check();
            await dialog.getByRole('button', { name: 'Save link' }).click();
            await expect(dialog).toBeHidden();
            await page.keyboard.type(' or ');
            await page.keyboard.press('ControlOrMeta+k');
            await dialog.getByLabel('Words to show').fill('write to me');
            await dialog
                .getByLabel('Web address or email')
                .fill('me@example.com');
            await dialog.getByRole('button', { name: 'Save link' }).click();
            await expect(dialog).toBeHidden();
            await page.keyboard.type('.');
            await page.keyboard.press('Enter');

            await editor.button('Bullets').click();
            await page.keyboard.type('Foxes');
            await page.keyboard.press('Enter');
            await page.keyboard.type('Herons');
            await page.keyboard.press('Enter');
            await page.keyboard.press('Enter');
            await editor.button('Numbers').click();
            await page.keyboard.type('Collect the stone');
            await page.keyboard.press('Enter');
            await page.keyboard.type('Paint it');
            await page.keyboard.press('Enter');
            await page.keyboard.press('Enter');
            await page.keyboard.type('Every stone has a face.');
            await editor.button('Quote').click();

            // A draft saves itself.
            await expect
                .poll(async () => (await storedPage(request, created.id)).body)
                .toBe(EXPECTED_BODY);
            await expect(saveState(page)).toHaveAttribute(
                'data-status',
                'saved',
            );

            const stored = await storedPage(request, created.id);
            expectOnlyAllowedMarkup(stored.body ?? '');
            expect(saves.length).toBeGreaterThanOrEqual(1);

            // Back from the server: the editor and the preview show it all.
            await page.reload();
            await openPageEditor(page, created.id);
            await expectTheWrittenContent(editor.textbox);
            await expectTheWrittenContent(preview(page));
            // The preview is the stored text as the site's renderer shows it.
            expect(await preview(page).innerHTML()).toBe(
                await asTheBrowserWritesIt(page, stored.body ?? ''),
            );
            await expect(saveState(page)).toHaveAttribute(
                'data-status',
                'saved',
            );

            // Saving again without a change: typing a letter and taking it
            // back makes the editor report its text, which the queue sends if
            // it differs from what it was given.
            const before = await storedPage(request, created.id);
            const savesBefore = saves.length;
            await editor.textbox.getByText('Every stone has a face.').click();
            await page.keyboard.press('End');
            await page.keyboard.type('x');
            await page.keyboard.press('Backspace');
            await sleep(2_000);
            await expect(saveState(page)).toHaveAttribute(
                'data-status',
                'saved',
            );
            let after = await storedPage(request, created.id);
            expect(after.body).toBe(before.body);
            expect(after.lock_version).toBe(before.lock_version);
            testInfo.annotations.push({
                type: 'unchanged edit',
                description: `${saves.length - savesBefore} save(s) sent`,
            });

            // And the stored state sent back to the endpoint as it is.
            const answer = await sendSave(
                page,
                created.id,
                before.lock_version,
                {
                    title: before.title,
                    intro: before.intro ?? '',
                    body: before.body ?? '',
                    meta_description: before.meta_description ?? '',
                    pictures: [],
                    removed_pictures: [],
                },
            );
            expect(answer.status).toBe(200);
            after = await storedPage(request, created.id);
            expect(after).toEqual(before);

            expect(problems).toEqual([]);
        },
    );

    test('over-long and hostile main text sent straight to the server is refused or cleaned', async ({
        page,
        request,
    }, testInfo) => {
        desktopOnly(testInfo.project.name);
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Hostile'),
            body: '<p>Kept.</p>',
        });
        await openPageEditor(page, created.id);
        let stored = await storedPage(request, created.id);
        const values = {
            title: stored.title,
            intro: '',
            meta_description: '',
            pictures: [],
            removed_pictures: [],
        };

        const tooLong = await sendSave(page, created.id, stored.lock_version, {
            ...values,
            body: `<p>${'a'.repeat(20_001)}</p>`,
        });
        expect(tooLong.status).toBe(422);
        expect(tooLong.json.errors).toEqual({
            body: ['Keep the main text to 20,000 characters or fewer.'],
        });
        stored = await storedPage(request, created.id);
        expect(stored.body).toBe('<p>Kept.</p>');

        const hostile = await sendSave(page, created.id, stored.lock_version, {
            ...values,
            body:
                '<p onclick="steal()">Hi <a href="javascript:steal()">there</a></p>' +
                '<script>steal()</script><img src="x" onerror="steal()">' +
                '<iframe src="https://evil.example"></iframe><p style="color:red">End</p>',
        });
        expect(hostile.status).toBe(200);
        stored = await storedPage(request, created.id);
        expect(stored.body).toBe(
            '<p>Hi <a rel="noopener noreferrer">there</a></p><p>End</p>',
        );
        expectOnlyAllowedMarkup(stored.body ?? '');

        // And what the studio then shows is the cleaned text.
        await page.reload();
        await expect(preview(page)).toHaveText('Hi thereEnd');
        expect(await preview(page).innerHTML()).toBe(
            await asTheBrowserWritesIt(page, stored.body ?? ''),
        );
    });
});

test.describe('the main text on the site waits for Save', () => {
    test('a page on the site edited and then discarded keeps its stored text exactly', async ({
        page,
        request,
    }, testInfo) => {
        desktopOnly(testInfo.project.name);
        const body =
            '<h2>About me</h2><p>I paint <strong>stones</strong>.</p><ul><li><p>One</p></li></ul>';
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'On the site'),
            body,
            status: 'published',
        });
        const before = await storedPage(request, created.id);
        let saves = 0;
        page.on('request', (r) => {
            if (isSave(created.id, r.method(), r.url())) {
                saves++;
            }
        });

        await openPageEditor(page, created.id);
        const editor = mainText(page);
        await editor.textbox.getByText('I paint').click();
        await page.keyboard.press('End');
        await page.keyboard.type(' And this is new.');
        await editor.button('Quote').click();

        await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');
        // The preview still shows what is on the site.
        await expect(preview(page)).not.toContainText('And this is new.');
        await sleep(1_500);
        expect(saves).toBe(0);

        await page.getByRole('button', { name: 'Discard changes' }).click();
        await expect(editor.textbox).not.toContainText('And this is new.');
        await expect(editor.textbox.locator('blockquote')).toHaveCount(0);
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        expect(await storedPage(request, created.id)).toEqual(before);
        expect(saves).toBe(0);

        // Bring them back, then save on purpose.
        await page.getByRole('button', { name: 'Bring them back' }).click();
        await expect(editor.textbox).toContainText('And this is new.');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        const after = await storedPage(request, created.id);
        expect(after.body).toContain('And this is new.');
        expect(after.status).toBe('published');
        await expect(preview(page)).toContainText('And this is new.');
    });

    test('an empty page cannot go on the site, and each message leads to its field', async ({
        page,
        request,
    }, testInfo) => {
        desktopOnly(testInfo.project.name);
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Empty'),
        });

        await openPageEditor(page, created.id);
        await titleField(page).fill('');
        await expect
            .poll(async () => (await storedPage(request, created.id)).title)
            .toBe('');
        await page.getByRole('button', { name: 'Put on the site' }).click();

        const alert = page.getByRole('alert').filter({
            hasText: 'The page can’t go on the site yet.',
        });
        await expect(alert).toBeVisible();
        await expect(alert).toBeFocused();
        await alert
            .getByRole('link', {
                name: 'Write something in the main text before the page goes on the site.',
            })
            .click();
        await expect(mainText(page).textbox).toBeFocused();
        await alert
            .getByRole('link', { name: 'Give the page a title.' })
            .click();
        await expect(titleField(page)).toBeFocused();
        expect((await storedPage(request, created.id)).status).toBe('draft');

        // Words in both, and it goes on the site with its address.
        await titleField(page).fill('Classes in the barn');
        await mainText(page).textbox.click();
        await page.keyboard.type('Saturdays at ten.');
        await page.getByRole('button', { name: 'Put on the site' }).click();
        await expect(
            page.getByText('On the site', { exact: true }),
        ).toBeVisible();
        const stored = await storedPage(request, created.id);
        expect(stored.status).toBe('published');
        expect(stored.slug).toMatch(/^classes-in-the-barn(-\d+)?$/);
        await page.getByRole('button', { name: 'More details' }).click();
        await expect(page.locator('[data-slot="page-address"]')).toContainText(
            `/${stored.slug}`,
        );
    });
});

/** "Move to trash" asks first (as a piece's does); this says yes. */
async function moveToTrash(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Move to trash' }).click();
    await page
        .getByRole('alertdialog', { name: 'Move this page to the trash?' })
        .getByRole('button', { name: 'Move to trash' })
        .click();
}

test.describe('the list of pages', () => {
    test('Add a page makes an untitled draft, opens it, and it is in the list', async ({
        page,
    }, testInfo) => {
        desktopOnly(testInfo.project.name);
        const title = uniqueTitle(testInfo, 'Added');

        await page.goto('/studio/pages');
        await page.getByRole('button', { name: 'Add a page' }).click();
        await expect(page).toHaveURL(/\/studio\/pages\/\d+\/edit$/);
        await expect(
            page.getByRole('heading', { level: 1, name: 'Untitled page' }),
        ).toBeVisible();
        await expect(titleField(page)).toHaveValue('');

        await titleField(page).fill(title);
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        await page.getByRole('link', { name: 'All pages' }).click();

        const row = page
            .getByRole('list', { name: 'Pages' })
            .getByRole('listitem')
            .filter({ hasText: title });
        await expect(row).toHaveCount(1);
        await expect(row).toContainText('Draft');
    });

    test('Move to trash, then Undo, puts the page back', async ({
        page,
        request,
    }, testInfo) => {
        desktopOnly(testInfo.project.name);
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Undo me'),
        });

        await openPageEditor(page, created.id);
        await moveToTrash(page);

        await expect(page).toHaveURL(/\/studio\/pages$/);
        const rows = page
            .getByRole('list', { name: 'Pages' })
            .getByRole('listitem');
        await expect(rows.filter({ hasText: created.title })).toHaveCount(0);
        const message = page.locator('[data-slot="undo-message"]').filter({
            hasText: `“${created.title}” was moved to the trash.`,
        });
        await expect(message).toBeVisible();
        expect(
            (await storedPage(request, created.id)).deleted_at,
        ).not.toBeNull();

        await message.getByRole('button', { name: 'Undo' }).click();
        await expect(rows.filter({ hasText: created.title })).toHaveCount(1);
        expect((await storedPage(request, created.id)).deleted_at).toBeNull();
    });

    test('a page moved to the trash comes back from the Trash', async ({
        page,
        request,
    }, testInfo) => {
        desktopOnly(testInfo.project.name);
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Restore me'),
            status: 'published',
        });

        await openPageEditor(page, created.id);
        await moveToTrash(page);
        await expect(page).toHaveURL(/\/studio\/pages$/);
        await page.getByRole('link', { name: /^Trash/ }).click();

        const trashed = page
            .getByRole('list', { name: 'Pages in the trash' })
            .getByRole('listitem')
            .filter({ hasText: created.title });
        await expect(trashed).toContainText(
            'Restoring it puts it back on the site',
        );
        await trashed
            .getByRole('button', { name: `Restore ${created.title}` })
            .click();
        await expect(
            page.getByText(`“${created.title}” is back with your pages.`),
        ).toBeVisible();
        await expect(trashed).toHaveCount(0);

        const stored = await storedPage(request, created.id);
        expect(stored.deleted_at).toBeNull();
        expect(stored.status).toBe('published');

        await page.getByRole('link', { name: 'All pages' }).click();
        await expect(
            page
                .getByRole('list', { name: 'Pages' })
                .getByRole('listitem')
                .filter({ hasText: created.title }),
        ).toContainText('On the site');
    });

    test('Edit my About page on Home opens the About editor, which cannot be trashed', async ({
        page,
    }, testInfo) => {
        desktopOnly(testInfo.project.name);

        await page.goto('/studio');
        await page.getByRole('link', { name: /Edit my About page/ }).click();

        await expect(page).toHaveURL(/\/studio\/pages\/\d+\/edit$/);
        await expect(titleField(page)).toHaveValue('About');
        await expect(mainText(page).toolbar).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Move to trash' }),
        ).toHaveCount(0);
        await expect(
            page.getByText(
                'About is one of your site’s own pages, so it can’t be moved to the trash.',
            ),
        ).toBeVisible();
    });
});

test.describe('the page screen fits', () => {
    test('no sideways scrolling, and the toolbar on this viewport', async ({
        page,
        request,
    }, testInfo) => {
        const problems = watchForProblems(page);
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Fits'),
            intro: 'A sentence or two about this page.',
            body: EXPECTED_BODY,
        });

        await openPageEditor(page, created.id);
        await settle(page);

        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow, 'no horizontal overflow').toBeLessThanOrEqual(0);

        const toolbar = mainText(page).toolbar;
        const box = await toolbar.boundingBox();
        const rows = await toolbar.evaluate(
            (element) =>
                new Set(
                    Array.from(element.querySelectorAll('button')).map(
                        (button) =>
                            Math.round(button.getBoundingClientRect().top),
                    ),
                ).size,
        );
        testInfo.annotations.push({
            type: 'toolbar',
            description: `${testInfo.project.name}: ${rows} row(s), ${Math.round(box?.height ?? 0)}px tall, ${Math.round(box?.width ?? 0)}px wide`,
        });

        await page.screenshot({
            path: testInfo.outputPath(
                `page-editor-${testInfo.project.name}.png`,
            ),
            fullPage: true,
        });
        await toolbar.screenshot({
            path: testInfo.outputPath(`toolbar-${testInfo.project.name}.png`),
        });
        expect(problems).toEqual([]);
    });
});
