import { mkdirSync } from 'node:fs';
import type { Page } from '@playwright/test';
import { expect } from '@playwright/test';
import {
    chooser,
    createPiece,
    describePhotos,
    drawnImage,
    editUrl,
    heicFile,
    holdUploads,
    idFromUrl,
    photosInOrder,
    photoTiles,
    saveState,
    storedPiece,
    tileOrder,
    waitUntilPrepared,
} from './artwork-support';
import { signedInAs, test } from './auth';
import { uniqueTitle } from './saving';
import { loadEverything, settle, watchForProblems } from './support';

/**
 * Artwork in the studio (work packages 7 and 8): adding a piece through the
 * wizard with two photographs and putting it on the site; a draft that
 * saves itself; a piece on the site whose new photograph stays private until
 * Save; a HEIC photo refused with advice; photos reordered by keyboard,
 * removed and restored; a piece moved to the trash and back; prints. The
 * e2e instance has a queue worker, so photo sizes are really made.
 *
 * Each test makes its own piece under a name of its own. Every image is
 * drawn on the spot (artwork-support.ts).
 */
test.use({ storageState: signedInAs('editor') });
test.describe.configure({ timeout: 120_000 });

const SHOTS = 'storage/app/browser/screenshots';

function desktopOnly(projectName: string): void {
    test.skip(projectName !== 'desktop', 'behaviour, not layout');
}

async function waitForSaved(page: Page): Promise<void> {
    await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
        timeout: 20_000,
    });
}

async function openPiece(page: Page, id: number): Promise<void> {
    await page.goto(editUrl(id));
    await expect(
        page.getByRole('heading', { level: 2, name: 'Photos' }),
    ).toBeVisible();
}

test('the wizard adds a piece with two photographs and puts it on the site', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const title = uniqueTitle(testInfo, 'Wizard fox');

    await page.goto('/studio/artwork');
    await page.getByRole('link', { name: 'Add a piece' }).first().click();
    await expect(page).toHaveURL(/\/studio\/artwork\/add$/);
    await expect(
        page.getByRole('heading', { level: 2, name: 'Photos' }),
    ).toBeVisible();

    // Choosing photos makes the draft, then sends them to it.
    await chooser(page).setInputFiles([
        await drawnImage(page, { seed: 101 }),
        await drawnImage(page, {
            seed: 102,
            type: 'image/jpeg',
            width: 240,
            height: 320,
        }),
    ]);
    await expect(page).toHaveURL(/\/studio\/artwork\/\d+\/add\?step=photos$/);
    const id = idFromUrl(page.url());
    await waitUntilPrepared(page, 2);
    await describePhotos(page, [
        'A drawn circle, front',
        'A drawn circle, upright',
    ]);
    await page
        .getByRole('combobox', { name: /^Label/ })
        .first()
        .fill('Front');

    await page.getByRole('button', { name: 'Next: What it is' }).click();
    await expect(page).toHaveURL(/step=about$/);
    await page.getByRole('textbox', { name: /^Title/ }).fill(title);
    await page
        .locator('[data-field="category_id"] input[type="radio"]')
        .first()
        .check();

    await page.getByRole('button', { name: 'Next: Details' }).click();
    await page.getByRole('textbox', { name: /^Year/ }).fill('2024');
    await page.getByRole('textbox', { name: /^Made with/ }).fill('Acrylic');

    await page.getByRole('button', { name: 'Next: Selling' }).click();
    await page.getByRole('radio', { name: 'Available', exact: true }).check();
    await page.getByRole('textbox', { name: /^Price/ }).fill('120');

    await page.getByRole('button', { name: 'Next: Check and finish' }).click();
    await waitForSaved(page);
    const review = page.locator('[data-slot="piece-review"]');
    await expect(review.getByRole('heading', { name: title })).toBeVisible();
    await expect(review).toContainText('Acrylic · 2024');
    await expect(review).toContainText('Available, $120');
    await expect(page.locator('[data-slot="missing-list"]')).toContainText(
        'Nothing is missing',
    );

    // She can leave and come back to the step she was on.
    await page.reload();
    await expect(
        page.getByRole('heading', { level: 2, name: 'Check and finish' }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Put on the site' }).click();
    await expect(page).toHaveURL(new RegExp(`/studio/artwork/${id}/edit$`));
    await expect(page.getByText('is on the site now.')).toBeVisible();

    const stored = await storedPiece(request, id);
    expect(stored.status).toBe('published');
    expect(stored.title).toBe(title);
    expect(stored.slug).toBeTruthy();
    expect(stored.price_cents).toBe(12000);
    const photos = photosInOrder(stored);
    expect(photos).toHaveLength(2);
    expect(photos.map((photo) => photo.state)).toEqual(['live', 'live']);
    expect(photos[0].label).toBe('Front');

    // Its photographs are on the public site now.
    expect((await request.get(photos[0].public_thumbnail)).status()).toBe(200);

    // And the list shows it.
    await page.goto(`/studio/artwork?search=${encodeURIComponent(title)}`);
    const row = page.locator(`[data-piece-id="${id}"]`);
    await expect(row).toContainText('On the site');
    await expect(row).toContainText('Available · $120');
    await expect(row.locator('img')).toBeVisible();
    expect(problems).toEqual([]);
});

test('a draft saves itself and is still there after a reload', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Autosave fox'),
    });

    await openPiece(page, piece.id);
    await page
        .getByRole('textbox', { name: /^A sentence about it/ })
        .fill('Asleep on a warm stone.');
    await page.getByRole('textbox', { name: /^Price/ }).fill('85.5');
    await waitForSaved(page);

    await page.reload();
    await expect(
        page.getByRole('textbox', { name: /^A sentence about it/ }),
    ).toHaveValue('Asleep on a warm stone.');
    await expect(page.getByRole('textbox', { name: /^Price/ })).toHaveValue(
        '85.50',
    );

    const stored = await storedPiece(request, piece.id);
    expect(stored.summary).toBe('Asleep on a warm stone.');
    expect(stored.price_cents).toBe(8550);
    expect(stored.status).toBe('draft');
    expect(problems).toEqual([]);
});

