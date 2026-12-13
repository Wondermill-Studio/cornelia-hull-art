import { mkdirSync } from 'node:fs';
import type { Page } from '@playwright/test';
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
 * A piece's front and reverse for the home page's "Turn it over" (D-297):
 * one button under each photo, beside "Use as thumbnail", and a panel
 * after the thumbnail's that says in words what is chosen.
 *
 * | Chosen so far | The photo that holds a side | Every other photo |
 * | ------------- | --------------------------- | ----------------- |
 * | Nothing       |                             | "Turn it over"    |
 * | The front     | "Front", pressed            | "Use as reverse"  |
 * | The reverse   | "Reverse", pressed          | "Use as front"    |
 * | Both          | each pressed                | no button         |
 *
 * A front and a reverse are saved only together: one without the other is
 * shown here and never stored.
 */
test.use({ storageState: signedInAs('editor') });
test.describe.configure({ timeout: 180_000 });

const SHOTS = 'storage/app/browser/screenshots';

const panel = (page: Page) => page.locator('[data-field="turn-it-over"]');
const chosen = (page: Page) =>
    page.locator('[data-slot="turn-it-over-chosen"]');
const sideButtons = (page: Page) =>
    page.locator('[data-slot="photo-side-action"]');
const button = (page: Page, name: string) =>
    page.getByRole('button', { name, exact: true });

async function waitForSaved(page: Page): Promise<void> {
    await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
        timeout: 20_000,
    });
}

/** A piece with three drawn photographs, each described, open in its editor. */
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
        files.push(await drawnImage(page, { seed, width: 600, height: 400 }));
    }

    await chooser(page).setInputFiles(files);
    await waitUntilPrepared(page, seeds.length);
    await describePhotos(
        page,
        seeds.map((seed) => `Drawn circle ${seed}`),
    );
}

/** The sides the stored piece's photographs hold, in their order. */
async function storedSides(
    request: Parameters<typeof storedPiece>[0],
    id: number,
): Promise<(string | null)[]> {
    return (await storedPiece(request, id)).photos
        .filter((photo) => !photo.removed)
        .sort((a, b) => a.position - b.position)
        .map((photo) => photo.face);
}

/** The words on the side buttons, in the order of the photos. */
async function buttonWords(page: Page): Promise<string[]> {
    return (await sideButtons(page).allTextContents()).map((text) =>
        text.trim(),
    );
}

