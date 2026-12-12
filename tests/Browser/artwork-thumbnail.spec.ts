import type { Locator, Page } from '@playwright/test';
import { expect } from '@playwright/test';
import { accessibilityFindings } from './a11y-support';
import {
    chooser,
    createPiece,
    describePhotos,
    drawnImage,
    editUrl,
    saveState,
    storedPiece,
    waitUntilPrepared,
} from './artwork-support';
import type { StoredPiece } from './artwork-support';
import { signedInAs, test } from './auth';
import { uniqueTitle } from './saving';
import { watchForProblems } from './support';

/**
 * A piece's authored thumbnail (docs/plans/thumbnail-authoring.md): the
 * editor's two panes, which draw from and change one crop; every pointer
 * action's keyboard and number-field alternative; and what visitors see of
 * it, in the gallery, on the home page and on the piece's own page, before
 * and after Save.
 *
 * Every photograph is drawn on the spot, 600 by 400 pixels, so a square
 * crop is two thirds of its width. The e2e instance's queue worker makes
 * the thumbnail's files, as it makes a photograph's sizes.
 */
test.use({ storageState: signedInAs('editor') });
test.describe.configure({ timeout: 180_000 });

type Crop = { x: number; y: number; width: number; height: number };

const PHOTO = { width: 600, height: 400 };

const dialog = (page: Page) =>
    page.getByRole('dialog', { name: 'Edit thumbnail' });
const design = (page: Page) => page.locator('[data-slot="thumbnail-design"]');
const cropBox = (page: Page) => page.locator('[data-slot="thumbnail-crop"]');
const handle = (page: Page, name: string) =>
    page.locator(`[data-slot="thumbnail-handle"][data-handle="${name}"]`);
const preview = (page: Page) => page.locator('[data-slot="thumbnail-preview"]');
const panel = (page: Page) => page.locator('[data-field="thumbnail"]');

async function cropOf(page: Page): Promise<Crop> {
    const [x, y, width, height] = (
        (await design(page).getAttribute('data-crop')) ?? ''
    )
        .split(',')
        .map(Number);

    return { x, y, width, height };
}

/** Width over height of the crop, in pixels of the photograph. */
function ratioOf(crop: Crop): number {
    return (crop.width * PHOTO.width) / (crop.height * PHOTO.height);
}

async function boxOf(locator: Locator) {
    const box = await locator.boundingBox();
    expect(box).not.toBeNull();

    return box as NonNullable<typeof box>;
}

/** Presses on the middle of the element, moves by the distance in steps, and lets go. */
async function dragBy(
    page: Page,
    locator: Locator,
    dx: number,
    dy: number,
    { shift = false }: { shift?: boolean } = {},
): Promise<void> {
    const box = await boxOf(locator);
    const x = box.x + box.width / 2;
    const y = box.y + box.height / 2;

    if (shift) {
        await page.keyboard.down('Shift');
    }

    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.mouse.move(x + dx / 2, y + dy / 2, { steps: 4 });
    await page.mouse.move(x + dx, y + dy, { steps: 4 });
    await page.mouse.up();

    if (shift) {
        await page.keyboard.up('Shift');
    }
}

/** Where the first element lies on the second, as fractions of it, measured in one moment. */
async function placeOn(
    page: Page,
    inner: string,
    outer: string,
): Promise<Crop & { shape: number }> {
    return page.evaluate(
        ([inner, outer]) => {
            const a = document.querySelector(inner)?.getBoundingClientRect();
            const b = document.querySelector(outer)?.getBoundingClientRect();

            if (!a || !b) {
                throw new Error(`Missing ${inner} or ${outer}`);
            }

            return {
                x: (a.x - b.x) / b.width,
                y: (a.y - b.y) / b.height,
                width: a.width / b.width,
                height: a.height / b.height,
                shape: a.width / a.height,
            };
        },
        [inner, outer],
    );
}

function expectSamePlace(found: Crop, crop: Crop): void {
    expect(found.x).toBeCloseTo(crop.x, 2);
    expect(found.y).toBeCloseTo(crop.y, 2);
    expect(found.width).toBeCloseTo(crop.width, 2);
    expect(found.height).toBeCloseTo(crop.height, 2);
}

