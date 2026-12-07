import { mkdirSync } from 'node:fs';
import type { Locator, Page } from '@playwright/test';
import { expect } from '@playwright/test';
import type { ImageFile } from './artwork-support';
import {
    chooser,
    createPiece,
    editUrl,
    idFromUrl,
    photoTiles,
    saveState,
    waitUntilPrepared,
} from './artwork-support';
import { signedInAs, test } from './auth';
import { settle } from './support';

/**
 * Not a test of behaviour: takes the pictures of the studio that the guide
 * in docs/guide/ shows, from the browser-testing instance. Run with
 * `make guide-screenshots`; it is left out of `make e2e`.
 *
 * Nothing real is shown. The pieces are made here under made-up names, their
 * photographs are painted in code (paintedStone below), and the person
 * signed in is the fixture administrator, "Ada Administrator". No screen
 * taken here shows a password, a code, a sign-in link or a real address.
 *
 * The tests run one after another, in this order, on a freshly reset
 * instance, so each picture shows the same thing every time (dates such as
 * "Changed 2 minutes ago" aside). `guide` is a laptop window; `guide-phone`
 * a phone (playwright.guide.config.ts).
 */
const IMAGES = 'docs/guide/images';

test.describe.configure({ mode: 'serial', timeout: 180_000 });

test.beforeAll(() => {
    mkdirSync(IMAGES, { recursive: true });
});

function onPhone(projectName: string): boolean {
    return projectName === 'guide-phone';
}

/**
 * A photograph of a painted stone that never existed: a pebble on cloth with
 * a simple pattern, drawn by the browser's canvas. `view` changes what is
 * on it, so that two views of one piece are different files.
 */
async function paintedStone(
    page: Page,
    {
        hue,
        view,
        width = 1200,
        height = 900,
    }: {
        hue: number;
        view: 'front' | 'reverse' | 'detail' | 'sharper';
        width?: number;
        height?: number;
    },
): Promise<ImageFile> {
    const base64 = await page.evaluate(
        async ({ hue, view, width, height }) => {
            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const context = canvas.getContext('2d');

            if (!context) {
                throw new Error('No 2d canvas');
            }

            // Cloth.
            context.fillStyle = 'hsl(40 30% 88%)';
            context.fillRect(0, 0, width, height);
            context.strokeStyle = 'hsl(40 25% 82%)';
            context.lineWidth = 2;

            for (let line = 0; line < width + height; line += 14) {
                context.beginPath();
                context.moveTo(line, 0);
                context.lineTo(line - height, height);
                context.stroke();
            }

            const cx = width / 2;
            const cy = height / 2;
            const rx = width * (view === 'detail' ? 0.62 : 0.34);
            const ry = height * (view === 'detail' ? 0.7 : 0.3);

            // Shadow, then the stone.
            context.fillStyle = 'hsl(40 20% 70% / 0.7)';
            context.beginPath();
            context.ellipse(cx + 18, cy + 26, rx, ry, 0, 0, Math.PI * 2);
            context.fill();

            const stone = context.createRadialGradient(
                cx - rx * 0.3,
                cy - ry * 0.4,
                rx * 0.1,
                cx,
                cy,
                rx,
            );
            stone.addColorStop(0, 'hsl(210 8% 74%)');
            stone.addColorStop(1, 'hsl(210 10% 52%)');
            context.fillStyle = stone;
            context.beginPath();
            context.ellipse(cx, cy, rx, ry, 0, 0, Math.PI * 2);
            context.fill();
            context.save();
            context.clip();

            if (view === 'reverse') {
                // The back: bare stone with a small painted mark.
                context.fillStyle = `hsl(${hue} 55% 40%)`;
                context.beginPath();
                context.arc(cx + rx * 0.45, cy + ry * 0.35, 22, 0, Math.PI * 2);
                context.fill();
            } else {
                // The painted side: bands of colour and a row of dots.
                // "sharper" is the same stone photographed again: finer
                // bands and more dots, so it is a different file.
                const again = view === 'sharper';

                for (let band = 0; band < 5; band++) {
                    const y = cy - ry * 0.25 + band * ry * 0.3;
                    context.strokeStyle = `hsl(${(hue + band * 28) % 360} 55% ${42 + band * 5}%)`;
                    context.lineWidth = ry * (again ? 0.11 : 0.16);
                    context.beginPath();

                    for (let x = cx - rx; x <= cx + rx; x += 8) {
                        const wave =
                            Math.sin(((x - cx) / rx) * Math.PI * 1.5 + band) *
                            ry *
                            0.06;
                        context.lineTo(x, y + wave);
                    }

                    context.stroke();
                }

                context.fillStyle = 'hsl(45 80% 92%)';

                const dots = again ? 6 : 4;

                for (let dot = -dots; dot <= dots; dot++) {
                    context.beginPath();
                    context.arc(
                        cx + dot * rx * (again ? 0.12 : 0.17),
                        cy - ry * 0.55 + Math.abs(dot) * ry * 0.05,
                        ry * 0.035,
                        0,
                        Math.PI * 2,
                    );
                    context.fill();
                }
            }

            context.restore();
            context.fillStyle = 'hsl(40 15% 45%)';
            context.font = `${Math.round(height * 0.03)}px sans-serif`;
            context.textAlign = 'right';
            context.fillText('Sample picture', width - 24, height - 24);

            const blob = await new Promise<Blob | null>((resolve) =>
                canvas.toBlob(resolve, 'image/jpeg', 0.9),
            );

            if (!blob) {
                throw new Error('The canvas made no image');
            }

            const bytes = new Uint8Array(await blob.arrayBuffer());
            let binary = '';

            for (const byte of bytes) {
                binary += String.fromCharCode(byte);
            }

            return btoa(binary);
        },
        { hue, view, width, height },
    );

    return {
        name: `sample-stone-${view}.jpg`,
        mimeType: 'image/jpeg',
        buffer: Buffer.from(base64, 'base64'),
    };
}