test('a photo added to a piece on the site is not public until Save', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'On the site fox'),
        status: 'published',
    });

    await openPiece(page, piece.id);
    await expect(
        page.getByRole('button', { name: 'Save changes' }),
    ).toBeDisabled();
    await chooser(page).setInputFiles([await drawnImage(page, { seed: 201 })]);
    await waitUntilPrepared(page, 1);
    await expect(photoTiles(page).first()).toContainText(
        'Not on the site until you save',
    );
    await describePhotos(page, ['A drawn circle']);
    await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');

    let stored = await storedPiece(request, piece.id);
    expect(stored.photos).toHaveLength(1);
    expect(stored.photos[0].state).toBe('staged');
    const address = stored.photos[0].public_thumbnail;
    // Not there (the web server answers 403 or 404 for a missing file).
    expect((await request.get(address)).status()).toBeGreaterThanOrEqual(400);

    await page.getByRole('button', { name: 'Save changes' }).click();
    await waitForSaved(page);
    await expect(
        page.getByText('Your changes are saved, and on the site.'),
    ).toBeVisible();
    await expect(photoTiles(page).first()).not.toContainText(
        'Not on the site until you save',
    );

    stored = await storedPiece(request, piece.id);
    expect(stored.photos[0].state).toBe('live');
    expect(stored.photos[0].alt_text).toBe('A drawn circle');
    expect((await request.get(address)).status()).toBe(200);
    expect(problems).toEqual([]);
});