/** The preview shows exactly the crop: the photograph placed behind its frame. */
async function expectPreviewShows(page: Page, crop: Crop): Promise<void> {
    const found = await placeOn(
        page,
        '[data-slot="thumbnail-preview"]',
        '[data-slot="thumbnail-preview"] img',
    );

    expect(found.shape).toBeCloseTo(ratioOf(crop), 1);
    expectSamePlace(found, crop);
}

/** The crop box lies on the photograph exactly where the crop says. */
async function expectBoxShows(page: Page, crop: Crop): Promise<void> {
    expectSamePlace(
        await placeOn(
            page,
            '[data-slot="thumbnail-crop"]',
            '[data-slot="thumbnail-design"]',
        ),
        crop,
    );
}

async function waitForSaved(page: Page): Promise<void> {
    await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
        timeout: 20_000,
    });
}

/** A piece with drawn photographs, each described, open in its editor. */
async function pieceWithPhotos(
    page: Page,
    piece: StoredPiece,
    seeds: number[],
): Promise<void> {
    await page.goto(editUrl(piece.id));
    await expect(
        page.getByRole('heading', { level: 2, name: 'Photos' }),
    ).toBeVisible();

    const files = [];

    for (const seed of seeds) {
        files.push(await drawnImage(page, { seed, ...PHOTO }));
    }

    await chooser(page).setInputFiles(files);
    await waitUntilPrepared(page, seeds.length);
    await describePhotos(
        page,
        seeds.map((seed) => `Drawn circle ${seed}`),
    );
}

/** Until the queue has made the files of the thumbnail as it is defined now. */
async function thumbnailMade(
    request: Parameters<typeof storedPiece>[0],
    id: number,
): Promise<NonNullable<StoredPiece['thumbnail']>> {
    await expect
        .poll(
            async () => {
                const thumbnail = (await storedPiece(request, id)).thumbnail;

                return thumbnail?.render_state === 'ready' && thumbnail.current;
            },
            { timeout: 60_000 },
        )
        .toBe(true);

    return (await storedPiece(request, id)).thumbnail as NonNullable<
        StoredPiece['thumbnail']
    >;
}

const tokenOf = (address: string) => address.split('/').slice(-2)[0];

