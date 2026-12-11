import type { APIRequestContext, Page, TestInfo } from '@playwright/test';
import { expect } from '@playwright/test';
import type { StoredPiece } from './artwork-support';
import {
    chooser,
    createPiece,
    describePhotos,
    dragPhoto,
    drawnImage,
    editUrl,
    photosInOrder,
    photoTiles,
    saveState,
    storedPiece,
    tileOrder,
    waitUntilPrepared,
} from './artwork-support';
import { signedInAs, test } from './auth';
import { recoveryKeys, uniqueTitle } from './saving';
import { watchForProblems } from './support';

/**
 * The artwork editor in the states that are hard to reach by hand (plan
 * section 7, "Autosave and recovery", and section 6, "What each action
 * does"): a save refused because the piece was changed somewhere else, the
 * connection cut, changes offered back after a reload, a save the server
 * keeps failing; photographs reordered by dragging and by keyboard, replaced
 * and added twice. Each on a draft, which saves itself, and on a piece on
 * the site, which waits for Save changes.
 *
 * The save mechanism itself is proven on pages (autosave.spec.ts); these
 * show that the artwork editor, with its photographs, is wired to it.
 *
 * Each test makes its own piece. Every image is drawn on the spot
 * (artwork-support.ts): no real artwork is used.
 */
test.use({ storageState: signedInAs('editor') });
test.describe.configure({ timeout: 120_000 });

function saveUrlPattern(id: number): RegExp {
    return new RegExp(`/studio/artwork/${id}$`);
}

function isSave(id: number, method: string, url: string): boolean {
    return method === 'PUT' && saveUrlPattern(id).test(url);
}

function titleField(page: Page) {
    // By id: a question on the screen hides the form from roles.
    return page.locator('#artwork-title');
}