test('Discard changes on a piece on the site lets a new photo go', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Discard fox'),
        status: 'published',
    });

    await openPiece(page, piece.id);
    await chooser(page).setInputFiles([await drawnImage(page, { seed: 251 })]);
    await expect(photoTiles(page)).toHaveCount(1);
    await expect(page.locator('[data-slot="upload-tile"]')).toHaveCount(0, {
        timeout: 30_000,
    });
    await page.getByRole('button', { name: 'Discard changes' }).click();
    await expect(photoTiles(page)).toHaveCount(0);
    await expect(
        page.getByRole('button', { name: 'Removed photos (1)' }),
    ).toBeVisible();

    await expect
        .poll(
            async () =>
                (await storedPiece(request, piece.id)).photos[0]?.removed,
        )
        .toBe(true);
    expect(problems).toEqual([]);
});

test('leaving while a photo is still being sent asks first, and staying lets it arrive', async ({
    page,
    request,
    browserName,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    // Not explained, and not resolved (7 December 2026). In Playwright's
    // WebKit the photo reaches the server empty in 4 or 5 runs of 12
    // ("This file is empty"), and only when a link was pressed and refused
    // while this test held the upload: holding and letting go alone
    // passed 12 of 12, with or without the closing of the tab. Chromium
    // and Firefox never. Whether WebKit or Playwright's hold loses the
    // file is not known: to be tried in real Safari
    // (docs/browser-testing.md).
    test.skip(
        browserName === 'webkit',
        "unexplained: in Playwright's WebKit the held photo arrives empty about 2 times in 5 after a refused link press; needs real Safari",
    );
    const problems = watchForProblems(page);
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Sending fox'),
    });

    await openPiece(page, piece.id);
    const uploads = await holdUploads(page);
    await chooser(page).setInputFiles([await drawnImage(page, { seed: 271 })]);
    await expect.poll(uploads.held).toBe(1);

    // A link: asked first, and staying keeps it on its way.
    await page.getByRole('link', { name: 'All pieces' }).click();
    const leave = page.getByRole('alertdialog', {
        name: 'A photo is still being sent.',
    });
    await expect(leave).toBeVisible();
    await expect(leave).toContainText(
        'If you leave now, it is not added to the piece.',
    );
    await leave.getByRole('button', { name: 'Stay on this page' }).click();
    await expect(page).toHaveURL(new RegExp(editUrl(piece.id)));

    // Closing the tab: the browser asks its own question.
    const asked = page.waitForEvent('dialog');
    await page.close({ runBeforeUnload: true });
    const question = await asked;
    expect(question.type()).toBe('beforeunload');
    await question.dismiss();

    uploads.release();
    await expect(photoTiles(page)).toHaveCount(1, { timeout: 30_000 });
    await expect(page.locator('[data-slot="upload-tile"]')).toHaveCount(0, {
        timeout: 30_000,
    });
    await waitForSaved(page);
    expect(photosInOrder(await storedPiece(request, piece.id))).toHaveLength(1);

    // Nothing on its way now: the link goes at once.
    await page.getByRole('link', { name: 'All pieces' }).click();
    await expect(page).toHaveURL(/\/studio\/artwork$/);
    expect(problems).toEqual([]);
});