test('the two panes draw from and change one crop', async ({
    page,
    request,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
    const problems = watchForProblems(page);
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Thumbnail heron'),
    });
    await pieceWithPhotos(page, piece, [611, 612]);
    await waitForSaved(page);

    await expect(panel(page)).toContainText(
        'press “Use as thumbnail” under that photo',
    );
    await page
        .getByRole('button', { name: 'Use as thumbnail: photo 1' })
        .click();
    await expect(dialog(page)).toBeVisible();

    // It opens with the largest square, in the middle; the box has the focus.
    const opened = await cropOf(page);
    expect(opened).toEqual({ x: 0.166667, y: 0, width: 0.666667, height: 1 });
    await expect(cropBox(page)).toBeFocused();
    await expect(page.getByRole('radio', { name: 'Square' })).toBeChecked();
    await expectBoxShows(page, opened);
    await expectPreviewShows(page, opened);
    expect(await accessibilityFindings(page)).toEqual([]);

    // Dragging the box moves the crop, and the preview follows.
    let pane = await boxOf(design(page));
    await dragBy(page, cropBox(page), -0.1 * pane.width, 0);
    let crop = await cropOf(page);
    expect(crop.x).toBeCloseTo(0.066667, 2);
    expect(crop.width).toBe(opened.width);
    await expectPreviewShows(page, crop);

    // It stops at the photograph's edge.
    await dragBy(page, cropBox(page), -0.5 * pane.width, 0);
    expect((await cropOf(page)).x).toBe(0);

    // A square keeps its shape from a corner: both sides shrink together.
    await dragBy(page, handle(page, 'se'), -0.15 * pane.width, 0);
    crop = await cropOf(page);
    expect(crop.width).toBeCloseTo(0.516667, 2);
    expect(ratioOf(crop)).toBeCloseTo(1, 2);
    await expectPreviewShows(page, crop);

    // Free: an edge moves on its own…
    await page.getByRole('radio', { name: 'Free' }).click();
    const before = await cropOf(page);
    await dragBy(page, handle(page, 'e'), 0.1 * pane.width, 0);
    crop = await cropOf(page);
    expect(crop.width).toBeCloseTo(before.width + 0.1, 2);
    expect(crop.height).toBe(before.height);
    await dragBy(page, handle(page, 's'), 0, -0.1 * pane.height);
    crop = await cropOf(page);
    expect(crop.height).toBeCloseTo(before.height - 0.1, 2);
    expect(crop.width).toBeCloseTo(before.width + 0.1, 2);
    await expectPreviewShows(page, crop);

    // …and Shift keeps the shape it had when the drag began.
    const shape = ratioOf(crop);
    await dragBy(page, handle(page, 'se'), -0.2 * pane.width, 0, {
        shift: true,
    });
    crop = await cropOf(page);
    expect(crop.width).toBeCloseTo(before.width + 0.1 - 0.2, 2);
    expect(ratioOf(crop)).toBeCloseTo(shape, 2);
    await expectBoxShows(page, crop);
    await expectPreviewShows(page, crop);

    // Dragging the picture in the preview moves the same crop the other way.
    await dragBy(page, cropBox(page), 0.3 * pane.width, 0.1 * pane.height);
    const placed = await cropOf(page);
    const frame = await boxOf(preview(page));
    await dragBy(page, preview(page), 0.25 * frame.width, 0.2 * frame.height);
    crop = await cropOf(page);
    expect(crop.x).toBeCloseTo(placed.x - 0.25 * placed.width, 2);
    expect(crop.y).toBeCloseTo(placed.y - 0.2 * placed.height, 2);
    expect(crop.width).toBe(placed.width);
    await expectBoxShows(page, crop);

    // The proportions offered.
    for (const [name, ratio] of [
        ['Wide', 4 / 3],
        ['Tall', 3 / 4],
        ['Same as photo', 3 / 2],
        ['Square', 1],
    ] as const) {
        await page.getByRole('radio', { name }).click();
        crop = await cropOf(page);
        expect(ratioOf(crop), name).toBeCloseTo(ratio, 2);
        await expectPreviewShows(page, crop);
    }

    // The oval mask, in both panes.
    await page.getByRole('radio', { name: 'Oval' }).click();
    await expect(preview(page)).toHaveCSS('clip-path', /ellipse/);
    await expect(
        page.locator('[data-slot="thumbnail-mask-outline"]'),
    ).toHaveCSS('border-top-left-radius', '50%');

    // A smaller window: the same crop, drawn where it belongs.
    crop = await cropOf(page);
    const size = page.viewportSize();
    await page.setViewportSize({ width: 900, height: 620 });
    expect(await cropOf(page)).toEqual(crop);
    await expectBoxShows(page, crop);
    await expectPreviewShows(page, crop);
    pane = await boxOf(design(page));
    await dragBy(page, cropBox(page), 0.05 * pane.width, 0);
    expect((await cropOf(page)).x).toBeCloseTo(crop.x + 0.05, 2);
    await page.setViewportSize(size ?? { width: 1280, height: 720 });

    // Reset returns to what it opened with; Cancel keeps nothing.
    await page.getByRole('button', { name: 'Reset' }).click();
    expect(await cropOf(page)).toEqual(opened);
    await expect(page.getByRole('radio', { name: 'No mask' })).toBeChecked();
    await expect(page.getByRole('button', { name: 'Reset' })).toBeDisabled();
    await page.getByRole('button', { name: 'Cancel' }).click();
    await expect(dialog(page)).toBeHidden();
    await expect(
        panel(page).locator('[data-slot="thumbnail-none"]'),
    ).toBeVisible();
    expect((await storedPiece(request, piece.id)).thumbnail).toBeNull();

    // Use this thumbnail: it joins the piece, which (a draft) saves itself.
    await page
        .getByRole('button', { name: 'Use as thumbnail: photo 1' })
        .click();
    await page.getByRole('radio', { name: 'Oval' }).click();
    await page.getByRole('button', { name: 'Use this thumbnail' }).click();
    await expect(dialog(page)).toBeHidden();
    await expect(
        panel(page).locator('[data-slot="thumbnail-picture"]'),
    ).toHaveCSS('clip-path', /ellipse/);
    await expect(panel(page)).toContainText('Cut from photo 1.');
    await waitForSaved(page);

    const made = await thumbnailMade(request, piece.id);
    expect(made.crop).toEqual(opened);
    expect(made.preset).toBe('square');
    expect(made.mask).toEqual({ type: 'ellipse' });
    expect(made.sizes.large).toEqual({ width: 400, height: 400 });
    await expect(panel(page)).toContainText('The thumbnail is ready.', {
        timeout: 20_000,
    });
    // A draft: made, and not public.
    expect(
        (await request.get(made.public_large)).status(),
    ).toBeGreaterThanOrEqual(400);

    // Edit opens with what was saved; Remove takes it away again.
    await panel(page).getByRole('button', { name: 'Edit thumbnail' }).click();
    expect(await cropOf(page)).toEqual(opened);
    await expect(page.getByRole('radio', { name: 'Oval' })).toBeChecked();
    await page.keyboard.press('Escape');
    await expect(dialog(page)).toBeHidden();
    await panel(page).getByRole('button', { name: 'Remove thumbnail' }).click();
    await waitForSaved(page);
    expect((await storedPiece(request, piece.id)).thumbnail).toBeNull();

    // Removing it says so, and "Put it back" brings the same one back.
    const removed = page.locator('[data-slot="undo-message"]').filter({
        hasText: 'The thumbnail was removed.',
    });
    await removed.getByRole('button', { name: 'Put it back' }).click();
    await expect(panel(page)).toContainText('Cut from photo 1.');
    await waitForSaved(page);
    const back = (await storedPiece(request, piece.id)).thumbnail;
    expect(back?.crop).toEqual(opened);
    expect(back?.mask).toEqual({ type: 'ellipse' });
    expect(problems).toEqual([]);
});