function summaryField(page: Page) {
    return page.locator('#artwork-summary');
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

/** Counts the saves this page sends for the piece. */
function countSaves(page: Page, id: number): { count: () => number } {
    let count = 0;
    page.on('request', (sent) => {
        if (isSave(id, sent.method(), sent.url())) {
            count++;
        }
    });

    return { count: () => count };
}

function storedOrder(piece: StoredPiece): number[] {
    return photosInOrder(piece).map((photo) => photo.id);
}

/**
 * A piece with photographs, each described: a draft, or on the site with
 * its photographs live (added through the editor and saved, as she would).
 * The page is left on the piece's editor, everything saved.
 */
async function pieceWithPhotos(
    page: Page,
    request: APIRequestContext,
    testInfo: TestInfo,
    {
        label,
        status,
        seeds,
    }: { label: string; status: 'draft' | 'published'; seeds: number[] },
): Promise<StoredPiece> {
    const piece = await createPiece(request, {
        title: uniqueTitle(testInfo, label),
        status,
    });

    await openPiece(page, piece.id);

    const files = [];
    for (const seed of seeds) {
        files.push(await drawnImage(page, { seed }));
    }

    await chooser(page).setInputFiles(files);
    await waitUntilPrepared(page, seeds.length);
    await describePhotos(
        page,
        seeds.map((seed) => `Drawn circle ${seed}`),
    );

    if (status === 'published') {
        await page.getByRole('button', { name: 'Save changes' }).click();
    }

    await waitForSaved(page);
    const stored = await storedPiece(request, piece.id);
    expect(photosInOrder(stored).map((photo) => photo.state)).toEqual(
        seeds.map(() => 'live'),
    );
    expect(photosInOrder(stored).map((photo) => photo.alt_text)).toEqual(
        seeds.map((seed) => `Drawn circle ${seed}`),
    );

    return stored;
}

test.describe('saving a piece', () => {
    test.beforeEach(({ page: _page }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
    });

    test('a draft changed in another tab: the save is refused, nothing is overwritten, and Show me the latest takes the other version', async ({
        page,
        request,
    }, testInfo) => {
        const piece = await createPiece(request, {
            title: uniqueTitle(testInfo, 'Two tabs fox'),
        });
        const second = await page.context().newPage();

        await openPiece(page, piece.id);
        await openPiece(second, piece.id);

        await titleField(page).fill('Written in the first tab');
        await expect
            .poll(async () => (await storedPiece(request, piece.id)).title)
            .toBe('Written in the first tab');

        await titleField(second).fill('Written in the second tab');
        const dialog = second.getByRole('alertdialog', {
            name: 'This piece was changed somewhere else.',
        });
        await expect(dialog).toBeVisible();
        await expect(saveState(second)).toHaveAttribute(
            'data-status',
            'failed',
        );
        await expect(saveState(second)).toContainText(
            'This piece was changed somewhere else.',
        );
        expect((await storedPiece(request, piece.id)).title).toBe(
            'Written in the first tab',
        );

        await expect(
            dialog.getByRole('button', { name: 'Show me the latest' }),
        ).toBeFocused();
        await dialog
            .getByRole('button', { name: 'Show me the latest' })
            .click();
        await expect(dialog).toBeHidden();
        await expect(titleField(second)).toHaveValue(
            'Written in the first tab',
        );
        await waitForSaved(second);
        // Hers is set aside, not lost.
        await expect(
            second.getByRole('button', { name: 'Bring mine back' }),
        ).toBeVisible();
        expect((await storedPiece(request, piece.id)).title).toBe(
            'Written in the first tab',
        );
    });

    test('a piece on the site saved in another tab: Save changes is refused, and Keep my version saves hers on purpose', async ({
        page,
        request,
    }, testInfo) => {
        const piece = await pieceWithPhotos(page, request, testInfo, {
            label: 'Two tabs on the site fox',
            status: 'published',
            seeds: [611],
        });
        const second = await page.context().newPage();
        await openPiece(second, piece.id);

        await titleField(page).fill('Saved in the first tab');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await waitForSaved(page);
        expect((await storedPiece(request, piece.id)).title).toBe(
            'Saved in the first tab',
        );

        // The second tab still shows the piece as it was when opened.
        await summaryField(second).fill('A sentence from the second tab');
        await second.getByRole('button', { name: 'Save changes' }).click();
        const dialog = second.getByRole('alertdialog', {
            name: 'This piece was changed somewhere else.',
        });
        await expect(dialog).toBeVisible();

        // Refused: the first tab's save stands, whole.
        let stored = await storedPiece(request, piece.id);
        expect(stored.title).toBe('Saved in the first tab');
        expect(stored.summary).toBeNull();
        // What she typed is still in the field behind the question.
        await expect(summaryField(second)).toHaveValue(
            'A sentence from the second tab',
        );

        await dialog.getByRole('button', { name: 'Keep my version' }).click();
        await expect(dialog).toBeHidden();
        await waitForSaved(second);
        stored = await storedPiece(request, piece.id);
        // Her whole version, as the dialog says: her title too.
        expect(stored.title).toBe(piece.title);
        expect(stored.summary).toBe('A sentence from the second tab');
        expect(stored.status).toBe('published');
        expect(storedOrder(stored)).toEqual(storedOrder(piece));
    });

    test('a draft offline: "Not saved yet", typing goes on, and it saves when the connection returns', async ({
        page,
        context,
        request,
    }, testInfo) => {
        const piece = await createPiece(request, {
            title: uniqueTitle(testInfo, 'Offline fox'),
        });

        await openPiece(page, piece.id);
        await context.setOffline(true);
        await titleField(page).fill('Typed while offline');
        await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');
        await expect(saveState(page)).toContainText(
            'Not saved yet. Trying again…',
        );
        await expect(
            page.getByRole('button', { name: 'Try now' }),
        ).toBeVisible();

        await summaryField(page).pressSequentially('and more, still offline');
        await expect(summaryField(page)).toHaveValue('and more, still offline');
        expect((await storedPiece(request, piece.id)).title).toBe(piece.title);

        // The queue first sends again the save it never heard back about,
        // then her newer words: wait for the answer that carries them all.
        const everything = page.waitForResponse(
            (response) =>
                isSave(piece.id, response.request().method(), response.url()) &&
                (
                    response.request().postDataJSON() as {
                        values: { summary: unknown };
                    }
                ).values.summary === 'and more, still offline',
        );
        await context.setOffline(false);
        expect((await everything).status()).toBe(200);

        const stored = await storedPiece(request, piece.id);
        expect([stored.title, stored.summary]).toEqual([
            'Typed while offline',
            'and more, still offline',
        ]);
        await waitForSaved(page);
    });

    test('a draft reloaded with the connection cut: her words and the order of her photos are offered back, and Restore saves them', async ({
        page,
        request,
    }, testInfo) => {
        const piece = await pieceWithPhotos(page, request, testInfo, {
            label: 'Restore fox',
            status: 'draft',
            seeds: [621, 622],
        });
        const [first, second] = storedOrder(piece);
        page.on('dialog', (dialog) => void dialog.accept());

        await page.route(saveUrlPattern(piece.id), (route) =>
            route.request().method() === 'PUT'
                ? route.abort('internetdisconnected')
                : route.continue(),
        );
        await titleField(page).fill('Words that could not be saved');
        await page.getByRole('button', { name: 'Move down: photo 1' }).click();
        expect(await tileOrder(page)).toEqual([second, first]);
        await expect(saveState(page)).toContainText('Not saved yet');

        await page.reload();

        const offer = page.getByRole('alertdialog', {
            name: /^You have changes from \d{1,2}:\d{2} (am|pm) that weren't saved\.$/,
        });
        await expect(offer).toBeVisible();
        await expect(
            offer.getByRole('button', { name: 'Restore them' }),
        ).toBeFocused();
        // Not applied until she chooses.
        await expect(titleField(page)).toHaveValue(piece.title);
        expect(await tileOrder(page)).toEqual([first, second]);

        await page.unroute(saveUrlPattern(piece.id));
        await offer.getByRole('button', { name: 'Restore them' }).click();

        await expect(titleField(page)).toHaveValue(
            'Words that could not be saved',
        );
        expect(await tileOrder(page)).toEqual([second, first]);
        await expect
            .poll(async () => {
                const stored = await storedPiece(request, piece.id);

                return [stored.title, ...storedOrder(stored)];
            })
            .toEqual(['Words that could not be saved', second, first]);
        await expect.poll(() => recoveryKeys(page)).toEqual([]);
        // Both photographs are still there, described as before.
        expect(
            photosInOrder(await storedPiece(request, piece.id)).map(
                (photo) => photo.alt_text,
            ),
        ).toEqual(['Drawn circle 622', 'Drawn circle 621']);
    });

    test('a piece on the site: a Save that fails keeps her words and the site as it was; after a reload they are offered back and reach the site only at Save', async ({
        page,
        request,
    }, testInfo) => {
        const piece = await pieceWithPhotos(page, request, testInfo, {
            label: 'Held fox',
            status: 'published',
            seeds: [631],
        });
        const saves = countSaves(page, piece.id);
        page.on('dialog', (dialog) => void dialog.accept());

        await titleField(page).fill('A title waiting for Save');
        await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');
        await expect(saveState(page)).toContainText(
            "Your changes aren't on the site until you save them.",
        );

        // Save changes with the connection cut: not saved, and said so.
        await page.route(saveUrlPattern(piece.id), (route) =>
            route.request().method() === 'PUT'
                ? route.abort('internetdisconnected')
                : route.continue(),
        );
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect(saveState(page)).toContainText(
            'Not saved yet. Trying again…',
        );
        await expect.poll(saves.count).toBeGreaterThan(0);
        await expect(titleField(page)).toHaveValue('A title waiting for Save');
        expect((await storedPiece(request, piece.id)).title).toBe(piece.title);

        await page.reload();
        await page.unroute(saveUrlPattern(piece.id));

        const offer = page.getByRole('alertdialog', {
            name: /^You have changes from .+ that weren't saved\.$/,
        });
        await expect(offer).toBeVisible();
        await expect(titleField(page)).toHaveValue(piece.title);
        await offer.getByRole('button', { name: 'Restore them' }).click();
        await expect(titleField(page)).toHaveValue('A title waiting for Save');

        // Restored into the editor, not onto the site: that is still Save's.
        await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');
        const stored = await storedPiece(request, piece.id);
        expect(stored.title).toBe(piece.title);
        expect(stored.lock_version).toBe(piece.lock_version);

        await page.getByRole('button', { name: 'Save changes' }).click();
        await waitForSaved(page);
        expect((await storedPiece(request, piece.id)).title).toBe(
            'A title waiting for Save',
        );
        await expect.poll(() => recoveryKeys(page)).toEqual([]);
    });

    test('a save the server fails five times running is given up, said plainly, and her next change still saves', async ({
        page,
        request,
    }, testInfo) => {
        const piece = await createPiece(request, {
            title: uniqueTitle(testInfo, 'Stuck fox'),
        });
        const saves = countSaves(page, piece.id);
        let failing = true;

        await page.route(saveUrlPattern(piece.id), async (route) => {
            if (failing && route.request().method() === 'PUT') {
                await route.fulfill({ status: 500, body: 'Server error' });

                return;
            }

            await route.continue();
        });

        await openPiece(page, piece.id);
        await summaryField(page).fill('The change the server fails');

        const notice = page.locator('[data-problem="stuck"]');
        for (let attempt = 1; attempt < 5; attempt++) {
            await expect.poll(saves.count).toBe(attempt);
            await page.getByRole('button', { name: 'Try now' }).click();
        }

        await expect(notice).toBeVisible();
        await expect(notice).toHaveAttribute('role', 'alert');
        await expect(notice).toContainText('This change could not be saved.');
        await expect(notice).toContainText(
            'Please tell the person who looks after the site.',
        );
        expect(saves.count()).toBe(5);
        await expect(summaryField(page)).toHaveValue(
            'The change the server fails',
        );
        expect(await recoveryKeys(page)).toHaveLength(1);

        failing = false;
        await summaryField(page).fill('A later change');
        await waitForSaved(page);
        await expect(notice).toHaveCount(0);
        expect(saves.count()).toBe(6);
        expect((await storedPiece(request, piece.id)).summary).toBe(
            'A later change',
        );
    });
});

test.describe('the order of photographs', () => {
    test('a draft: dragging a photo changes the order at once, and it is still so after a reload', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'dragging by mouse');
        const problems = watchForProblems(page);
        const piece = await pieceWithPhotos(page, request, testInfo, {
            label: 'Drag fox',
            status: 'draft',
            seeds: [641, 642, 643],
        });
        const [first, second, third] = storedOrder(piece);
        const said = page.locator('[data-field="photos"] [aria-live="polite"]');

        // Taken by its picture and dropped on the last photo, which is
        // below the window: the page scrolls while she holds it at the edge.
        await dragPhoto(page, 0, 2);
        expect(await tileOrder(page)).toEqual([second, third, first]);
        await expect(said).toHaveText('Moved to position 3 of 3.');
        await waitForSaved(page);
        expect(storedOrder(await storedPiece(request, piece.id))).toEqual([
            second,
            third,
            first,
        ]);

        // And back to the start, where it is the cover.
        await dragPhoto(page, 2, 0);
        expect(await tileOrder(page)).toEqual([first, second, third]);
        await expect(said).toHaveText(
            'Moved to the start. It is the cover now.',
        );
        await expect(photoTiles(page).nth(0)).toContainText('Cover');
        await waitForSaved(page);

        await dragPhoto(page, 1, 0);
        await waitForSaved(page);
        await page.reload();
        await expect(photoTiles(page)).toHaveCount(3);
        expect(await tileOrder(page)).toEqual([second, first, third]);
        expect(storedOrder(await storedPiece(request, piece.id))).toEqual([
            second,
            first,
            third,
        ]);
        // Each kept its own description through the moves.
        expect(
            photosInOrder(await storedPiece(request, piece.id)).map(
                (photo) => photo.alt_text,
            ),
        ).toEqual(['Drawn circle 642', 'Drawn circle 641', 'Drawn circle 643']);
        expect(problems).toEqual([]);
    });

    test('a piece on the site: a new order, dragged or by keyboard, is held until Save changes, then kept', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'dragging by mouse');
        const problems = watchForProblems(page);
        const piece = await pieceWithPhotos(page, request, testInfo, {
            label: 'Drag on the site fox',
            status: 'published',
            seeds: [651, 652, 653],
        });
        const [first, second, third] = storedOrder(piece);
        const saves = countSaves(page, piece.id);

        await dragPhoto(page, 0, 2);
        expect(await tileOrder(page)).toEqual([second, third, first]);
        await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');

        // Keyboard only: the last photo's Move up.
        await page.getByRole('button', { name: 'Move up: photo 3' }).focus();
        await page.keyboard.press('Enter');
        expect(await tileOrder(page)).toEqual([second, first, third]);
        await expect(page.locator(':focus')).toHaveAttribute(
            'id',
            `photo-${first}-up`,
        );
        await page.keyboard.press('Enter');
        expect(await tileOrder(page)).toEqual([first, second, third]);
        await page.getByRole('button', { name: 'Move down: photo 2' }).focus();
        await page.keyboard.press('Enter');
        expect(await tileOrder(page)).toEqual([first, third, second]);

        // Nothing has been sent, and the site has the order it had.
        expect(saves.count()).toBe(0);
        expect(storedOrder(await storedPiece(request, piece.id))).toEqual([
            first,
            second,
            third,
        ]);

        await page.getByRole('button', { name: 'Save changes' }).click();
        await waitForSaved(page);
        expect(storedOrder(await storedPiece(request, piece.id))).toEqual([
            first,
            third,
            second,
        ]);

        await page.reload();
        await expect(photoTiles(page)).toHaveCount(3);
        expect(await tileOrder(page)).toEqual([first, third, second]);
        expect(problems).toEqual([]);
    });

    test('on a phone the Move buttons change the order by touch, and it is kept', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(testInfo.project.name !== 'mobile', 'touch');
        const problems = watchForProblems(page);
        const piece = await pieceWithPhotos(page, request, testInfo, {
            label: 'Touch fox',
            status: 'draft',
            seeds: [661, 662],
        });
        const [first, second] = storedOrder(piece);

        await page.getByRole('button', { name: 'Move down: photo 1' }).tap();
        expect(await tileOrder(page)).toEqual([second, first]);
        await waitForSaved(page);
        await page.reload();
        await expect(photoTiles(page)).toHaveCount(2);
        expect(await tileOrder(page)).toEqual([second, first]);
        expect(storedOrder(await storedPiece(request, piece.id))).toEqual([
            second,
            first,
        ]);
        expect(problems).toEqual([]);
    });
});

