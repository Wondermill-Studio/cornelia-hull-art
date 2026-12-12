import type { Page } from '@playwright/test';
import { expect } from '@playwright/test';
import type { ImageFile, StoredPhoto } from './artwork-support';
import { drawnImage, heicFile, holdUploads } from './artwork-support';
import { signedInAs, test } from './auth';
import { createPage, editUrl, storedPage, uniqueTitle } from './saving';
import type { StoredPage } from './saving';
import {
    findCroppedArtwork,
    loadEverything,
    settle,
    watchForProblems,
} from './support';

/**
 * Pictures in a page's main text (work package 9): added with the editor's
 * Picture button, sent through the photo pipeline, placed in the text by
 * number, described below it; on a draft they save themselves, on a page on
 * the site they are private until Save changes; taken out, they wait under
 * Removed pictures and can be put back. The e2e instance has a queue worker,
 * so the sizes are really made.
 *
 * Each test makes its own page under a name of its own; every image is drawn
 * on the spot (artwork-support.ts).
 */
test.use({ storageState: signedInAs('editor') });
test.describe.configure({ timeout: 120_000 });

type PageWithPhotos = StoredPage & { photos: StoredPhoto[] };

function desktopOnly(projectName: string): void {
    test.skip(projectName !== 'desktop', 'behaviour, not layout');
}

async function stored(
    request: Parameters<typeof storedPage>[0],
    id: number,
): Promise<PageWithPhotos> {
    return (await storedPage(request, id)) as PageWithPhotos;
}

function mainText(page: Page) {
    return page.getByRole('textbox', { name: 'Main text' });
}

function pictureRows(page: Page) {
    return page.locator('[data-slot="page-picture"]');
}

function saveState(page: Page) {
    return page.locator('[data-slot="save-state"]');
}

async function openPageEditor(page: Page, id: number): Promise<void> {
    await page.goto(editUrl(id));
    await expect(
        page.getByRole('toolbar', { name: 'Text formatting' }),
    ).toBeVisible();
}

async function waitForSaved(page: Page): Promise<void> {
    await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
        timeout: 20_000,
    });
}

/** Picture, above the text; the file and what it shows; Add the picture. */
async function addPicture(
    page: Page,
    file: ImageFile,
    alt: string,
): Promise<void> {
    await mainText(page).click();
    await page.keyboard.press('ControlOrMeta+End');
    await page
        .getByRole('toolbar', { name: 'Text formatting' })
        .getByRole('button', { name: 'Picture', exact: true })
        .click();
    const dialog = page.getByRole('dialog', { name: 'Add a picture' });
    await expect(dialog).toBeVisible();
    await dialog.getByLabel('The picture', { exact: true }).setInputFiles(file);
    await dialog
        .getByRole('textbox', { name: 'What the picture shows' })
        .fill(alt);
    await dialog.getByRole('button', { name: 'Add the picture' }).click();
    await expect(dialog).toHaveCount(0);
}

/**
 * Every picture listed has arrived and has its sizes, and the editor has
 * finished fetching them: each picture in the text is drawn from its file.
 *
 * The last part matters to what follows. The editor asks for a picture's
 * file once its sizes are made, and for a moment after "Preparing…" has
 * gone the element is there without its picture: measured then it has no
 * shape of its own, and a reload then cancels the request, which
 * watchForProblems rightly reports. Both happened in full runs.
 */
async function waitUntilPrepared(page: Page, count: number): Promise<void> {
    await expect(pictureRows(page)).toHaveCount(count, { timeout: 30_000 });
    await expect(page.locator('[data-slot="upload-tile"]')).toHaveCount(0);
    await expect(page.locator('[data-slot="photo-preparing"]')).toHaveCount(0, {
        timeout: 60_000,
    });
    await expect
        .poll(
            () =>
                page.evaluate(() => {
                    const placed = Array.from(
                        document.querySelectorAll(
                            '[role="textbox"] [data-slot="rich-text-picture"]',
                        ),
                    );
                    const loaded = (image: HTMLImageElement) =>
                        image.complete && image.naturalWidth > 0;

                    return (
                        placed.every((figure) => {
                            const image = figure.querySelector('img');

                            return image !== null && loaded(image);
                        }) &&
                        Array.from(document.images)
                            .filter((image) => image.loading !== 'lazy')
                            .every((image) => image.complete)
                    );
                }),
            {
                message: 'the pictures in the text have loaded',
                timeout: 30_000,
            },
        )
        .toBe(true);
}

function figure(id: number): string {
    return `<figure data-photo="${id}"></figure>`;
}

