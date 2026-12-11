import type { Locator, Page } from '@playwright/test';
import { expect } from '@playwright/test';
import {
    chooser,
    createPiece,
    describePhotos,
    drawnImage,
    holdUploads,
    photoTiles,
    editUrl as pieceUrl,
    waitUntilPrepared,
} from './artwork-support';
import { signedInAs, test } from './auth';
import {
    createPage,
    editUrl as pageUrl,
    saveState,
    storedPage,
    titleField,
    uniqueTitle,
} from './saving';
import { makeSeries } from './shop-support';

/**
 * The editors of a piece, a page and a made-to-order series behave alike
 * where they should (the design audit's AU-08, AU-09, AU-26, AU-27 and
 * AU-51): a refusal goes when what it was about has been put right; an
 * action that takes something off the site asks first; a refused "Put on
 * the site" is answered in one list; photos on their way are counted where
 * she chose them; and on a phone the bar at the foot takes only the room
 * it needs.
 *
 * Each test makes its own record. Nothing here uses real artwork.
 */

test.use({ storageState: signedInAs('editor') });

function button(page: Page, name: string): Locator {
    return page.getByRole('button', { name, exact: true });
}

/**
 * On something that is on the site: the title emptied and Save changes
 * pressed is refused; the old title typed back leaves nothing refused and
 * nothing to save; and a refused title changed to another clears its
 * message and leaves both buttons live.
 */
async function refusalClears(
    page: Page,
    title: Locator,
    original: string,
): Promise<void> {
    const state = saveState(page);

    await expect(title).toHaveValue(original);
    await title.fill('');
    await button(page, 'Save changes').click();
    await expect(state).toHaveAttribute('data-status', 'failed');
    await expect(title).toHaveAttribute('aria-invalid', 'true');

    // The audit's steps: the original typed back.
    await title.fill(original);
    await expect(state).toHaveAttribute('data-status', 'saved');
    await expect(title).not.toHaveAttribute('aria-invalid', 'true');
    await expect(page.getByRole('alert')).toHaveCount(0);

    // Refused again, then put right with other words: the message goes with
    // the field's change, and she can save or discard.
    await title.fill('');
    await button(page, 'Save changes').click();
    await expect(state).toHaveAttribute('data-status', 'failed');

    await title.fill(`${original} again`);
    await expect(title).not.toHaveAttribute('aria-invalid', 'true');
    await expect(state).toHaveAttribute('data-status', 'unsaved');
    await expect(page.getByRole('alert')).toHaveCount(0);
    await expect(button(page, 'Save changes')).toBeEnabled();
    await expect(button(page, 'Discard changes')).toBeEnabled();

    await button(page, 'Save changes').click();
    await expect(state).toHaveAttribute('data-status', 'saved');
}

test.describe('a refusal that has been put right', () => {
    test('a piece on the site', async ({ page, request }, testInfo) => {
        const title = uniqueTitle(testInfo, 'Refused piece');
        const piece = await createPiece(request, {
            title,
            status: 'published',
        });

        await page.goto(pieceUrl(piece.id));
        // A piece on the site needs a described photo before any change
        // to it can be saved.
        await chooser(page).setInputFiles([
            await drawnImage(page, { seed: 691 }),
        ]);
        await waitUntilPrepared(page, 1);
        await describePhotos(page, ['Drawn circle 691']);
        await button(page, 'Save changes').click();
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
            timeout: 20_000,
        });

        await refusalClears(page, page.locator('#artwork-title'), title);
    });

    test('a page on the site', async ({ page, request }, testInfo) => {
        const title = uniqueTitle(testInfo, 'Refused page');
        const created = await createPage(request, {
            title,
            status: 'published',
        });

        await page.goto(pageUrl(created.id));
        await refusalClears(page, page.locator('#page-title'), title);
    });

    test('a series on the site', async ({ page, request }, testInfo) => {
        const title = uniqueTitle(testInfo, 'Refused series');
        const series = await makeSeries(request, title, {
            styles: [{ label: 'Pig' }],
            photos: [{ label: 'Pig', shows: ['Pig'] }],
        });

        await page.goto(`/studio/made-to-order/${series.id}/edit`);
        await refusalClears(page, page.locator('#series-title'), title);
    });
});

