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
import { accessibilityFindings } from './a11y-support';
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

    // A new piece starts as shown only; "For sale" brings out the rest,
    // with Available already chosen.
    await page.getByRole('button', { name: 'Next: Selling' }).click();
    await expect(
        page.getByRole('radio', { name: 'Shown only / Not for sale' }),
    ).toBeChecked();
    await expect(page.getByRole('textbox', { name: /^Price/ })).toHaveCount(0);
    await page.getByRole('radio', { name: 'For sale', exact: true }).check();
    await expect(
        page.getByRole('radio', { name: 'Available', exact: true }),
    ).toBeChecked();
    await page.getByRole('textbox', { name: /^Price/ }).fill('120');

    await page.getByRole('button', { name: 'Next: Check and finish' }).click();
    await waitForSaved(page);
    const review = page.locator('[data-slot="piece-review"]');
    await expect(review.getByRole('heading', { name: title })).toBeVisible();
    await expect(review).toContainText('Acrylic · 2024');
    await expect(review).toContainText('For sale, Available, $120');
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
    await page.getByRole('radio', { name: 'For sale', exact: true }).check();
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
    await page.getByRole('radio', { name: 'For sale', exact: true }).check();
    await expect(
        page.getByRole('radio', { name: 'Available', exact: true }),
    ).toBeChecked();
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

    await page.getByRole('button', { name: 'Status: All' }).click();
    await page.getByRole('menuitemradio', { name: /^Trash/ }).click();
    await expect(page).toHaveURL(/state=trash/);
    await expect(page.locator('[data-slot="trash-note"]')).toContainText(
        'This is the Trash.',
    );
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

    // And with "For sale" chosen, which brings out more.
    await page.getByRole('radio', { name: 'For sale', exact: true }).check();
    await expect(
        page.getByRole('group', { name: 'Is it still available?' }),
    ).toBeVisible();
    await check('edit-draft-for-sale');
    await page
        .getByRole('radio', { name: 'Shown only / Not for sale' })
        .check();
    await waitForSaved(page);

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