test('a picture added to a draft is in the text, saves itself and is there after a reload', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const created = await createPage(request, {
        title: uniqueTitle(testInfo, 'Draft with a picture'),
        body: '<p>Before the picture.</p>',
    });

    await openPageEditor(page, created.id);
    await addPicture(
        page,
        await drawnImage(page, { seed: 901, width: 360, height: 480 }),
        'A drawn circle on green',
    );
    await waitUntilPrepared(page, 1);

    // In the text, whole, at its own shape (taller than wide).
    const placed = mainText(page).locator('[data-slot="rich-text-picture"]');
    await expect(placed).toHaveCount(1);
    const image = placed.locator('img');
    await expect(image).toBeVisible();
    const box = await image.boundingBox();
    expect(box && box.height > box.width).toBe(true);
    expect(
        await image.evaluate(
            (element: HTMLImageElement) =>
                Math.abs(
                    element.naturalWidth / element.naturalHeight -
                        element.clientWidth / element.clientHeight,
                ) < 0.02,
        ),
        'shown at its own proportions',
    ).toBe(true);

    await waitForSaved(page);
    let row = await stored(request, created.id);
    expect(row.photos).toHaveLength(1);
    const photo = row.photos[0];
    expect(photo.state).toBe('live');
    expect(photo.alt_text).toBe('A drawn circle on green');
    expect(row.body).toBe('<p>Before the picture.</p>' + figure(photo.id));
    // Stored by number: no address of any kind.
    expect(row.body).not.toMatch(/src|https?:|\/\/|storage|studio/);

    // A draft is not on the site, and nor is its picture.
    expect(
        (await request.get(photo.public_thumbnail)).status(),
    ).toBeGreaterThanOrEqual(400);

    await page.reload();
    await expect(
        mainText(page).locator('[data-slot="rich-text-picture"] img'),
    ).toBeVisible();
    await expect(pictureRows(page)).toHaveCount(1);
    await expect(
        pictureRows(page).getByRole('textbox', {
            name: 'What the picture shows',
        }),
    ).toHaveValue('A drawn circle on green');
    // How it will look: the picture through the studio's own address.
    await expect(
        page.locator('[data-slot="page-preview-body"] figure img'),
    ).toHaveAttribute('src', /\/studio\/pages\/\d+\/photos\/\d+\/sizes\//);

    row = await stored(request, created.id);
    expect(row.body).toBe('<p>Before the picture.</p>' + figure(photo.id));
    expect(problems).toEqual([]);
});

test('a picture added to a page on the site is not public until Save changes', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const created = await createPage(request, {
        title: uniqueTitle(testInfo, 'On the site with a picture'),
        body: '<p>Words on the site.</p>',
        status: 'published',
    });

    await openPageEditor(page, created.id);
    await addPicture(
        page,
        await drawnImage(page, { seed: 902 }),
        'A drawn circle on blue',
    );
    await waitUntilPrepared(page, 1);
    await expect(pictureRows(page).first()).toContainText(
        'Not on the site until you save',
    );
    await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');

    let row = await stored(request, created.id);
    expect(row.photos).toHaveLength(1);
    expect(row.photos[0].state).toBe('staged');
    expect(row.body).toBe('<p>Words on the site.</p>');
    const address = row.photos[0].public_thumbnail;
    // Not there (the web server answers 403 or 404 for a missing file).
    expect((await request.get(address)).status()).toBeGreaterThanOrEqual(400);

    await page.getByRole('button', { name: 'Save changes' }).click();
    await waitForSaved(page);
    await expect(pictureRows(page).first()).not.toContainText(
        'Not on the site until you save',
    );

    row = await stored(request, created.id);
    expect(row.photos[0].state).toBe('live');
    expect(row.photos[0].alt_text).toBe('A drawn circle on blue');
    expect(row.body).toBe(
        '<p>Words on the site.</p>' + figure(row.photos[0].id),
    );
    expect((await request.get(address)).status()).toBe(200);

    // On the site, the picture is in the text by its public address only,
    // whole (App\Pages\PageBodyRenderer::forSite through RichTextBlocks).
    await page.goto(`/${row.slug}`);
    await settle(page);
    await loadEverything(page);
    const shown = page.locator('main article .rich-text figure img');
    await expect(shown).toHaveCount(1);
    await expect(shown).toBeVisible();
    await expect(shown).toHaveAttribute('alt', 'A drawn circle on blue');
    await expect(shown).toHaveAttribute(
        'src',
        /\/storage\/photos\/[^/]+\/gallery\.webp$/,
    );
    expect(await page.content()).not.toContain('/studio/pages/');
    // And names no record: the photograph's number stays on the server.
    await expect(page.locator('main article .rich-text figure')).toHaveCount(1);
    expect(await page.content()).not.toContain('data-photo');
    expect(
        await findCroppedArtwork(page, 'main article .rich-text figure img'),
    ).toEqual({ count: 1, found: [] });
    expect(problems).toEqual([]);
});