test.describe('a page asks before it leaves the site', () => {
    test('Take off the site asks first, and Cancel changes nothing', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Asked page'),
            status: 'published',
        });
        await page.goto(pageUrl(created.id));

        // On the site, it has a way to see it there, in another tab.
        const view = page.getByRole('link', { name: /^View on site/ });
        await expect(view).toHaveAttribute('href', `/${created.slug}`);
        await expect(view).toHaveAttribute('target', '_blank');

        await button(page, 'Take off the site…').click();
        const dialog = page.getByRole('alertdialog', {
            name: 'Take this page off the site?',
        });
        await expect(dialog).toBeVisible();
        expect((await storedPage(request, created.id)).status).toBe(
            'published',
        );
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(dialog).toBeHidden();
        expect((await storedPage(request, created.id)).status).toBe(
            'published',
        );

        await button(page, 'Take off the site…').click();
        await dialog.getByRole('button', { name: 'Take off the site' }).click();
        await expect(dialog).toBeHidden();
        await expect(
            page.locator('[data-slot="undo-message"]').filter({
                hasText:
                    'The page was taken off the site. It is a draft again.',
            }),
        ).toBeVisible();
        expect((await storedPage(request, created.id)).status).toBe('draft');
        // A draft has no page on the site to open.
        await expect(view).toHaveCount(0);
    });

    test('Move to trash asks first', async ({ page, request }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Asked trash'),
        });
        await page.goto(pageUrl(created.id));

        await button(page, 'Move to trash…').click();
        const dialog = page.getByRole('alertdialog', {
            name: 'Move this page to the trash?',
        });
        await expect(dialog).toContainText('Nothing is deleted');
        expect((await storedPage(request, created.id)).deleted_at).toBeNull();
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(page).toHaveURL(new RegExp(`${pageUrl(created.id)}$`));
        expect((await storedPage(request, created.id)).deleted_at).toBeNull();

        await button(page, 'Move to trash…').click();
        await dialog.getByRole('button', { name: 'Move to trash' }).click();
        await expect(page).toHaveURL(/\/studio\/pages$/);
        expect(
            (await storedPage(request, created.id)).deleted_at,
        ).not.toBeNull();
    });

    test('Put on the site says it is there, and can be taken back', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Said page'),
            body: '<p>Words, so it can go on the site.</p>',
        });
        await page.goto(pageUrl(created.id));

        await button(page, 'Put on the site').click();
        const said = page.locator('[data-slot="undo-message"]').filter({
            hasText: `“${created.title}” is on the site now.`,
        });
        await expect(said).toBeVisible();
        expect((await storedPage(request, created.id)).status).toBe(
            'published',
        );
        await expect(
            page.getByRole('link', { name: /^View on site/ }),
        ).toBeVisible();

        await said.getByRole('button', { name: 'Take it off again' }).click();
        await expect
            .poll(async () => (await storedPage(request, created.id)).status)
            .toBe('draft');
    });

    test('a refusal’s headline goes when the last thing it listed is put right', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Headline'),
            body: '<p>Words, so only the title is missing.</p>',
        });
        await page.goto(pageUrl(created.id));
        await titleField(page).fill('');
        await expect
            .poll(async () => (await storedPage(request, created.id)).title)
            .toBe('');

        await button(page, 'Put on the site').click();
        const headline = page.getByText("The page can't go on the site yet.");
        await expect(headline).toBeVisible();

        await titleField(page).fill('A title after all');
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
            timeout: 20_000,
        });
        await expect(headline).toHaveCount(0);
        await expect(page.getByRole('alert')).toHaveCount(0);
    });
});

test.describe('a refused “Put on the site” is answered in one list', () => {
    test('Check and finish: the box of what is missing becomes the answer, above the picture', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
        const piece = await createPiece(request, {
            title: uniqueTitle(testInfo, 'One list'),
        });
        await page.goto(`/studio/artwork/${piece.id}/add?step=review`);

        const box = page.locator('[data-slot="missing-list"]');
        await expect(box).toContainText('Before it can go on the site');
        const before = await box.getByRole('link').allInnerTexts();
        expect(before.length).toBeGreaterThan(0);
        // Something is missing, so the box comes before the piece itself.
        expect(
            await box.evaluate((element) =>
                Boolean(
                    element.compareDocumentPosition(
                        document.querySelector('[data-slot="piece-review"]')!,
                    ) & Node.DOCUMENT_POSITION_FOLLOWING,
                ),
            ),
        ).toBe(true);

        await button(page, 'Put on the site').click();

        // The same box is the alert now: one heading, one list, the same
        // lines in the same order, and no second message under it.
        await expect(box).toHaveAttribute('role', 'alert');
        await expect(box).toBeFocused();
        await expect(box).toContainText("The piece can't go on the site yet.");
        await expect(box).toBeInViewport();
        await expect(page.locator('[data-slot="artwork-message"]')).toHaveCount(
            0,
        );
        await expect(page.getByRole('alert')).toHaveCount(1);
        await expect(
            page.locator('[data-section="review"]').getByRole('list'),
        ).toHaveCount(1);
        const after = await box.getByRole('link').allInnerTexts();
        expect(after.slice(0, before.length)).toEqual(before);
        expect(new Set(after).size).toBe(after.length);
    });
});