/** Passing messages are left out of a picture unless it is about them. */
async function hideMessages(page: Page, hidden: boolean): Promise<void> {
    await page.evaluate((hide) => {
        let style = document.getElementById('guide-hide-messages');

        if (!style) {
            style = document.createElement('style');
            style.id = 'guide-hide-messages';
            document.head.append(style);
        }

        style.textContent = hide
            ? '[data-sonner-toaster] { display: none !important; }'
            : '';
    }, hidden);
}

/**
 * Takes one picture for the guide: of the window as she sees it, or of one
 * part of the screen (`of`).
 */
async function shot(
    page: Page,
    name: string,
    {
        of,
        messages = false,
        top = false,
        jpeg = false,
    }: {
        of?: Locator;
        messages?: boolean;
        top?: boolean;
        /** For a screen that is mostly painting: far smaller than a PNG. */
        jpeg?: boolean;
    } = {},
): Promise<void> {
    await settle(page);
    await hideMessages(page, !messages);

    if (top) {
        await page.evaluate(() => window.scrollTo({ top: 0 }));
    }

    // Nothing left with the keyboard's focus ring or a blinking cursor.
    await page.evaluate(() =>
        (document.activeElement as HTMLElement | null)?.blur(),
    );

    if (of) {
        await of.scrollIntoViewIfNeeded();
    }

    // Pictures load as they come into the window: wait for those in it.
    await page.waitForFunction(() =>
        Array.from(document.images)
            .filter((image) => {
                const box = image.getBoundingClientRect();

                return (
                    box.width > 0 &&
                    box.bottom > 0 &&
                    box.top < window.innerHeight
                );
            })
            .every((image) => image.complete && image.naturalWidth > 0),
    );

    const options = {
        path: `${IMAGES}/${name}.${jpeg ? 'jpg' : 'png'}`,
        ...(jpeg ? { type: 'jpeg' as const, quality: 82 } : {}),
        animations: 'disabled',
        caret: 'hide',
    } as const;

    if (of) {
        await of.screenshot(options);
    } else {
        await page.screenshot(options);
    }
}

async function waitForSaved(page: Page): Promise<void> {
    await expect(saveState(page)).toHaveAttribute('data-status', 'saved', {
        timeout: 20_000,
    });
}

function actionBar(page: Page): Locator {
    return page.locator('[data-slot="action-bar"]');
}

test.describe('signing in', () => {
    test.use({ storageState: { cookies: [], origins: [] } });

    test('the sign-in page', async ({ page }, testInfo) => {
        test.skip(onPhone(testInfo.project.name), 'laptop only');

        await page.goto('/login');
        await expect(
            page.getByRole('button', { name: 'Sign in with a passkey' }),
        ).toBeVisible();
        await shot(page, 'sign-in');
    });
});