test.describe('replacing a photograph and adding one twice', () => {
    test.beforeEach(({ page: _page }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
    });

    test('a photo has a label for her alone and a caption for the site: the caption is shown to visitors, the label never', async ({
        page,
        request,
    }, testInfo) => {
        const problems = watchForProblems(page);
        const piece = await pieceWithPhotos(page, request, testInfo, {
            label: 'Caption fox',
            status: 'published',
            seeds: [681, 682],
        });
        const tile = photoTiles(page).nth(0);
        const label = tile.getByRole('combobox', {
            name: /^Label, for you only/,
        });
        const caption = tile.getByRole('textbox', {
            name: /^Caption on the site/,
        });

        // Two fields, each saying who sees it; neither is needed.
        await expect(tile).toContainText('Visitors never see it.');
        await expect(tile).toContainText(
            'Visitors see these words beside the photo.',
        );
        await expect(caption).toHaveValue('');

        // Before she writes a caption the site names the views by their
        // place, and says nothing of hers.
        await label.fill('crop 2, retake');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await waitForSaved(page);
        const slug = (await storedPiece(request, piece.id)).slug as string;
        const site = await page.context().newPage();
        await site.goto(`/artwork/${slug}`);
        const line = site
            .locator('main article figure figcaption span')
            .first();
        await expect(line).toHaveText('View 1 of 2');
        await expect(site.getByRole('radio')).toHaveText(['View 1', 'View 2']);
        await expect(site.locator('body')).not.toContainText('crop 2');

        // A caption, saved with the rest.
        await caption.fill('Seen from the left');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await waitForSaved(page);
        const [first, second] = photosInOrder(
            await storedPiece(request, piece.id),
        );
        expect([first.label, first.caption]).toEqual([
            'crop 2, retake',
            'Seen from the left',
        ]);
        expect([second.label, second.caption]).toEqual([null, null]);

        // It is still there when she comes back.
        await page.reload();
        await expect(
            photoTiles(page)
                .nth(0)
                .getByRole('textbox', { name: /^Caption on the site/ }),
        ).toHaveValue('Seen from the left');
        await expect(
            photoTiles(page)
                .nth(0)
                .getByRole('combobox', { name: /^Label, for you only/ }),
        ).toHaveValue('crop 2, retake');

        // The site shows the caption, and still not the label.
        await site.reload();
        await expect(line).toHaveText('Seen from the left · view 1 of 2');
        await expect(site.getByRole('radio')).toHaveText(['View 1', 'View 2']);
        await expect(site.getByRole('radio').first()).toHaveAccessibleName(
            'View 1: Seen from the left',
        );
        await expect(site.locator('body')).not.toContainText('crop 2');
        await site.close();
        expect(problems).toEqual([]);
    });

    test('Replace on a piece on the site: the new photo keeps the place, label and description, and the site shows the old one until Save changes', async ({
        page,
        request,
    }, testInfo) => {
        const problems = watchForProblems(page);
        const piece = await pieceWithPhotos(page, request, testInfo, {
            label: 'Replace fox',
            status: 'published',
            seeds: [671, 672],
        });
        const [old, other] = photosInOrder(piece);

        // A label for the cover, saved, so there is one to keep.
        await page
            .getByRole('combobox', { name: /^Label/ })
            .first()
            .fill('Front');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await waitForSaved(page);

        const publicBefore = await request.get(old.public_thumbnail);
        expect(publicBefore.status()).toBe(200);
        const bytesBefore = await publicBefore.body();
        const saves = countSaves(page, piece.id);

        await page
            .getByLabel('Choose a photo to replace photo 1')
            .setInputFiles(await drawnImage(page, { seed: 673 }));

        // The new photo takes the old one's tile.
        await expect
            .poll(async () => (await tileOrder(page))[0])
            .not.toBe(old.id);
        await waitUntilPrepared(page, 2);
        const [replacement, second] = await tileOrder(page);
        expect(second).toBe(other.id);
        const tile = photoTiles(page).nth(0);
        await expect(tile).toContainText('Cover');
        await expect(tile).toContainText('Not on the site until you save');
        await expect(
            tile.getByRole('combobox', { name: /^Label/ }),
        ).toHaveValue('Front');
        await expect(
            tile.getByRole('textbox', { name: 'What the photo shows' }),
        ).toHaveValue('Drawn circle 671');
        await expect(photoTiles(page).nth(1)).not.toContainText(
            'Not on the site until you save',
        );
        await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');

        // Until Save: nothing sent, the old photo is the piece's cover on
        // the site, byte for byte, and the new one has no public address.
        expect(saves.count()).toBe(0);
        let stored = await storedPiece(request, piece.id);
        expect(storedOrder(stored).slice(0, 2)).toEqual([old.id, other.id]);
        const staged = stored.photos.find((photo) => photo.id === replacement);
        expect(staged?.state).toBe('staged');
        expect(staged?.removed).toBe(false);
        const oldStored = stored.photos.find((photo) => photo.id === old.id);
        expect(oldStored?.state).toBe('live');
        expect(oldStored?.removed).toBe(false);
        expect(oldStored?.public_thumbnail).toBe(old.public_thumbnail);
        const publicHeld = await request.get(old.public_thumbnail);
        expect(publicHeld.status()).toBe(200);
        expect((await publicHeld.body()).equals(bytesBefore)).toBe(true);
        const stagedAddress = staged?.public_thumbnail ?? '';
        expect(
            (await request.get(stagedAddress)).status(),
        ).toBeGreaterThanOrEqual(400);

        await page.getByRole('button', { name: 'Save changes' }).click();
        await waitForSaved(page);
        await expect(photoTiles(page).nth(0)).not.toContainText(
            'Not on the site until you save',
        );

        // After Save: the new one is the cover, with the old one's label
        // and description; the old one is a removed photo, off the site.
        stored = await storedPiece(request, piece.id);
        const live = photosInOrder(stored);
        expect(live.map((photo) => photo.id)).toEqual([replacement, other.id]);
        expect(live[0].state).toBe('live');
        expect(live[0].label).toBe('Front');
        expect(live[0].alt_text).toBe('Drawn circle 671');
        expect(live[1].alt_text).toBe('Drawn circle 672');
        expect(
            stored.photos.find((photo) => photo.id === old.id)?.removed,
        ).toBe(true);
        expect((await request.get(live[0].public_thumbnail)).status()).toBe(
            200,
        );
        expect(
            (await request.get(old.public_thumbnail)).status(),
        ).toBeGreaterThanOrEqual(400);
        expect((await request.get(live[1].public_thumbnail)).status()).toBe(
            200,
        );

        // Nothing is lost: the old photo waits under Removed photos.
        await expect(
            page.getByRole('button', { name: 'Removed photos (1)' }),
        ).toBeVisible();
        expect(problems).toEqual([]);
    });

    test('the same file added twice to one piece is asked about; to another piece it is not', async ({
        page,
        request,
    }, testInfo) => {
        const problems = watchForProblems(page);
        const piece = await createPiece(request, {
            title: uniqueTitle(testInfo, 'Twice fox'),
        });
        const elsewhere = await createPiece(request, {
            title: uniqueTitle(testInfo, 'Twice elsewhere fox'),
        });

        await openPiece(page, piece.id);
        const file = await drawnImage(page, { seed: 681 });
        await chooser(page).setInputFiles([file]);
        await waitUntilPrepared(page, 1);
        await waitForSaved(page);
        const question = page.getByRole('alertdialog', {
            name: 'This piece already has this photo. Keep both?',
        });
        await expect(question).toHaveCount(0);

        // The same file again: asked, with Keep both first.
        await chooser(page).setInputFiles([file]);
        await expect(question).toBeVisible({ timeout: 30_000 });
        await expect(question).toContainText(
            'The photo you just added is the same file as one this piece already has.',
        );
        await expect(
            question.getByRole('button', { name: 'Keep both' }),
        ).toBeFocused();
        await question
            .getByRole('button', { name: 'Remove the new copy' })
            .click();
        await expect(question).toBeHidden();
        await expect(photoTiles(page)).toHaveCount(1);
        await expect(
            page.getByRole('button', { name: 'Removed photos (1)' }),
        ).toBeVisible();
        await waitForSaved(page);
        let stored = await storedPiece(request, piece.id);
        expect(photosInOrder(stored)).toHaveLength(1);
        expect(stored.photos).toHaveLength(2);

        // And once more: Keep both keeps both.
        await chooser(page).setInputFiles([file]);
        await expect(question).toBeVisible({ timeout: 30_000 });
        await question.getByRole('button', { name: 'Keep both' }).click();
        await expect(question).toBeHidden();
        await waitUntilPrepared(page, 2);
        await waitForSaved(page);
        stored = await storedPiece(request, piece.id);
        expect(photosInOrder(stored)).toHaveLength(2);

        // The question is about one piece: the same file on another piece
        // is simply added.
        await openPiece(page, elsewhere.id);
        const arrived = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                /\/uploads\/photos(\?|$)/.test(response.url()),
        );
        await chooser(page).setInputFiles([file]);
        const answer = (await (await arrived).json()) as {
            duplicates: unknown[];
        };
        expect(answer.duplicates).toEqual([]);
        await waitUntilPrepared(page, 1);
        await waitForSaved(page);
        await expect(question).toHaveCount(0);
        expect(
            photosInOrder(await storedPiece(request, elsewhere.id)),
        ).toHaveLength(1);
        expect(problems).toEqual([]);
    });
});