test('after a change, Escape and the cross ask before anything is discarded', async ({
    page,
    request,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Asked heron'),
    });
    await pieceWithPhotos(page, piece, [631]);
    const open = page.getByRole('button', {
        name: 'Use as thumbnail: photo 1',
    });
    await open.click();
    const opened = await cropOf(page);

    // Nothing changed: Escape closes, as it always has.
    await page.keyboard.press('Escape');
    await expect(dialog(page)).toBeHidden();

    await open.click();
    await page.getByRole('radio', { name: 'Oval' }).click();
    await cropBox(page).focus();
    await page.keyboard.press('ArrowLeft');
    const changed = await cropOf(page);
    expect(changed).not.toEqual(opened);

    // Escape: she is asked, with the keyboard on the answer that loses
    // nothing, and the editor is still there with what she did.
    const question = page.locator('[data-slot="thumbnail-discard-question"]');
    await page.keyboard.press('Escape');
    await expect(question).toContainText(
        'Discard your changes to the thumbnail?',
    );
    await expect(dialog(page)).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Keep editing' }),
    ).toBeFocused();

    // Escape again keeps editing: no key alone discards anything, and
    // the keyboard is back on the box she was moving.
    await page.keyboard.press('Escape');
    await expect(question).toHaveCount(0);
    await expect(dialog(page)).toBeVisible();
    await expect(cropBox(page)).toBeFocused();
    expect(await cropOf(page)).toEqual(changed);
    await expect(page.getByRole('radio', { name: 'Oval' })).toBeChecked();

    // The cross asks the same question.
    await dialog(page).getByRole('button', { name: 'Close' }).click();
    await expect(question).toBeVisible();
    await page.getByRole('button', { name: 'Keep editing' }).click();
    await expect(question).toHaveCount(0);
    expect(await cropOf(page)).toEqual(changed);

    // A press outside the editor does nothing at all.
    await page.mouse.click(4, 4);
    await expect(dialog(page)).toBeVisible();
    await expect(question).toHaveCount(0);
    expect(await cropOf(page)).toEqual(changed);

    // "Discard changes" is the one way out that keeps nothing.
    await page.keyboard.press('Escape');
    await question.getByRole('button', { name: 'Discard changes' }).click();
    await expect(dialog(page)).toBeHidden();
    await expect(
        panel(page).locator('[data-slot="thumbnail-none"]'),
    ).toBeVisible();
    expect((await storedPiece(request, piece.id)).thumbnail).toBeNull();
});