test('Discard changes on a page on the site lets a new picture go', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const created = await createPage(request, {
        title: uniqueTitle(testInfo, 'Discard a picture'),
        body: '<p>Words on the site.</p>',
        status: 'published',
    });

    await openPageEditor(page, created.id);
    await addPicture(page, await drawnImage(page, { seed: 903 }), 'A circle');
    await waitUntilPrepared(page, 1);
    await page.getByRole('button', { name: 'Discard changes' }).click();
    await expect(pictureRows(page)).toHaveCount(0);
    await expect(
        mainText(page).locator('[data-slot="rich-text-picture"]'),
    ).toHaveCount(0);
    await expect(
        page.getByRole('button', { name: 'Removed pictures (1)' }),
    ).toBeVisible();

    await expect
        .poll(
            async () => (await stored(request, created.id)).photos[0]?.removed,
        )
        .toBe(true);
    expect((await stored(request, created.id)).body).toBe(
        '<p>Words on the site.</p>',
    );
    expect(problems).toEqual([]);
});

test('a picture removed from the text waits under Removed pictures and can be put back', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const created = await createPage(request, {
        title: uniqueTitle(testInfo, 'Remove a picture'),
        body: '<p>Some words.</p>',
    });

    await openPageEditor(page, created.id);
    await addPicture(page, await drawnImage(page, { seed: 904 }), 'A circle');
    await waitUntilPrepared(page, 1);
    await waitForSaved(page);
    const id = (await stored(request, created.id)).photos[0].id;

    await page.getByRole('button', { name: 'Remove Picture 1' }).click();
    await expect(pictureRows(page)).toHaveCount(0);
    // No picture left: the focus goes to Add a picture, and it is said.
    const said = page.locator(
        '[data-slot="page-pictures"] [aria-live="polite"]',
    );
    await expect(
        page.locator('[data-slot="page-pictures"]').getByRole('button', {
            name: 'Add a picture',
        }),
    ).toBeFocused();
    await expect(said).toHaveText(
        'Picture 1 removed from the text. It is under Removed pictures, where Restore returns it.',
    );
    await expect(
        mainText(page).locator('[data-slot="rich-text-picture"]'),
    ).toHaveCount(0);
    await waitForSaved(page);

    let row = await stored(request, created.id);
    expect(row.body).toBe('<p>Some words.</p>');
    expect(row.photos[0].removed).toBe(true);

    await page.getByRole('button', { name: 'Removed pictures (1)' }).click();
    await page.getByRole('button', { name: 'Restore A circle' }).click();
    await expect(pictureRows(page)).toHaveCount(1);
    await expect(page.locator(':focus')).toHaveAttribute(
        'id',
        `picture-${id}-heading`,
    );
    await expect(said).toHaveText(
        'Picture put back at the end of the text. It is picture 1.',
    );
    await expect(
        mainText(page).locator('[data-slot="rich-text-picture"] img'),
    ).toBeVisible();
    await waitForSaved(page);

    row = await stored(request, created.id);
    expect(row.body).toBe('<p>Some words.</p>' + figure(id));
    expect(row.photos[0].removed).toBe(false);
    expect(row.photos[0].alt_text).toBe('A circle');
    expect(problems).toEqual([]);
});

test('leaving while a picture is still being sent asks first', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const created = await createPage(request, {
        title: uniqueTitle(testInfo, 'Picture on its way'),
        body: '<p>Some words.</p>',
    });

    await openPageEditor(page, created.id);
    const uploads = await holdUploads(page);
    await addPicture(page, await drawnImage(page, { seed: 906 }), 'A circle');
    await expect.poll(uploads.held).toBe(1);

    await page.getByRole('link', { name: 'All pages' }).click();
    const leave = page.getByRole('alertdialog', {
        name: 'A picture is still being sent.',
    });
    await expect(leave).toBeVisible();
    await expect(leave).toContainText(
        'If you leave now, it is not added to the page.',
    );
    await leave.getByRole('button', { name: 'Stay on this page' }).click();
    await expect(page).toHaveURL(new RegExp(editUrl(created.id)));

    uploads.release();
    await waitUntilPrepared(page, 1);
    await waitForSaved(page);
    expect((await stored(request, created.id)).photos).toHaveLength(1);
    expect(problems).toEqual([]);
});