test('the selling question: shown only or for sale, and what each brings out', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const title = uniqueTitle(testInfo, 'Offered heron');
    const piece = await createPiece(request, { title });

    await openPiece(page, piece.id);
    const selling = page.locator('[data-section="selling"]');
    const question = selling.getByRole('group', {
        name: 'Is the original for sale?',
    });
    const shown = question.getByRole('radio', {
        name: 'Shown only / Not for sale',
    });
    const forSale = question.getByRole('radio', {
        name: 'For sale',
        exact: true,
    });
    const details = selling.locator('[data-slot="for-sale-details"]');

    // A new piece: shown only, with nothing more asked. Prints are there
    // all the same.
    await expect(shown).toBeChecked();
    await expect(details).toHaveCount(0);
    await expect(selling.getByRole('textbox', { name: /^Price/ })).toHaveCount(
        0,
    );
    await expect(
        selling.getByRole('button', { name: 'Offer prints of this piece' }),
    ).toBeVisible();
    let stored = await storedPiece(request, piece.id);
    expect([stored.sales_method, stored.availability]).toEqual([
        'display_only',
        'not_for_sale',
    ]);

    // "For sale", by keyboard: the rest appears, the focus stays on the
    // choice, and what appeared is said.
    await shown.focus();
    await page.keyboard.press('ArrowDown');
    await expect(forSale).toBeChecked();
    await expect(forSale).toBeFocused();
    await expect(details).toBeVisible();
    await expect(selling.getByRole('status')).toHaveText(
        'For sale. Whether it is still available, and its price, are shown below.',
    );
    const available = details.getByRole('group', {
        name: 'Is it still available?',
    });
    await expect(
        available.getByRole('radio', { name: 'Available' }),
    ).toBeChecked();
    await expect(available.getByRole('radio')).toHaveCount(2);
    await expect(
        details.getByRole('textbox', {
            name: /^Price in dollars \(required\)/,
        }),
    ).toBeVisible();
    await details.getByRole('textbox', { name: /^Price/ }).fill('85');
    await waitForSaved(page);
    stored = await storedPiece(request, piece.id);
    expect([
        stored.sales_method,
        stored.availability,
        stored.price_cents,
    ]).toEqual(['fixed_price', 'available', 8500]);

    // Sold: still for sale, and the price is no longer needed.
    await available.getByRole('radio', { name: 'Sold' }).check();
    await expect(
        details.getByRole('textbox', {
            name: /^Price in dollars \(optional\)/,
        }),
    ).toBeVisible();
    await waitForSaved(page);

    // Back to shown only: the details go, sold stays on record and is
    // said, and the price she typed is kept for later.
    await shown.check();
    await expect(details).toHaveCount(0);
    await expect(selling.locator('[data-slot="sold-note"]')).toContainText(
        'Your records say this piece was sold.',
    );
    await waitForSaved(page);
    stored = await storedPiece(request, piece.id);
    expect([
        stored.sales_method,
        stored.availability,
        stored.price_cents,
    ]).toEqual(['display_only', 'sold', 8500]);

    // For sale again, and available; then shown only: no longer available.
    await forSale.check();
    await expect(available.getByRole('radio', { name: 'Sold' })).toBeChecked();
    await expect(details.getByRole('textbox', { name: /^Price/ })).toHaveValue(
        '85',
    );
    await available.getByRole('radio', { name: 'Available' }).check();
    await waitForSaved(page);
    await shown.check();
    await expect(selling.locator('[data-slot="sold-note"]')).toHaveCount(0);
    await waitForSaved(page);
    stored = await storedPiece(request, piece.id);
    expect([stored.sales_method, stored.availability]).toEqual([
        'display_only',
        'not_for_sale',
    ]);

    // The list says nothing of selling for it.
    await page.goto(`/studio/artwork?search=${encodeURIComponent(title)}`);
    const row = page.locator(`[data-piece-id="${piece.id}"]`);
    await expect(row).toBeVisible();
    await expect(row).not.toContainText('$85');
    await expect(row).not.toContainText('Available');
    expect(problems).toEqual([]);
});

test('Featured on the home page is in plain view under the title, saves with the piece and does not put it on the site', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const title = uniqueTitle(testInfo, 'Featured heron');
    const piece = await createPiece(request, { title });

    await openPiece(page, piece.id);
    const about = page.locator('[data-section="about"]');
    const featured = about.getByRole('checkbox', {
        name: 'Featured on the home page',
    });

    // Seen without opening anything, straight after the title.
    await expect(featured).toBeVisible();
    expect(
        (
            await about
                .locator('[data-field]')
                .evaluateAll((fields) =>
                    fields.map((field) => field.getAttribute('data-field')),
                )
        ).slice(0, 3),
    ).toEqual(['title', 'is_featured', 'category_id']);
    await expect(featured).not.toBeChecked();
    await expect(featured).toHaveAttribute('id', 'artwork-featured');
    await expect(
        page.locator('[data-section="details"] [data-field="is_featured"]'),
    ).toHaveCount(0);
    await expect(about.locator('#artwork-featured-hint')).toContainText(
        'once it is on the site',
    );
    await expect(about.locator('#artwork-featured-hint')).toContainText(
        'in the order of your artwork list',
    );

    await featured.check();
    await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
        timeout: 20_000,
    });

    let stored = await storedPiece(request, piece.id);
    expect(Number(stored.is_featured)).toBe(1);
    // Still a draft: featuring is not publishing.
    expect(stored.status).toBe('draft');
    expect(stored.published_at).toBeNull();

    await page.reload();
    await expect(featured).toBeChecked();

    // The piece is flagged beside its status, and so is its row in the list.
    await expect(
        page.locator('[data-slot="piece-flags"] [data-flag="featured"]'),
    ).toHaveText('Featured');
    await page.goto(`/studio/artwork?search=${encodeURIComponent(title)}`);
    await expect(
        page.locator(`[data-piece-id="${piece.id}"] [data-flag="featured"]`),
    ).toHaveText('Featured');

    await openPiece(page, piece.id);
    await featured.uncheck();
    await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
        timeout: 20_000,
    });
    stored = await storedPiece(request, piece.id);
    expect(Number(stored.is_featured)).toBe(0);
    expect(problems).toEqual([]);
});