test('on a small laptop the shape, the mask and the buttons are in the window, and choosing Oval moves nothing', async ({
    page,
    request,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'one window size');
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Laptop heron'),
    });
    await page.setViewportSize({ width: 1366, height: 768 });
    await pieceWithPhotos(page, piece, [641]);
    await page
        .getByRole('button', { name: 'Use as thumbnail: photo 1' })
        .click();

    for (const size of [
        { width: 1366, height: 768 },
        { width: 1280, height: 720 },
    ]) {
        await page.setViewportSize(size);

        // Everything she needs first is there without scrolling.
        for (const part of [
            design(page),
            preview(page),
            page.getByRole('radio', { name: 'No mask' }),
            page.getByRole('radio', { name: 'Oval' }),
            page.getByRole('radio', { name: 'Square', exact: true }),
            page.getByRole('button', { name: 'Reset' }),
            page.getByRole('button', { name: 'Cancel' }),
            page.getByRole('button', { name: 'Use this thumbnail' }),
        ]) {
            await expect(part).toBeInViewport({ ratio: 1 });
        }

        // The photograph is whole, in its own shape: never cropped.
        const pane = await boxOf(design(page));
        expect(pane.width / pane.height).toBeCloseTo(
            PHOTO.width / PHOTO.height,
            1,
        );
        // And still large: 390 pixels of the 768, 342 of the 720 (before,
        // the buttons under it were out of the window at either size).
        expect(pane.height).toBeGreaterThan(size.height * 0.45);
    }

    // Choosing the mask leaves the preview where it is.
    await page.getByRole('radio', { name: 'No mask' }).click();
    const before = await boxOf(preview(page));
    await page.getByRole('radio', { name: 'Oval' }).click();
    await expect(preview(page)).toHaveCSS('clip-path', /ellipse/);
    const after = await boxOf(preview(page));
    expect(after.y).toBe(before.y);
    await expect(preview(page)).toBeInViewport({ ratio: 1 });

    // The buttons stay put while the body scrolls under them.
    const foot = page.locator('[data-slot="thumbnail-editor-actions"]');
    const footBefore = await boxOf(foot);
    await page.getByRole('button', { name: 'Exact position and size' }).click();
    await page.getByLabel('From the top').scrollIntoViewIfNeeded();
    expect((await boxOf(foot)).y).toBe(footBefore.y);
    await expect(
        page.getByRole('button', { name: 'Use this thumbnail' }),
    ).toBeInViewport({ ratio: 1 });
});