test('one button a photo chooses the front and the reverse, and they are saved only together', async ({
    page,
    request,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
    const problems = watchForProblems(page);
    const title = uniqueTitle(testInfo, 'Two sided heron');
    const piece = await createPiece(request, { title });
    await pieceWithPhotos(page, piece, [811, 812, 813]);
    await waitForSaved(page);

    // Nothing chosen: every photo offers it, beside "Use as thumbnail".
    expect(await buttonWords(page)).toEqual([
        'Turn it over',
        'Turn it over',
        'Turn it over',
    ]);
    await expect(
        page.locator('[data-slot="photo-uses"]').first().getByRole('button'),
    ).toHaveText(['Use as thumbnail', 'Turn it over']);
    await expect(chosen(page)).toContainText('Nothing chosen.');
    await expect(page.locator('[data-slot="piece-flags"]')).not.toContainText(
        'Turn it over',
    );

    // The first press makes that photo the front; the others offer the reverse.
    await button(page, 'Turn it over: photo 1').click();
    expect(await buttonWords(page)).toEqual([
        'Front',
        'Use as reverse',
        'Use as reverse',
    ]);
    const front = button(page, 'Front: photo 1');
    await expect(front).toHaveAttribute('aria-pressed', 'true');
    await expect(front).toBeFocused();
    await expect(button(page, 'Use as reverse: photo 2')).toHaveAttribute(
        'aria-pressed',
        'false',
    );
    await expect(chosen(page)).toContainText('Front: photo 1. No reverse yet.');
    await expect(chosen(page)).toContainText(
        'Until both are chosen, neither is saved.',
    );

    // Pressed again it is the reverse, and the others offer the front.
    await front.click();
    expect(await buttonWords(page)).toEqual([
        'Reverse',
        'Use as front',
        'Use as front',
    ]);
    await expect(chosen(page)).toContainText('Reverse: photo 1. No front yet.');

    // One side alone is never saved, here or by a save of something else.
    await page.getByLabel('Title').fill(`${title} again`);
    await waitForSaved(page);
    expect(await storedSides(request, piece.id)).toEqual([null, null, null]);
    expect(await buttonWords(page)).toEqual([
        'Reverse',
        'Use as front',
        'Use as front',
    ]);

    // A third press clears it.
    await button(page, 'Reverse: photo 1').click();
    expect(await buttonWords(page)).toEqual([
        'Turn it over',
        'Turn it over',
        'Turn it over',
    ]);

    // By keyboard: the front, then the reverse on another photo. With
    // both chosen the other photos have no button.
    await button(page, 'Turn it over: photo 1').focus();
    await page.keyboard.press('Enter');
    await button(page, 'Use as reverse: photo 3').focus();
    await page.keyboard.press('Space');
    expect(await buttonWords(page)).toEqual(['Front', 'Reverse']);
    await expect(button(page, 'Reverse: photo 3')).toBeFocused();
    // Kept for the eye: a pressed button beside the ones still offered.
    mkdirSync(SHOTS, { recursive: true });
    await page
        .locator('[data-slot="photo-list"]')
        .screenshot({ path: `${SHOTS}/artwork--turn-it-over--desktop.png` });
    await expect(chosen(page)).toHaveAttribute('role', 'status');
    await expect(chosen(page)).toContainText(
        'Front: photo 1. Reverse: photo 3.',
    );
    await waitForSaved(page);
    expect(await storedSides(request, piece.id)).toEqual([
        'front',
        null,
        'reverse',
    ]);
    // A draft: chosen, and shown once the piece is on the site.
    await expect(panel(page)).toContainText(
        'The home page can show it once the piece is on the site.',
    );
    await expect(
        page.locator('[data-slot="piece-flags"] [data-flag="turn-it-over"]'),
    ).toHaveText('Turn it over');
    expect(await accessibilityFindings(page)).toEqual([]);

    // Pressing a chosen side clears it; the photos offer that side again,
    // and with one side left neither is kept.
    await button(page, 'Front: photo 1').click();
    expect(await buttonWords(page)).toEqual([
        'Use as front',
        'Use as front',
        'Reverse',
    ]);
    await waitForSaved(page);
    expect(await storedSides(request, piece.id)).toEqual([null, null, null]);
    await expect(
        page.locator('[data-slot="piece-flags"] [data-flag="turn-it-over"]'),
    ).toHaveCount(0);

    await button(page, 'Use as front: photo 2').click();
    expect(await buttonWords(page)).toEqual(['Front', 'Reverse']);
    await waitForSaved(page);
    expect(await storedSides(request, piece.id)).toEqual([
        null,
        'front',
        'reverse',
    ]);

    // As she left it, after a reload; and the list flags the piece.
    await page.reload();
    expect(await buttonWords(page)).toEqual(['Front', 'Reverse']);
    await expect(chosen(page)).toContainText(
        'Front: photo 2. Reverse: photo 3.',
    );

    // "Clear front and reverse" clears both, and can be put back.
    await panel(page)
        .getByRole('button', { name: 'Clear front and reverse' })
        .click();
    expect(await buttonWords(page)).toEqual([
        'Turn it over',
        'Turn it over',
        'Turn it over',
    ]);
    await page.getByRole('button', { name: 'Put it back' }).click();
    expect(await buttonWords(page)).toEqual(['Front', 'Reverse']);
    await waitForSaved(page);
    expect(await storedSides(request, piece.id)).toEqual([
        null,
        'front',
        'reverse',
    ]);

    // Removing a side's photo leaves the other as the one side chosen:
    // nothing is kept until it has a partner again.
    await page.getByRole('button', { name: 'Remove: photo 3' }).click();
    expect(await buttonWords(page)).toEqual(['Use as reverse', 'Front']);
    await waitForSaved(page);
    expect(await storedSides(request, piece.id)).toEqual([null, null]);
    await button(page, 'Use as reverse: photo 1').click();
    await waitForSaved(page);
    expect(await storedSides(request, piece.id)).toEqual(['reverse', 'front']);

    await page.goto(`/studio/artwork?search=${encodeURIComponent(title)}`);
    await expect(
        page.locator(
            `[data-piece-id="${piece.id}"] [data-flag="turn-it-over"]`,
        ),
    ).toHaveText('Turn it over');
    expect(problems).toEqual([]);
});

test('on a piece on the site the sides change only at Save, and the home page then chooses from it', async ({
    page,
    request,
    context,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'behaviour, not layout');
    const title = uniqueTitle(testInfo, 'Public two sides');
    const piece = await createPiece(request, { title, status: 'published' });
    await pieceWithPhotos(page, piece, [821, 822]);
    await page.getByRole('button', { name: 'Save changes' }).click();
    await waitForSaved(page);

    await button(page, 'Turn it over: photo 1').click();
    await button(page, 'Use as reverse: photo 2').click();
    await expect(panel(page)).toContainText('Not on the site until you save');
    expect(await storedSides(request, piece.id)).toEqual([null, null]);

    // Discard puts it back as it was: nothing chosen.
    await page.getByRole('button', { name: 'Discard changes' }).click();
    await expect(sideButtons(page)).toHaveText([
        'Turn it over',
        'Turn it over',
    ]);

    await button(page, 'Turn it over: photo 2').click();
    await button(page, 'Use as reverse: photo 1').click();
    await page.getByRole('button', { name: 'Save changes' }).click();
    await waitForSaved(page);
    expect(await storedSides(request, piece.id)).toEqual(['reverse', 'front']);
    await expect(
        panel(page).locator('[data-slot="turn-it-over-status"]'),
    ).toContainText(
        /this is one of them\.|This is the one piece the home page has to show there\./,
    );
    await expect(
        page.locator('[data-slot="piece-flags"] [data-flag="turn-it-over"]'),
    ).toBeVisible();

    // The home page shows one of the pieces with both sides, a different
    // one from view to view: within some views, this one, front first.
    const stored = await storedPiece(request, piece.id);
    const site = await context.newPage();
    const section = site.locator('section[aria-labelledby="turn-title"]');
    let seen = false;

    for (let view = 0; view < 60 && !seen; view++) {
        await site.goto('/');
        await expect(section).toBeVisible();
        seen =
            (await section
                .getByRole('link', { name: `See ${stored.title}` })
                .count()) > 0;
    }

    expect(seen, 'the piece was shown within 60 views').toBe(true);
    await expect(section.locator('figure img').first()).toHaveAttribute(
        'alt',
        'Drawn circle 822',
    );
});

test('the buttons keep their size and the page its width on a phone', async ({
    page,
    request,
}, testInfo) => {
    test.skip(testInfo.project.name !== 'mobile', 'layout on a phone');
    const title = uniqueTitle(testInfo, 'Narrow two sides');
    const piece = await createPiece(request, { title });
    await pieceWithPhotos(page, piece, [831, 832]);

    await button(page, 'Turn it over: photo 1').click();
    await button(page, 'Use as reverse: photo 2').click();

    for (const side of await sideButtons(page).all()) {
        const box = await side.boundingBox();
        expect(box?.height ?? 0).toBeGreaterThanOrEqual(44);
    }

    const overflow = await page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
    expect(overflow, 'no horizontal overflow').toBeLessThanOrEqual(0);
    expect(await accessibilityFindings(page)).toEqual([]);
});