test('“Featured only” sits beside the sentence’s label, says what it does, and keeps the sentence for the home page', async ({
    page,
    request,
}, testInfo) => {
    const problems = watchForProblems(page);
    const title = uniqueTitle(testInfo, 'Featured only heron');
    const piece = await createPiece(request, { title });

    await openPiece(page, piece.id);
    const field = page.locator('[data-section="about"] [data-field="summary"]');
    const sentence = field.getByRole('textbox', {
        name: /^A sentence about it/,
    });
    const only = field.getByRole('checkbox', { name: 'Featured only' });
    const hint = field.locator('#artwork-summary-hint');

    // The example is in the empty box; the line above says where the
    // sentence is shown.
    await expect(sentence).toHaveAttribute(
        'placeholder',
        'e.g. A sleeping fox on a smooth beach stone.',
    );
    await expect(hint).toHaveText(
        'Shown under the title and as the featured text.',
    );
    await expect(only).not.toBeChecked();
    await expect(only).toHaveAccessibleDescription(
        'Hide this from art listing and show only as featured text',
    );

    // In line with the label and at the field's right edge, where there
    // is room for both; on a phone it takes the line below, at the left.
    const boxes = await field.evaluate((element) => {
        const label = element.querySelector('label[for="artwork-summary"]')!;
        const tick = element.querySelector(
            '[data-field="summary_featured_only"] label',
        )!;
        const box = element.querySelector('textarea')!;
        const [l, t, b] = [label, tick, box].map((part) =>
            part.getBoundingClientRect(),
        );

        return {
            sameLine: Math.abs(l.top + l.height / 2 - (t.top + t.height / 2)),
            fromRight: Math.abs(b.right - t.right),
            tickHeight: t.height,
            sideways:
                document.documentElement.scrollWidth >
                document.documentElement.clientWidth,
        };
    });
    expect(boxes.tickHeight).toBeGreaterThanOrEqual(44);
    expect(boxes.sideways).toBe(false);

    if (testInfo.project.name === 'desktop') {
        expect(boxes.fromRight).toBeLessThanOrEqual(1);
        expect(boxes.sameLine).toBeLessThanOrEqual(2);
        // The tooltip, for a mouse.
        await only.hover();
        await expect(page.getByRole('tooltip')).toHaveText(
            'Hide this from art listing and show only as featured text',
        );
        await page.mouse.move(0, 0);
    }

    // The other examples are in their boxes too, and gone from the lines
    // above them.
    const details = page.locator('[data-section="details"]');
    for (const [name, example] of [
        [/^Year/, 'e.g. 2024 or about 2010'],
        [/^Size/, 'e.g. 8 x 6 cm'],
        [/^Made with/, 'e.g. Acrylic paint'],
        [/^Painted on/, 'e.g. Beach stone or canvas'],
    ] as const) {
        await expect(details.getByRole('textbox', { name })).toHaveAttribute(
            'placeholder',
            example,
        );
    }
    await expect(details).not.toContainText('Such as');
    mkdirSync(SHOTS, { recursive: true });
    await details.screenshot({
        path: `${SHOTS}/artwork--placeholders--${testInfo.project.name}.png`,
    });

    await sentence.fill('A grey heron waits in the shallows.');
    await only.check();
    await expect(hint).toHaveText(
        'Shown as the featured text only, not under the title.',
    );
    await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
        timeout: 20_000,
    });
    expect(
        Number((await storedPiece(request, piece.id)).summary_featured_only),
    ).toBe(1);
    expect(await accessibilityFindings(page)).toEqual([]);
    mkdirSync(SHOTS, { recursive: true });
    await field.screenshot({
        path: `${SHOTS}/artwork--featured-only--${testInfo.project.name}.png`,
    });

    await page.reload();
    await expect(only).toBeChecked();
    await only.uncheck();
    await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
        timeout: 20_000,
    });
    expect(
        Number((await storedPiece(request, piece.id)).summary_featured_only),
    ).toBe(0);
    expect(problems).toEqual([]);
});