test.describe('the studio', () => {
    test.use({ storageState: signedInAs('administrator') });

    test('home', async ({ page }, testInfo) => {
        await page.goto('/studio');
        await expect(
            page.getByRole('heading', { name: 'Hello, Ada' }),
        ).toBeVisible();
        await shot(
            page,
            onPhone(testInfo.project.name) ? 'phone-home' : 'home',
        );

        if (onPhone(testInfo.project.name)) {
            await page.emulateMedia({ reducedMotion: 'reduce' });
            await page.getByRole('button', { name: 'Menu' }).click();
            await page.getByRole('dialog').waitFor();
            await shot(page, 'phone-menu');
        }
    });

    test('adding a piece, and the piece afterwards', async ({
        page,
    }, testInfo) => {
        const phone = onPhone(testInfo.project.name);
        const title = phone ? 'Sample wren on slate' : 'Sample river stone';

        await page.goto('/studio/artwork/add');
        await expect(
            page.getByRole('heading', { level: 2, name: 'Photos' }),
        ).toBeVisible();

        if (!phone) {
            await shot(page, 'add-start');
        }

        await chooser(page).setInputFiles([
            await paintedStone(page, { hue: phone ? 150 : 200, view: 'front' }),
            await paintedStone(page, {
                hue: phone ? 150 : 200,
                view: 'reverse',
            }),
        ]);
        await expect(page).toHaveURL(
            /\/studio\/artwork\/\d+\/add\?step=photos$/,
        );
        const id = idFromUrl(page.url());
        await waitUntilPrepared(page, 2);

        const labels = page.getByRole('combobox', { name: /^Label/ });
        const shows = page.getByRole('textbox', {
            name: 'What the photo shows',
        });
        await labels.nth(0).fill('Front');
        await shows
            .nth(0)
            .fill(
                phone
                    ? 'The front: wavy green and blue bands.'
                    : 'The front of the stone: wavy bands of blue and purple under a row of pale dots.',
            );
        await labels.nth(1).fill('Reverse');
        await shows
            .nth(1)
            .fill(
                'The back of the stone: bare grey, with one small dot of paint.',
            );
        await waitForSaved(page);

        if (phone) {
            await photoTiles(page)
                .nth(0)
                .evaluate((tile) => {
                    tile.scrollIntoView({ block: 'start' });
                    window.scrollBy({ top: -90 });
                });
            await shot(page, 'phone-add-photos', { jpeg: true });

            return;
        }

        await shot(page, 'add-photo', { of: photoTiles(page).nth(0) });

        await page.getByRole('button', { name: 'Next: What it is' }).click();
        await page.getByRole('textbox', { name: /^Title/ }).fill(title);
        await page
            .locator('[data-field="category_id"] input[type="radio"]')
            .first()
            .check();
        await page
            .getByRole('textbox', { name: /^A sentence about it/ })
            .fill('A smooth river stone painted with wavy bands of colour.');
        await page.getByRole('button', { name: 'Next: Details' }).click();
        await page.getByRole('textbox', { name: /^Year/ }).fill('2026');
        await page.getByRole('textbox', { name: /^Size/ }).fill('8 x 6 cm');
        await page
            .getByRole('textbox', { name: /^Made with/ })
            .fill('Acrylic paint');
        await page
            .getByRole('textbox', { name: /^Painted on/ })
            .fill('A river stone');
        await page.getByRole('button', { name: 'Next: Selling' }).click();
        await page
            .getByRole('radio', { name: 'Available', exact: true })
            .check();
        await page.getByRole('textbox', { name: /^Price/ }).fill('120');
        await page
            .getByRole('button', { name: 'Next: Check and finish' })
            .click();
        await waitForSaved(page);
        await expect(page.locator('[data-slot="missing-list"]')).toContainText(
            'Nothing is missing',
        );
        // The picture in the preview has no size until it has loaded, so
        // the general wait in shot() does not see it: wait for it by name.
        await page.waitForFunction(() =>
            Array.from(document.querySelectorAll('main img')).some(
                (image) =>
                    image instanceof HTMLImageElement &&
                    image.complete &&
                    image.naturalWidth > 0 &&
                    image.getBoundingClientRect().width > 200,
            ),
        );
        await shot(page, 'add-check', { top: true });

        // The same piece on its own screen, still a draft.
        await page.goto(editUrl(id));
        await expect(
            page.getByRole('heading', { level: 2, name: 'Photos' }),
        ).toBeVisible();
        await waitUntilPrepared(page, 2);
        await shot(page, 'piece-draft');

        // Prints, in Selling.
        await page
            .getByRole('button', { name: 'Offer prints of this piece' })
            .click();
        const newPrint = page.locator('[data-slot="print-new"]');
        await newPrint.getByRole('textbox', { name: /^Size/ }).fill('A4');
        await newPrint
            .getByRole('textbox', { name: /^Price in dollars/ })
            .fill('45');
        await page.getByRole('button', { name: 'Add this print' }).click();
        await waitForSaved(page);
        await page.getByRole('button', { name: 'Add another print' }).click();
        await newPrint.getByRole('textbox', { name: /^Size/ }).fill('A3');
        await newPrint
            .getByRole('textbox', { name: /^Price in dollars/ })
            .fill('70');
        await shot(page, 'prints', { of: page.locator('#section-selling') });
        await newPrint.getByRole('button', { name: 'Cancel' }).click();
        await waitForSaved(page);

        // On the site.
        await hideMessages(page, false);
        await page.getByRole('button', { name: 'Put on the site' }).click();
        await expect(page.getByText('is on the site now.')).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Save changes' }),
        ).toBeVisible();
        await shot(page, 'put-on-site', { messages: true, top: true });

        // A change that waits for Save changes.
        await page
            .getByRole('textbox', { name: /^Title/ })
            .fill(`${title}, blue and purple`);
        await expect(saveState(page)).toHaveAttribute('data-status', 'unsaved');
        await page
            .getByRole('textbox', { name: /^Title/ })
            .evaluate((field) => field.scrollIntoView({ block: 'center' }));
        await shot(page, 'piece-on-site-unsaved');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await waitForSaved(page);

        // A photo replaced, and the old one waiting to come back.
        await page
            .getByLabel('Choose a photo to replace photo 1')
            .setInputFiles(
                await paintedStone(page, { hue: 200, view: 'sharper' }),
            );
        await expect(photoTiles(page).nth(0)).toContainText(
            'Not on the site until you save',
            { timeout: 30_000 },
        );
        await waitUntilPrepared(page, 2);
        await shot(page, 'photo-replaced', { of: photoTiles(page).nth(0) });
        await page.getByRole('button', { name: 'Save changes' }).click();
        await waitForSaved(page);
        await page.getByRole('button', { name: 'Removed photos (1)' }).click();
        const removed = page.locator('[data-slot="removed-photos"]');
        await expect(removed).toBeVisible();
        await shot(page, 'removed-photos', {
            of: page.locator('[data-field="photos"] > :last-child'),
        });

        // Taking it off the site again.
        await shot(page, 'take-off-site', {
            of: page.locator('section[aria-labelledby="artwork-more-actions"]'),
        });
    });

    test('the list of pieces and the trash', async ({
        page,
        request,
    }, testInfo) => {
        test.skip(onPhone(testInfo.project.name), 'laptop only');
        const piece = await createPiece(request, {
            title: 'Sample robin on slate',
        });

        await page.goto('/studio/artwork');
        await expect(page.locator('[data-slot="item-list"]')).toBeVisible();
        await shot(page, 'artwork-list');

        await page.goto(editUrl(piece.id));
        await page.getByRole('button', { name: 'Move to trash' }).click();
        const dialog = page.getByRole('alertdialog');
        await expect(dialog).toContainText('Nothing is deleted');
        await shot(page, 'move-to-trash', { of: dialog });
        await dialog.getByRole('button', { name: 'Move to trash' }).click();
        await expect(page).toHaveURL(/\/studio\/artwork$/);
        await page.getByRole('link', { name: /^Trash/ }).click();
        await expect(page).toHaveURL(/state=trash/);
        await expect(
            page.getByRole('button', {
                name: 'Restore Sample robin on slate',
            }),
        ).toBeVisible();
        await shot(page, 'trash');
    });

    test('the About page with a picture in the text', async ({
        page,
    }, testInfo) => {
        test.skip(onPhone(testInfo.project.name), 'laptop only');

        await page.goto('/studio/pages/about');
        const toolbar = page.getByRole('toolbar', { name: 'Text formatting' });
        await expect(toolbar).toBeVisible();
        const text = page.getByRole('textbox', { name: 'Main text' });
        await page
            .getByLabel('Introduction')
            .fill('I paint river stones, slate and small wooden things.');
        await text.click();
        await page.keyboard.type(
            'Every stone is found on a walk and painted at my kitchen table. This page is a sample: the words and the picture were made up for the guide.',
        );
        await page.keyboard.press('Enter');

        await toolbar
            .getByRole('button', { name: 'Picture', exact: true })
            .click();
        const dialog = page.getByRole('dialog', { name: 'Add a picture' });
        await expect(dialog).toBeVisible();
        await dialog.getByLabel('The picture', { exact: true }).setInputFiles(
            await paintedStone(page, {
                hue: 20,
                view: 'detail',
                width: 1200,
                height: 700,
            }),
        );
        await dialog
            .getByRole('textbox', { name: 'What the picture shows' })
            .fill(
                'A close view of a painted stone: wavy bands of red and orange.',
            );
        await shot(page, 'page-add-picture', { of: dialog });
        await dialog.getByRole('button', { name: 'Add the picture' }).click();
        await expect(dialog).toHaveCount(0);
        await expect(page.locator('[data-slot="page-picture"]')).toHaveCount(
            1,
            { timeout: 30_000 },
        );
        await expect(page.locator('[data-slot="photo-preparing"]')).toHaveCount(
            0,
            { timeout: 60_000 },
        );
        await expect(
            text.locator('[data-slot="rich-text-picture"] img'),
        ).toBeVisible();
        await waitForSaved(page);
        await toolbar.scrollIntoViewIfNeeded();
        await page.evaluate(() => window.scrollBy({ top: -120 }));
        await shot(page, 'page-about');
    });

    test('site settings', async ({ page }, testInfo) => {
        test.skip(onPhone(testInfo.project.name), 'laptop only');

        await page.goto('/studio/site-settings');
        await expect(page.locator('[data-slot="theme-picker"]')).toBeVisible();
        await shot(page, 'site-settings-look', { jpeg: true });
        // Typed, not saved: the settings are left as they were.
        const headline = page.locator('#site-home-headline');
        await headline.fill('Painted stones from the river');
        await headline.evaluate((element) =>
            element.scrollIntoView({ block: 'center' }),
        );
        await shot(page, 'site-settings-words');
    });

    test('what the save messages look like', async ({
        page,
        context,
        request,
    }, testInfo) => {
        test.skip(onPhone(testInfo.project.name), 'laptop only');
        const piece = await createPiece(request, {
            title: 'Sample heron at dawn',
        });
        const save = new RegExp(`/studio/artwork/${piece.id}$`);
        const title = page.locator('#artwork-title');
        const sentence = page.locator('#artwork-summary');

        await page.goto(editUrl(piece.id));
        await expect(
            page.getByRole('heading', { level: 2, name: 'Photos' }),
        ).toBeVisible();
        await sentence.fill('A heron standing in the shallows.');
        await waitForSaved(page);
        await shot(page, 'save-saved', { of: actionBar(page) });

        // The connection is gone.
        await context.setOffline(true);
        await sentence.fill('A heron standing in the shallows at first light.');
        await expect(saveState(page)).toContainText(
            'Not saved yet Trying again…',
        );
        await shot(page, 'save-not-saved', { of: actionBar(page) });
        await context.setOffline(false);
        await waitForSaved(page);

        // Changed somewhere else: another tab saves first.
        const other = await context.newPage();
        await other.goto(editUrl(piece.id));
        await other
            .locator('#artwork-title')
            .fill('Sample heron at first light');
        await expect(saveState(other)).toHaveAttribute('data-status', 'saved', {
            timeout: 20_000,
        });
        await other.close();
        await title.fill('Sample heron in the morning');
        const changed = page.getByRole('alertdialog', {
            name: 'This piece was changed somewhere else.',
        });
        await expect(changed).toBeVisible();
        await shot(page, 'save-changed-elsewhere', { of: changed });
        await changed
            .getByRole('button', { name: 'Show me the latest' })
            .click();
        await waitForSaved(page);

        // The studio cannot store a change, however often it tries.
        let failing = true;
        let sent = 0;
        await page.route(save, async (route) => {
            if (failing && route.request().method() === 'PUT') {
                sent++;
                await route.fulfill({ status: 500, body: 'Server error' });

                return;
            }

            await route.continue();
        });
        await sentence.fill('A heron standing quite still.');

        for (let attempt = 1; attempt < 5; attempt++) {
            await expect.poll(() => sent).toBe(attempt);
            await page.getByRole('button', { name: 'Try now' }).click();
        }

        const notice = page.locator('[data-problem="stuck"]');
        await expect(notice).toBeVisible();
        await shot(page, 'save-tell-someone', { of: notice });
        failing = false;
        await sentence.fill('A heron standing quite still in the shallows.');
        await waitForSaved(page);
    });
});