test.describe('photos on their way are counted where she chose them', () => {
    test('the box says how many are being sent, then how many arrived, and the page does not move', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
        const piece = await createPiece(request, {
            title: uniqueTitle(testInfo, 'Counted'),
        });
        await page.goto(pieceUrl(piece.id));
        await expect(
            page.getByRole('heading', { level: 2, name: 'Photos' }),
        ).toBeVisible();
        const uploads = await holdUploads(page);
        const zone = page.locator('[data-slot="photo-drop-zone"]');
        const line = zone.locator('[data-slot="photo-batch-progress"]');
        await expect(line).toBeHidden();
        // The field has one live region, and it says this too: once when
        // they start, once when they have arrived.
        const said = page.locator('[data-field="photos"] [aria-live="polite"]');
        await expect(said).toHaveCount(1);

        const files = [
            await drawnImage(page, { seed: 701 }),
            await drawnImage(page, { seed: 702 }),
            await drawnImage(page, { seed: 703 }),
        ];
        await zone.scrollIntoViewIfNeeded();
        const scrolled = await page.evaluate(() => window.scrollY);
        await chooser(page).setInputFiles(files);

        await expect(line).toHaveText(/^Sending \d of 3…$/);
        await expect(line).toBeVisible();
        await expect(line).toBeInViewport();
        await expect(said).toHaveText('Sending 3 photos…');
        await expect.poll(() => uploads.held()).toBeGreaterThan(0);
        expect(await page.evaluate(() => window.scrollY)).toBe(scrolled);

        uploads.release();
        await expect(line).toHaveText('3 photos added below.', {
            timeout: 30_000,
        });
        await expect(said).toHaveText('3 photos added below.');
        await expect(photoTiles(page)).toHaveCount(3);
        expect(await page.evaluate(() => window.scrollY)).toBe(scrolled);
    });
});

test.describe('on a phone the bar at the foot takes only the room it needs', () => {
    test('the state alone while nothing is unsaved; the two buttons side by side when there is', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'mobile', 'the phone layout');
        const created = await createPage(request, {
            title: uniqueTitle(testInfo, 'Phone bar'),
            status: 'published',
        });
        await page.goto(pageUrl(created.id));

        const bar = page.locator('[data-slot="action-bar"]');
        const save = button(page, 'Save changes');
        const discard = button(page, 'Discard changes');

        // Nothing to save: the state, and no dead buttons.
        await expect(saveState(page)).toHaveText('Saved');
        await expect(save).toBeHidden();
        await expect(discard).toBeHidden();
        const quiet = (await bar.boundingBox())!;
        expect(quiet.height).toBeLessThanOrEqual(72);

        // A change: both buttons, on one row, sharing the width.
        await titleField(page).fill(`${created.title} changed`);
        await expect(save).toBeVisible();
        await expect(discard).toBeVisible();
        await expect(save).toBeEnabled();
        await expect(discard).toBeEnabled();
        const [left, right, whole] = [
            (await discard.boundingBox())!,
            (await save.boundingBox())!,
            (await bar.boundingBox())!,
        ];
        expect(left.y).toBe(right.y);
        expect(left.x + left.width).toBeLessThanOrEqual(right.x);
        expect(left.width).toBeGreaterThan(whole.width * 0.4);
        expect(right.width).toBeGreaterThan(whole.width * 0.4);
        expect(left.height).toBeGreaterThanOrEqual(44);
        // The two sentences of the state are two sentences.
        await expect(saveState(page)).toHaveText(
            'Not saved yet. Your changes aren’t on the site until you save them.',
        );
        // Shorter than the three rows it was (13rem was kept clear for it),
        // and clear of where messages now sit above it (11rem, app.css).
        expect(whole.height).toBeLessThanOrEqual(160);
        expect(
            await page.evaluate(
                () =>
                    document.documentElement.scrollWidth <=
                    document.documentElement.clientWidth,
            ),
        ).toBe(true);

        // Saved again: the buttons go, the state stays.
        await save.click();
        await expect(saveState(page)).toHaveAttribute('data-status', 'saved');
        await expect(save).toBeHidden();
    });
});