test('the wizard: a double click starts one piece, Save as a draft waits for a photo on its way, and a price is checked as the server checks it', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const expected: { status: number; path: string }[] = [];
    const problems = watchForProblems(page, { expected });
    let starts = 0;
    page.on('request', (sent) => {
        if (
            sent.method() === 'POST' &&
            new URL(sent.url()).pathname === '/studio/artwork'
        ) {
            starts++;
        }
    });

    await page.goto('/studio/artwork/add');
    // A double click: the second comes 20 ms after the first, while the
    // first is on its way (without the guard, 0 to 60 ms made two).
    await page
        .getByRole('button', { name: 'Next: What it is' })
        .evaluate(async (button: HTMLButtonElement) => {
            button.click();
            await new Promise((resolve) => setTimeout(resolve, 20));
            button.click();
        });
    await expect(page).toHaveURL(/\/studio\/artwork\/\d+\/add\?step=about/);
    const id = idFromUrl(page.url());
    // The price with a decimal comma is refused by the draft's save.
    expected.push({ status: 422, path: `/studio/artwork/${id}` });
    await page.waitForLoadState('networkidle');
    expect(starts).toBe(1);

    await page
        .getByRole('textbox', { name: /^Title/ })
        .fill(uniqueTitle(testInfo, 'Wizard fox'));

    // A photo on its way when she chooses Save as a draft.
    const step = (name: string) =>
        page
            .getByRole('navigation', { name: 'Steps' })
            .getByRole('button', { name, exact: true });
    await step('Photos').click();
    const uploads = await holdUploads(page);
    await chooser(page).setInputFiles([await drawnImage(page, { seed: 281 })]);
    await expect.poll(uploads.held).toBe(1);
    await step('Check and finish').click();
    await page.getByRole('button', { name: 'Save as a draft' }).click();
    const leave = page.getByRole('alertdialog', {
        name: 'A photo is still being sent.',
    });
    await expect(leave).toBeVisible();
    await leave.getByRole('button', { name: 'Stay on this page' }).click();
    await expect(page).toHaveURL(new RegExp(`/studio/artwork/${id}/add`));
    uploads.release();
    await expect
        .poll(
            async () => photosInOrder(await storedPiece(request, id)).length,
            { timeout: 30_000 },
        )
        .toBe(1);

    // Available, with a decimal comma: missing, in the server's words.
    await step('Selling').click();
    await page.getByRole('radio', { name: 'Available', exact: true }).check();
    await page.getByRole('textbox', { name: /^Price/ }).fill('12,50');
    await step('Check and finish').click();
    const missing = page.locator('[data-slot="missing-list"]');
    await expect(missing).toContainText(
        'Use a point before the cents, such as 12.50.',
    );
    expect((await storedPiece(request, id)).price_cents).toBeNull();

    await step('Selling').click();
    await page.getByRole('textbox', { name: /^Price/ }).fill('12.50');
    await step('Check and finish').click();
    await expect(missing).not.toContainText('price', { ignoreCase: true });
    await expect
        .poll(async () => (await storedPiece(request, id)).price_cents)
        .toBe(1250);

    await page.getByRole('button', { name: 'Save as a draft' }).click();
    await expect(page).toHaveURL(/\/studio\/artwork$/);
    expect(starts).toBe(1);
    expect(problems).toEqual([]);
});

test('photos chosen for a start that did not get through are never sent to another piece', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const title = uniqueTitle(testInfo, 'Other fox');
    const other = await createPiece(request, { title });
    // The start never reaches the studio.
    let refused = false;
    await page.route(
        (url) => url.pathname === '/studio/artwork',
        async (route) => {
            if (route.request().method() === 'POST' && !refused) {
                refused = true;
                await route.abort('failed');

                return;
            }

            await route.continue();
        },
    );

    await page.goto('/studio/artwork/add');
    await chooser(page).setInputFiles([await drawnImage(page, { seed: 291 })]);
    await expect.poll(() => refused).toBe(true);
    await expect(
        page.getByRole('button', { name: 'Next: What it is' }),
    ).toBeEnabled();

    // She gives up and opens another piece, without leaving the studio.
    await page.getByRole('link', { name: 'All pieces' }).click();
    await page.getByLabel('Find a piece by its title').fill(title);
    await page.getByRole('button', { name: 'Find', exact: true }).click();
    await page.getByRole('link', { name: title }).click();
    await expect(page).toHaveURL(new RegExp(editUrl(other.id)));
    await expect(
        page.getByRole('heading', { level: 2, name: 'Photos' }),
    ).toBeVisible();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('[data-slot="upload-tile"]')).toHaveCount(0);
    await expect(photoTiles(page)).toHaveCount(0);
    expect((await storedPiece(request, other.id)).photos).toHaveLength(0);
});