test('a thumbnail can be made with the keyboard and the number fields alone', async ({
    page,
    request,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Keyboard heron'),
    });
    await pieceWithPhotos(page, piece, [621]);

    await page
        .getByRole('button', { name: 'Use as thumbnail: photo 1' })
        .focus();
    await page.keyboard.press('Enter');
    await expect(cropBox(page)).toBeFocused();

    // The box: 1% a press, 10% with Shift, 0.1% with Alt.
    await page.keyboard.press('ArrowLeft');
    await page.keyboard.press('ArrowLeft');
    expect((await cropOf(page)).x).toBeCloseTo(0.146667, 5);
    await page.keyboard.press('Shift+ArrowLeft');
    expect((await cropOf(page)).x).toBeCloseTo(0.046667, 5);
    await page.keyboard.press('Alt+ArrowRight');
    expect((await cropOf(page)).x).toBeCloseTo(0.047667, 5);

    // The next stop is the top left corner: the arrows change the size.
    await page.keyboard.press('Tab');
    await expect(handle(page, 'nw')).toBeFocused();
    await page.keyboard.press('Shift+ArrowRight');
    let crop = await cropOf(page);
    expect(crop.width).toBeCloseTo(0.566667, 5);
    expect(ratioOf(crop)).toBeCloseTo(1, 3);
    await expectBoxShows(page, crop);

    // The preview takes the arrows too: the picture moves, the crop the other way.
    await preview(page).focus();
    await page.keyboard.press('ArrowRight');
    expect((await cropOf(page)).x).toBeCloseTo(crop.x - 0.01, 5);

    // Exact pixels: a square 300 wide, from the top left corner. The
    // number fields are under their own heading, opened when wanted.
    await page.getByRole('button', { name: 'Exact position and size' }).click();
    await page.getByLabel('Width').fill('300');
    await expect(page.getByLabel('Height')).toHaveValue('300');
    await page.getByLabel('From the left').fill('0');
    await page.getByLabel('From the top').fill('0');
    await page.keyboard.press('Tab');
    crop = await cropOf(page);
    expect(crop).toEqual({ x: 0, y: 0, width: 0.5, height: 0.75 });
    await expectPreviewShows(page, crop);

    // A number past the edge is brought back inside, and shown as it became.
    await page.getByLabel('From the left').fill('900');
    await page.keyboard.press('Tab');
    await expect(page.getByLabel('From the left')).toHaveValue('300');

    await page.getByRole('button', { name: 'Use this thumbnail' }).focus();
    await page.keyboard.press('Enter');
    await expect(dialog(page)).toBeHidden();
    await waitForSaved(page);

    const made = await thumbnailMade(request, piece.id);
    expect(made.crop).toEqual({ x: 0.5, y: 0, width: 0.5, height: 0.75 });
    expect(made.sizes.large).toEqual({ width: 300, height: 300 });
});