test('View on site opens the public page in another tab, and is switched off for a piece visitors cannot see', async ({
    page,
    request,
}, testInfo) => {
    desktopOnly(testInfo.project.name);
    const problems = watchForProblems(page);
    const title = uniqueTitle(testInfo, 'Viewed fox');
    const piece = await createPiece(request, { title });

    // A draft: switched off, saying why; pressing it goes nowhere.
    await openPiece(page, piece.id);
    const view = page.locator('[data-slot="view-on-site"]');
    const off = view.getByRole('button', { name: 'View on site' });
    await expect(off).toHaveAttribute('aria-disabled', 'true');
    await expect(view).toContainText('Not on the site yet.');
    await expect(view.getByRole('link')).toHaveCount(0);
    await off.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(
        new RegExp(`/studio/artwork/${piece.id}/edit$`),
    );

    // Ready and put on the site: the action becomes a link to its page.
    await chooser(page).setInputFiles(await drawnImage(page, { seed: 77 }));
    await waitUntilPrepared(page, 1);
    await describePhotos(page, ['A drawn circle']);
    await page
        .locator('[data-field="category_id"] input[type="radio"]')
        .first()
        .check();
    await waitForSaved(page);
    await page.getByRole('button', { name: 'Put on the site' }).click();
    await expect(page.getByText('is on the site now.')).toBeVisible();
    const slug = (await storedPiece(request, piece.id)).slug as string;
    const link = view.getByRole('link', { name: /^View on site/ });
    await expect(link).toHaveAttribute('href', new RegExp(`/artwork/${slug}$`));
    await expect(link).toHaveAttribute('target', '_blank');
    await expect(link).toHaveAttribute('rel', 'noopener');

    // With a change not yet saved it says what the site shows, opens the
    // page in a tab of its own, and neither asks about the change nor
    // loses it.
    const summary = page.getByRole('textbox', { name: /^A sentence about it/ });
    await summary.fill('Typed and not saved yet.');
    await expect(view).toContainText(
        'The site shows the piece as it was last saved.',
    );
    const [tab] = await Promise.all([
        page.context().waitForEvent('page'),
        link.click(),
    ]);
    await tab.waitForLoadState('domcontentloaded');
    await expect(tab).toHaveURL(new RegExp(`/artwork/${slug}$`));
    await expect(
        tab.getByRole('heading', { level: 1, name: title }),
    ).toBeVisible();
    await expect(tab.locator('body')).not.toContainText(
        'Typed and not saved yet.',
    );
    await tab.close();
    await expect(page.getByRole('alertdialog')).toHaveCount(0);
    await expect(page).toHaveURL(
        new RegExp(`/studio/artwork/${piece.id}/edit$`),
    );
    await expect(summary).toHaveValue('Typed and not saved yet.');
    await page.getByRole('button', { name: 'Discard changes' }).click();

    // Hidden: switched off again, in its own words.
    await page.getByRole('button', { name: 'Hide it' }).click();
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Hide it' })
        .click();
    await expect(view).toContainText('Hidden from the site.');
    await expect(view.getByRole('link')).toHaveCount(0);
    expect((await page.request.get(`/artwork/${slug}`)).status()).toBe(404);
    expect(problems).toEqual([]);
});