test('Discard changes that the studio could not carry out keeps her changes and says so', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Kept fox'),
        status: 'published',
    });
    const problems = watchForProblems(page, {
        expected: [
            { status: 500, path: `/studio/artwork/${piece.id}/discard` },
        ],
    });

    await openPiece(page, piece.id);
    const discardUrl = new RegExp(`/studio/artwork/${piece.id}/discard$`);
    await page.route(discardUrl, (route) =>
        route.fulfill({ status: 500, body: 'Server error' }),
    );
    const title = page.getByRole('textbox', { name: /^Title/ });
    await title.fill('A title she typed');
    await page.getByRole('button', { name: 'Discard changes' }).click();

    await expect(page.locator('[data-slot="artwork-message"]')).toContainText(
        'Your changes were not discarded: the studio could not be reached. They are still here, as you left them.',
    );
    await expect(title).toHaveValue('A title she typed');
    expect((await storedPiece(request, piece.id)).title).toBe(piece.title);
    await page.unroute(discardUrl);
    expect(problems).toEqual([]);
});

test('a HEIC photo is refused with advice, and the other fields still save', async ({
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
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'HEIC fox'),
    });

    await openPiece(page, piece.id);
    await chooser(page).setInputFiles([heicFile()]);
    const tile = page.locator('[data-slot="upload-tile"]');
    await expect(tile).toHaveAttribute('data-status', 'refused', {
        timeout: 20_000,
    });
    await expect(tile.getByRole('alert')).toContainText('This is a HEIC photo');
    await expect(tile.getByRole('alert')).toContainText('Most compatible');

    await page.getByRole('textbox', { name: /^Made with/ }).fill('Acrylic');
    await waitForSaved(page);
    expect((await storedPiece(request, piece.id)).medium).toBe('Acrylic');

    await tile.getByRole('button', { name: 'OK' }).click();
    await expect(tile).toHaveCount(0);
    expect(problems).toEqual([]);
});

test('photos are reordered by keyboard, removed and restored', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Order fox'),
    });

    await openPiece(page, piece.id);
    await chooser(page).setInputFiles([
        await drawnImage(page, { seed: 301 }),
        await drawnImage(page, { seed: 302 }),
        await drawnImage(page, { seed: 303 }),
    ]);
    await expect(photoTiles(page)).toHaveCount(3, { timeout: 30_000 });
    await expect(page.locator('[data-slot="upload-tile"]')).toHaveCount(0, {
        timeout: 30_000,
    });
    await waitForSaved(page);
    const [first, second, third] = await tileOrder(page);

    // Keyboard only: focus the first photo's Move down and press Enter.
    await page.getByRole('button', { name: 'Move down: photo 1' }).focus();
    await page.keyboard.press('Enter');
    expect(await tileOrder(page)).toEqual([second, first, third]);
    // The focus stays with the moved photo.
    await expect(page.locator(':focus')).toHaveAttribute(
        'id',
        `photo-${first}-down`,
    );
    await page.keyboard.press('Enter');
    expect(await tileOrder(page)).toEqual([second, third, first]);
    await waitForSaved(page);
    expect(
        photosInOrder(await storedPiece(request, piece.id)).map(
            (photo) => photo.id,
        ),
    ).toEqual([second, third, first]);

    // Remove the cover; it waits under Removed photos. The focus goes to
    // the photo now in its place, and it is said.
    await page.getByRole('button', { name: 'Remove: photo 1' }).click();
    expect(await tileOrder(page)).toEqual([third, first]);
    await expect(page.locator(':focus')).toHaveAttribute(
        'id',
        `photo-${third}-remove`,
    );
    await expect(
        page.locator('[data-field="photos"] [aria-live="polite"]'),
    ).toHaveText(
        'Photo 1 removed. It is under Removed photos, where Restore puts it back.',
    );
    await waitForSaved(page);
    expect(
        (await storedPiece(request, piece.id)).photos.find(
            (photo) => photo.id === second,
        )?.removed,
    ).toBe(true);

    await page.getByRole('button', { name: 'Removed photos (1)' }).click();
    await page
        .locator('[data-slot="removed-photos"]')
        .getByRole('button', { name: /^Restore/ })
        .click();
    expect(await tileOrder(page)).toEqual([third, first, second]);
    // The focus goes to the photo restored, and it is said.
    await expect(page.locator(':focus')).toHaveAttribute(
        'id',
        `photo-${second}-heading`,
    );
    await expect(
        page.locator('[data-field="photos"] [aria-live="polite"]'),
    ).toHaveText('Photo restored. It is photo 3 in the list.');
    await waitForSaved(page);
    const stored = await storedPiece(request, piece.id);
    expect(stored.photos.every((photo) => !photo.removed)).toBe(true);
    expect(photosInOrder(stored).map((photo) => photo.id)).toEqual([
        third,
        first,
        second,
    ]);
    expect(problems).toEqual([]);
});