test('a piece on the site changes only at Save, and visitors see the thumbnail where lists are', async ({
    page,
    request,
    context,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
    const title = uniqueTitle(testInfo, 'Public heron');
    const piece = await createPiece(request, {
        title,
        status: 'published',
        featured: true,
    });
    await pieceWithPhotos(page, piece, [631, 632, 633]);
    await page.getByRole('button', { name: 'Save changes' }).click();
    await waitForSaved(page);

    let stored = await storedPiece(request, piece.id);
    const [first, second, third] = stored.photos.map((photo) =>
        tokenOf(photo.public_thumbnail),
    );
    const site = await context.newPage();
    // The gallery and "More from" show other tests' pieces too, and a test
    // running beside this one may take a photograph of its own off the site
    // between a page being made and its pictures being asked for: that
    // photograph is then refused (403). Only for other pieces' photographs:
    // one of this piece's being refused is still a problem.
    const siteProblems = watchForProblems(site, {
        expected: [
            {
                status: 403,
                path: new RegExp(
                    `^/storage/photos/(?!${first}|${second}|${third})[0-9a-f]+/`,
                ),
            },
        ],
    });
    const tile = site
        .locator('main ul[aria-label^="Pieces"] > li')
        .filter({ hasText: title });
    const tilePicture = tile.locator('img').first();

    await site.goto('/gallery');
    await expect(tilePicture).toHaveAttribute('src', new RegExp(first));
    await expect(tile.locator('.photo-dot')).toHaveCount(3);

    // In the studio: the second photo, through an oval, left out of the photos.
    await page
        .getByRole('button', { name: 'Use as thumbnail: photo 2' })
        .click();
    await page.getByRole('radio', { name: 'Oval' }).click();
    await page.getByRole('button', { name: 'Use this thumbnail' }).click();
    await expect(panel(page)).toContainText('Not on the site until you save');
    await expect(panel(page)).toContainText('Cut from photo 2.');
    await panel(page)
        .getByRole('checkbox', { name: /Leave this photo out/ })
        .check();
    await expect(
        page.locator('[data-slot="photo-thumbnail-action"]').nth(1),
    ).toContainText('Thumbnail only');
    expect(await accessibilityFindings(page)).toEqual([]);

    // Nothing has changed for visitors.
    expect((await storedPiece(request, piece.id)).thumbnail).toBeNull();
    await site.reload();
    await expect(tilePicture).toHaveAttribute('src', new RegExp(first));
    await site.goto(`/artwork/${stored.slug}`);
    expect(await site.content()).toContain(second);

    await page.getByRole('button', { name: 'Save changes' }).click();
    await waitForSaved(page);
    const made = await thumbnailMade(request, piece.id);
    expect(made.hides_source).toBe(true);
    expect((await request.get(made.public_large)).status()).toBe(200);
    await expect(panel(page)).toContainText('The thumbnail is ready.', {
        timeout: 20_000,
    });

    // The gallery: the crop, through its oval, then the other two photographs.
    await site.goto('/gallery');
    const frame = tile.locator('[data-photo-frame]');
    await expect(tilePicture).toHaveAttribute(
        'src',
        new RegExp(made.public_token),
    );
    await expect(frame).toHaveCSS('clip-path', /ellipse/);
    const box = await boxOf(tilePicture);
    expect(box.width / box.height).toBeCloseTo(1, 1);
    const dots = tile.locator('.photo-dot');
    await expect(dots).toHaveCount(2 + 1);
    await dots.nth(1).click();
    await expect(frame).toHaveAttribute('data-photo-shown', '2');
    await expect(frame.locator('img').last()).toHaveAttribute(
        'src',
        new RegExp(first),
    );
    await dots.nth(2).click();
    await expect(frame).toHaveAttribute('data-photo-shown', '3');
    await expect(frame.locator('img').last()).toHaveAttribute(
        'src',
        new RegExp(third),
    );
    // The dots are beside the frame, not clipped with it, and the link still takes the focus ring.
    await expect(dots.nth(2)).toBeVisible();
    expect(await tile.locator(`img[src*="${second}"]`).count()).toBe(0);
    expect(await accessibilityFindings(site)).toEqual([]);

    // The home page (D-228): a featured piece is shown large by its cover
    // photograph, whole. Her thumbnail is only the small picture the piece
    // is chosen by, so it is there when there is more than one featured
    // piece to choose from, and nowhere on the stage.
    await site.goto('/');
    const featured = site.locator('[data-slot="featured-pieces"]');
    const chip = featured
        .getByRole('group', { name: 'Featured pieces' })
        .getByRole('button', { name: new RegExp(`^${title}, \\d+ of \\d+$`) });

    if ((await chip.count()) > 0) {
        const chosenBy = chip.locator(`img[src*="${made.public_token}"]`);
        await expect(chosenBy).toBeVisible();
        await expect(chosenBy).toHaveCSS('clip-path', /ellipse/);
        await chip.click();
    }

    const shownLarge = featured.locator(
        `[data-slot="featured-stage"] a img[src*="${first}"]`,
    );
    await expect(shownLarge).toBeVisible();
    await expect(shownLarge).toHaveCSS('clip-path', 'none');
    await expect(
        featured.locator(
            `[data-slot="featured-stage"] img[src*="${made.public_token}"]`,
        ),
    ).toHaveCount(0);

    // The piece's own page: whole photographs only, without the one left out.
    await site.goto(`/artwork/${stored.slug}`);
    let html = await site.content();
    expect(html).not.toContain(made.public_token);
    expect(html).not.toContain(second);
    expect(html).toContain(first);
    expect(html).toContain(third);
    // Left out of the sequence, not withdrawn: its files are where they were.
    stored = await storedPiece(request, piece.id);
    expect(
        (await request.get(stored.photos[1].public_thumbnail)).status(),
    ).toBe(200);

    // Its only photograph is never hidden from the piece's own page.
    await page.getByRole('button', { name: 'Remove: photo 3' }).click();
    await page.getByRole('button', { name: 'Remove: photo 1' }).click();
    await expect(panel(page)).toContainText('It is the piece’s only photo');
    await page.getByRole('button', { name: 'Save changes' }).click();
    await waitForSaved(page);
    await site.goto(`/artwork/${stored.slug}`);
    html = await site.content();
    expect(html).toContain(
        tokenOf(
            (await storedPiece(request, piece.id)).photos.filter(
                (photo) => !photo.removed,
            )[0].public_thumbnail,
        ),
    );
    await site.goto('/gallery');
    await expect(tilePicture).toHaveAttribute(
        'src',
        new RegExp(made.public_token),
    );
    await expect(tile.locator('.photo-dot')).toHaveCount(0);

    // Removing the source leaves the thumbnail dormant, and the studio says so.
    await page.getByRole('button', { name: 'Remove: photo 1' }).click();
    await expect(
        panel(page).locator('[data-slot="thumbnail-dormant"]'),
    ).toBeVisible();
    expect(siteProblems).toEqual([]);
});

test('replacing the photo moves the thumbnail to the new one and asks her to check it', async ({
    page,
    request,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Replaced heron'),
    });
    await pieceWithPhotos(page, piece, [641]);
    await page
        .getByRole('button', { name: 'Use as thumbnail: photo 1' })
        .click();
    await page.getByRole('button', { name: 'Use this thumbnail' }).click();
    await waitForSaved(page);
    const old = (await storedPiece(request, piece.id)).thumbnail;
    expect(old).not.toBeNull();

    // A taller photograph takes its place.
    await page
        .getByLabel('Choose a photo to replace photo 1')
        .setInputFiles(
            await drawnImage(page, { seed: 642, width: 400, height: 600 }),
        );
    await expect(
        panel(page).locator('[data-slot="thumbnail-moved"]'),
    ).toBeVisible({
        timeout: 30_000,
    });
    await waitUntilPrepared(page, 1);
    await waitForSaved(page);

    const moved = await thumbnailMade(request, piece.id);
    expect(moved.photo_id).not.toBe(old?.photo_id);
    // Still a square, now of a photograph 400 wide.
    expect((moved.crop.width * 400) / (moved.crop.height * 600)).toBeCloseTo(
        1,
        2,
    );
    expect(moved.sizes.large.width).toBe(moved.sizes.large.height);

    await panel(page).getByRole('button', { name: 'Edit thumbnail' }).click();
    await expect(dialog(page)).toBeVisible();
    await page.getByRole('button', { name: 'Cancel' }).click();
    await expect(
        panel(page).locator('[data-slot="thumbnail-moved"]'),
    ).toBeHidden();
});