test('Move to trash while a picture is on its way: staying ends the question, leaving moves the page with its Undo', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const created = await createPage(request, {
        title: uniqueTitle(testInfo, 'Trashed while sending'),
        body: '<p>Some words.</p>',
    });

    await openPageEditor(page, created.id);
    const uploads = await holdUploads(page);
    await addPicture(page, await drawnImage(page, { seed: 907 }), 'A circle');
    await expect.poll(uploads.held).toBe(1);

    const confirm = page.getByRole('alertdialog', {
        name: 'Move this page to the trash?',
    });
    const leave = page.getByRole('alertdialog', {
        name: 'A picture is still being sent.',
    });

    // The leave guard stops the trash's visit to ask; the confirmation
    // waiting on that visit has to hear that it did not happen, or it
    // stays open and busy with no way out.
    await page.getByRole('button', { name: 'Move to trash' }).click();
    await confirm.getByRole('button', { name: 'Move to trash' }).click();
    await expect(leave).toBeVisible();
    await leave.getByRole('button', { name: 'Stay on this page' }).click();
    await expect(leave).toHaveCount(0);
    await expect(confirm).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(editUrl(created.id)));
    expect((await stored(request, created.id)).deleted_at).toBeNull();

    // Leaving sends the same visit again with its own answer: the page is
    // in the trash and the Undo message says so.
    await page.getByRole('button', { name: 'Move to trash' }).click();
    await confirm.getByRole('button', { name: 'Move to trash' }).click();
    await leave.getByRole('button', { name: 'Leave without it' }).click();
    await expect(page).toHaveURL(/\/studio\/pages$/);
    await expect(
        page.locator('[data-slot="undo-message"]').filter({
            hasText: `“${created.title}” was moved to the trash.`,
        }),
    ).toBeVisible();
    expect((await stored(request, created.id)).deleted_at).not.toBeNull();

    uploads.release();
    // "Leave without it" stops the picture on its way, as she was told;
    // anything else cancelled or failed is still a problem.
    expect(
        problems.filter(
            (problem) =>
                !/^request failed: \S+\/uploads\/photos \(net::ERR_ABORTED\)$/.test(
                    problem,
                ),
        ),
    ).toEqual([]);
});

test('a HEIC picture is refused with advice, and nothing goes into the text', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page, {
        expected: [
            { status: 415, path: '/uploads/photos' },
            { status: 422, path: '/uploads/photos' },
        ],
    });
    const created = await createPage(request, {
        title: uniqueTitle(testInfo, 'HEIC picture'),
        body: '<p>Some words.</p>',
    });

    await openPageEditor(page, created.id);
    await addPicture(page, heicFile(), 'A photo from a phone');
    const tile = page.locator('[data-slot="upload-tile"]');
    await expect(tile).toHaveAttribute('data-status', 'refused', {
        timeout: 20_000,
    });
    await expect(tile.getByRole('alert')).toContainText('This is a HEIC photo');
    await expect(tile.getByRole('alert')).toContainText('Most compatible');
    await expect(
        mainText(page).locator('[data-slot="rich-text-picture"]'),
    ).toHaveCount(0);

    await tile.getByRole('button', { name: 'OK' }).click();
    await expect(tile).toHaveCount(0);

    const row = await stored(request, created.id);
    expect(row.photos).toHaveLength(0);
    expect(row.body).toBe('<p>Some words.</p>');
    expect(problems).toEqual([]);
});

test('the page editor with a picture fits the screen', async ({
    page,
    request,
}, testInfo) => {
    const problems = watchForProblems(page);
    const created = await createPage(request, {
        title: uniqueTitle(testInfo, 'Picture fit'),
        body: '<h2>Workshops</h2><p>Paint a stone with me.</p>',
    });

    await openPageEditor(page, created.id);
    await addPicture(
        page,
        await drawnImage(page, { seed: 905, width: 1200, height: 800 }),
        'A drawn circle, wide',
    );
    await waitUntilPrepared(page, 1);
    await waitForSaved(page);
    await page.reload();
    await expect(
        mainText(page).locator('[data-slot="rich-text-picture"] img'),
    ).toBeVisible();
    await settle(page);

    const overflow = await page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
    expect(overflow, 'no horizontal overflow').toBeLessThanOrEqual(0);

    // The picture is never wider than the writing area, and whole.
    const image = mainText(page).locator('[data-slot="rich-text-picture"] img');
    const fits = await image.evaluate((element: HTMLImageElement) => {
        const area = element.closest('[role="textbox"]') as HTMLElement;

        return {
            inside:
                element.getBoundingClientRect().width <=
                area.getBoundingClientRect().width,
            proportions: Math.abs(
                element.naturalWidth / element.naturalHeight -
                    element.clientWidth / element.clientHeight,
            ),
        };
    });
    expect(fits.inside).toBe(true);
    expect(fits.proportions).toBeLessThan(0.02);

    await page.screenshot({
        path: testInfo.outputPath(`page-pictures-${testInfo.project.name}.png`),
        fullPage: true,
    });
    await pictureRows(page).first().scrollIntoViewIfNeeded();
    await page.screenshot({
        path: testInfo.outputPath(
            `page-pictures-list-${testInfo.project.name}.png`,
        ),
    });
    expect(problems).toEqual([]);
});