test('a piece goes to the trash and comes back from it', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const title = uniqueTitle(testInfo, 'Trash fox');
    const piece = await createPiece(request, { title });

    await openPiece(page, piece.id);
    await page.getByRole('button', { name: 'Move to trash' }).click();
    const dialog = page.getByRole('alertdialog');
    await expect(dialog).toContainText('Nothing is deleted');
    await dialog.getByRole('button', { name: 'Move to trash' }).click();
    await expect(page).toHaveURL(/\/studio\/artwork$/);
    expect((await storedPiece(request, piece.id)).deleted_at).not.toBeNull();

    await page.getByRole('link', { name: /^Trash/ }).click();
    await expect(page).toHaveURL(/state=trash/);
    await page.getByRole('button', { name: `Restore ${title}` }).click();
    await expect(
        page.getByText(`“${title}” is back with your pieces.`),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: `Restore ${title}` }),
    ).toHaveCount(0);
    expect((await storedPiece(request, piece.id)).deleted_at).toBeNull();
    expect(problems).toEqual([]);
});

test('prints are added, reordered, corrected and removed', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Prints fox'),
    });
    // The draft's save of a price that is not a number is refused (422),
    // as it should be, and the field says so.
    const problems = watchForProblems(page, {
        expected: [{ status: 422, path: `/studio/artwork/${piece.id}` }],
    });

    await openPiece(page, piece.id);
    await page
        .getByRole('button', { name: 'Offer prints of this piece' })
        .click();
    const adding = page.locator('[data-slot="print-new"]');
    await expect(adding.getByRole('textbox', { name: /^Size/ })).toBeFocused();

    // Incomplete: said plainly, nothing added.
    await adding.getByRole('textbox', { name: /^Size/ }).fill('A4');
    await adding
        .getByRole('textbox', { name: /^Price in dollars/ })
        .fill('forty');
    await adding.getByRole('button', { name: 'Add this print' }).click();
    await expect(adding).toContainText(
        'The price must be a number, such as 45.',
    );

    await adding.getByRole('textbox', { name: /^Price in dollars/ }).fill('45');
    await adding.getByRole('button', { name: 'Add this print' }).click();
    await page.getByRole('button', { name: 'Add another print' }).click();
    await adding.getByRole('textbox', { name: /^Size/ }).fill('A3');
    await adding.getByRole('textbox', { name: /^Price in dollars/ }).fill('60');
    await adding.getByRole('textbox', { name: /^How many/ }).fill('5');
    await adding.getByRole('button', { name: 'Add this print' }).click();
    await waitForSaved(page);

    let stored = await storedPiece(request, piece.id);
    expect(
        stored.prints.map((row) => [row.label, row.price_cents, row.stock]),
    ).toEqual([
        ['A4', 4500, null],
        ['A3', 6000, 5],
    ]);

    await page.getByRole('button', { name: 'Move up: A3' }).click();
    const rows = page.locator('[data-slot="print-row"]');
    await rows
        .nth(1)
        .getByRole('textbox', { name: /^Price in dollars/ })
        .fill('fifty');
    await expect(rows.nth(1)).toContainText(
        'The price must be a number, such as 120.',
        {
            timeout: 20_000,
        },
    );
    await rows
        .nth(1)
        .getByRole('textbox', { name: /^Price in dollars/ })
        .fill('50');
    await waitForSaved(page);
    stored = await storedPiece(request, piece.id);
    expect(stored.prints.map((row) => [row.label, row.price_cents])).toEqual([
        ['A3', 6000],
        ['A4', 5000],
    ]);

    await page.getByRole('button', { name: 'Remove: A3' }).click();
    await waitForSaved(page);
    stored = await storedPiece(request, piece.id);
    expect(stored.prints.map((row) => row.label)).toEqual(['A4']);
    expect(problems).toEqual([]);
});