test('the editor fits a phone and a laptop, light and dark', async ({
    page,
    request,
}, testInfo) => {
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, 'Layout heron'),
    });
    await pieceWithPhotos(page, piece, [651]);
    await page
        .getByRole('button', { name: 'Use as thumbnail: photo 1' })
        .click();
    await expect(dialog(page)).toBeVisible();

    for (const scheme of ['light', 'dark'] as const) {
        await page.emulateMedia({ colorScheme: scheme });
        await expect(design(page)).toBeVisible();
        await preview(page).scrollIntoViewIfNeeded();
        await expect(preview(page)).toBeVisible();
        expect(await accessibilityFindings(page), scheme).toEqual([]);
    }

    // Nothing is wider than the dialog, and every control can be reached.
    const fits = await dialog(page).evaluate(
        (element) => element.scrollWidth <= element.clientWidth + 1,
    );
    expect(fits).toBe(true);
    const crop = await cropOf(page);
    await expectBoxShows(page, crop);

    // Touch-sized handles: a corner can be dragged here too.
    const pane = await boxOf(design(page));
    await handle(page, 'se').scrollIntoViewIfNeeded();
    await dragBy(page, handle(page, 'se'), -0.2 * pane.width, 0);
    expect((await cropOf(page)).width).toBeCloseTo(crop.width - 0.2, 1);

    await page.getByRole('button', { name: 'Use this thumbnail' }).click();
    await expect(dialog(page)).toBeHidden();
    await expect(
        panel(page).locator('[data-slot="thumbnail-picture"]'),
    ).toBeVisible();
});