test('a new print keeps its number when renamed straight after it was saved, and a message stays with its print when it moves', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Numbered prints fox'),
    });
    // The draft's save of a price that is not a number is refused (422).
    const problems = watchForProblems(page, {
        expected: [{ status: 422, path: `/studio/artwork/${piece.id}` }],
    });

    await openPiece(page, piece.id);
    await page
        .getByRole('button', { name: 'Offer prints of this piece' })
        .click();
    const adding = page.locator('[data-slot="print-new"]');
    const addPrint = async (size: string, price: string) => {
        await adding.getByRole('textbox', { name: /^Size/ }).fill(size);
        await adding
            .getByRole('textbox', { name: /^Price in dollars/ })
            .fill(price);
        await adding.getByRole('button', { name: 'Add this print' }).click();
        await waitForSaved(page);
    };
    await addPrint('A4', '45');
    const [a4] = (await storedPiece(request, piece.id)).prints;

    // Renamed at once: the same print, not a new one in its place.
    const rows = page.locator('[data-slot="print-row"]');
    await rows.nth(0).getByRole('textbox', { name: /^Size/ }).fill('A4 large');
    await waitForSaved(page);
    let stored = await storedPiece(request, piece.id);
    expect(stored.prints.map((row) => [row.id, row.label])).toEqual([
        [a4.id, 'A4 large'],
    ]);

    await page.getByRole('button', { name: 'Add another print' }).click();
    await addPrint('A3', '60');
    await rows
        .nth(1)
        .getByRole('textbox', { name: /^Price in dollars/ })
        .fill('fifty');
    await expect(rows.nth(1)).toContainText(
        'The price must be a number, such as 120.',
        { timeout: 20_000 },
    );

    // Its print moves up before the next answer comes: the message moves
    // with it, never onto the other print.
    let release = () => {};
    const released = new Promise<void>((resolve) => {
        release = resolve;
    });
    const saves = new RegExp(`/studio/artwork/${piece.id}$`);
    await page.route(saves, async (route) => {
        await released;
        await route.continue();
    });
    await page.getByRole('button', { name: 'Move up: A3' }).click();
    await expect(rows.nth(0)).toContainText(
        'The price must be a number, such as 120.',
    );
    await expect(rows.nth(1)).not.toContainText('The price must be');
    release();
    await page.unroute(saves);

    await rows
        .nth(0)
        .getByRole('textbox', { name: /^Price in dollars/ })
        .fill('50');
    await waitForSaved(page);
    stored = await storedPiece(request, piece.id);
    expect(
        stored.prints.map((row) => [row.id, row.label, row.price_cents]),
    ).toEqual([
        [stored.prints[0].id, 'A3', 5000],
        [a4.id, 'A4 large', 4500],
    ]);
    expect(problems).toEqual([]);
});

/**
 * How the screens look and fit at each width: no sideways scrolling, no
 * control smaller than 44 pixels, no picture cropped. Screenshots are kept
 * in storage/app/browser/screenshots/ to look at.
 */
test('the artwork screens fit at this width', async ({
    page,
    request,
}, testInfo) => {
    mkdirSync(SHOTS, { recursive: true });
    const problems = watchForProblems(page);
    const project = testInfo.project.name;
    const piece = await createPiece(request, {
        title: uniqueTitle(
            testInfo,
            'A rather long title for a fox asleep on a stone',
        ),
    });

    const check = async (name: string) => {
        await settle(page);
        // Every picture in before the screen is left: a picture still on
        // its way then is cancelled, which is reported as a problem. (Seen
        // in Firefox, which asks for a picture below the window later
        // than Chromium does.)
        await loadEverything(page);
        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(
            overflow,
            `${name} at ${project}: no sideways scrolling`,
        ).toBeLessThanOrEqual(0);

        const small = await page.locator('main').evaluate((main) =>
            Array.from(
                main.querySelectorAll<HTMLElement>(
                    'button, a[href], input[type="radio"], input[type="checkbox"]',
                ),
            )
                .filter((element) => {
                    const box = element.getBoundingClientRect();
                    const style = getComputedStyle(element);

                    if (
                        box.width === 0 ||
                        style.visibility === 'hidden' ||
                        element.closest('.sr-only')
                    ) {
                        return false;
                    }

                    // A radio or checkbox counts by the label around it; a
                    // link stretched over its row (::after) by the row.
                    const stretched =
                        getComputedStyle(element, '::after').position ===
                        'absolute';
                    const target = element.matches('input')
                        ? (element.closest('label') ?? element)
                        : stretched
                          ? (element.closest('li') ?? element)
                          : element;
                    const area = target.getBoundingClientRect();

                    // Links inside a sentence or list of messages are exempt
                    // (WCAG 2.5.8, inline targets).
                    if (
                        element.matches('a') &&
                        element.closest(
                            '[data-slot="missing-list"], [data-slot="artwork-message"]',
                        )
                    ) {
                        return false;
                    }

                    return area.height < 44;
                })
                .map(
                    (element) =>
                        `${element.tagName.toLowerCase()} "${(element.getAttribute('aria-label') ?? element.textContent ?? '').trim().slice(0, 40)}" ${Math.round(element.getBoundingClientRect().height)}px`,
                ),
        );
        expect(small, `${name} at ${project}: touch targets of 44px`).toEqual(
            [],
        );

        const cropped = await page.locator('main img').evaluateAll((images) =>
            images
                .filter((element) => {
                    const image = element as HTMLImageElement;
                    const fit = getComputedStyle(image).objectFit;

                    if (fit === 'cover') {
                        return true;
                    }

                    // Stretched to a box of another shape is not cropped, but
                    // is as wrong.
                    return (
                        fit === 'fill' &&
                        image.naturalWidth > 0 &&
                        image.clientHeight > 0 &&
                        Math.abs(
                            image.clientWidth / image.clientHeight -
                                image.naturalWidth / image.naturalHeight,
                        ) > 0.02
                    );
                })
                .map((image) => (image as HTMLImageElement).src),
        );
        expect(cropped, `${name} at ${project}: no picture cropped`).toEqual(
            [],
        );

        await page.screenshot({
            path: `${SHOTS}/artwork--${name}--${project}.png`,
            fullPage: true,
        });
    };

    await page.goto(editUrl(piece.id));
    await chooser(page).setInputFiles([
        await drawnImage(page, {
            seed: 400 + project.length,
            width: 400,
            height: 200,
        }),
        await drawnImage(page, {
            seed: 410 + project.length,
            type: 'image/jpeg',
            width: 200,
            height: 400,
        }),
    ]);
    await waitUntilPrepared(page, 2);
    await page
        .getByRole('button', { name: 'Offer prints of this piece' })
        .click();
    await page
        .locator('[data-slot="print-new"]')
        .getByRole('textbox', { name: /^Size/ })
        .fill('A4');
    await page
        .locator('[data-slot="print-new"]')
        .getByRole('textbox', { name: /^Price in dollars/ })
        .fill('45');
    await page.getByRole('button', { name: 'Add this print' }).click();
    await waitForSaved(page);
    await check('edit-draft');

    await page.goto(
        `/studio/artwork?search=${encodeURIComponent('A rather long title')}`,
    );
    await check('list');

    await page.goto(`/studio/artwork/${piece.id}/add?step=review`);
    await expect(page.locator('[data-slot="piece-review"]')).toBeVisible();
    await check('wizard-review');

    await page.goto('/studio/artwork/add');
    await check('wizard-start');

    expect(problems).toEqual([]);
});
