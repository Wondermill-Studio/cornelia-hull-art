import { mkdirSync } from 'node:fs';
import type {
    APIRequestContext,
    Browser,
    Locator,
    Page,
} from '@playwright/test';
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
import { latestEmailTo, linkIn } from './mailpit';
import { whole } from './public-support';
import {
    closeShop,
    makePiece,
    makeSeries,
    open,
    openShop,
    pictures,
} from './shop-support';
import type { ShopPiece } from './shop-support';
import { settle } from './support';

/**
 * Not a test of behaviour: takes the pictures of the studio that the guide
 * in docs/guide/ shows, from the browser-testing instance. Run with
 * `make guide-screenshots`; it is left out of `make e2e`.
 *
 * Nothing real is shown. The pieces are made here under made-up names, their
 * photographs are painted in code (paintedStone below, or the fixtures' own
 * sample pictures), and the person signed in is the fixture administrator,
 * "Ada Administrator". No screen taken here shows a password, a code, a
 * sign-in link or a real address.
 *
 * The shop's pictures come last ("the shop" below): the shop is turned on
 * for them and off again afterwards. Their buyers and requesters are
 * made up (BUYERS, REQUESTERS), with addresses that do not exist, and
 * every payment goes through the test payment page, which takes no
 * money. An order's, a request's and a quote's own page are known only
 * by their address, so those tests keep no trace and never open such an
 * address with page.goto; a picture of the page never shows its address.
 *
 * The tests run one after another, in this order, on a freshly reset
 * instance, so each picture shows the same thing every time (dates such as
 * "Changed 2 minutes ago" aside). `guide` is a laptop window; `guide-phone`
 * a phone (playwright.guide.config.ts).
 */
const IMAGES = 'docs/guide/images';

test.describe.configure({ mode: 'serial', timeout: 180_000 });

// An order's, a request's and a quote's own page are known only by their
// address (the shop's pictures, below). So this file keeps no trace, picture
// or film of a failure, which would name the address: the pictures it takes
// itself are of the page alone.
test.use({ trace: 'off', screenshot: 'off', video: 'off' });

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

/** The bar that stays at the bottom of the window, for shot()'s `bar`. */
async function hideActionBar(page: Page, hidden: boolean): Promise<void> {
    await page.evaluate((hide) => {
        let style = document.getElementById('guide-hide-bar');

        if (!style) {
            style = document.createElement('style');
            style.id = 'guide-hide-bar';
            document.head.append(style);
        }

        style.textContent = hide
            ? '[data-slot="action-bar"] { display: none !important; }'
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
        bar = true,
    }: {
        of?: Locator;
        messages?: boolean;
        top?: boolean;
        /** For a screen that is mostly painting: far smaller than a PNG. */
        jpeg?: boolean;
        /**
         * False for a part of the screen taller than the window: the bar
         * that stays at the bottom of the window ("Saved", "Save changes")
         * would otherwise be drawn across the middle of it.
         */
        bar?: boolean;
    } = {},
): Promise<void> {
    await settle(page);
    await hideMessages(page, !messages);
    await hideActionBar(page, !bar);

    if (top) {
        await page.evaluate(() => window.scrollTo({ top: 0 }));
    }

    // Nothing left with the keyboard's focus ring or a blinking cursor.
    await page.evaluate(() =>
        (document.activeElement as HTMLElement | null)?.blur(),
    );
    // Nor a button drawn as if the pointer were resting on it.
    await page.mouse.move(0, 0);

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

        // Its two sides for the home page's "Turn it over".
        await page
            .getByRole('button', { name: 'Turn it over: photo 1' })
            .click();
        await page
            .getByRole('button', { name: 'Use as reverse: photo 2' })
            .click();
        await waitForSaved(page);
        await shot(page, 'turn-it-over', {
            of: page.locator('[data-field="turn-it-over"]'),
        });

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
            .getByRole('radio', { name: 'For sale', exact: true })
            .check();
        await expect(
            page.getByRole('radio', { name: 'Available', exact: true }),
        ).toBeChecked();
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
        await page.getByRole('button', { name: 'Status: All' }).click();
        await page.getByRole('menuitemradio', { name: /^Trash/ }).click();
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
            'Not saved yet. Trying again…',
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

// The shop -----------------------------------------------------------------

type MadeUpBuyer = {
    name: string;
    email: string;
    line1: string;
    line2: string;
    city: string;
    state: string;
    postal_code: string;
};

/** People who do not exist, at addresses that do not either. */
const BUYERS: Record<'grace' | 'sam' | 'lee', MadeUpBuyer> = {
    grace: {
        name: 'Grace Sample',
        email: 'grace.sample@example.com',
        line1: '22 Sample Avenue',
        line2: 'Apartment 3',
        city: 'Sampleton',
        state: 'OR',
        postal_code: '00001',
    },
    sam: {
        name: 'Sam Example',
        email: 'sam.example@example.com',
        line1: '7 Example Lane',
        line2: '',
        city: 'Exampleville',
        state: 'IL',
        postal_code: '00000',
    },
    lee: {
        name: 'Lee Sample',
        email: 'lee.sample@example.com',
        line1: '3 Sample Court',
        line2: '',
        city: 'Sampleton',
        state: 'OR',
        postal_code: '00001',
    },
};

const REQUESTERS = {
    robin: { name: 'Robin Example', email: 'robin.example@example.com' },
    pat: { name: 'Pat Sample', email: 'pat.sample@example.com' },
    jo: { name: 'Jo Example', email: 'jo.example@example.com' },
};

type Visitor = { page: Page; close: () => Promise<void> };

/** A visitor in a browser of her own, signed in to nothing. */
async function visitor(browser: Browser): Promise<Visitor> {
    const context = await browser.newContext({
        storageState: { cookies: [], origins: [] },
    });
    const page = await context.newPage();

    return { page, close: () => context.close() };
}

async function addToCart(page: Page, path: string, button: string) {
    await open(page, path);

    // A print's button is in the panel that "Buy a print" opens.
    if (button.startsWith('Add print')) {
        await page.getByRole('button', { name: 'Buy a print' }).click();
    }

    await page.getByRole('button', { name: button }).click();
    await expect(
        page.locator('[data-test="cart-answer"] [role="status"]'),
    ).toContainText('in your cart');
}

/** "Check out" in the cart, as far as the test payment page. */
async function toThePaymentPage(page: Page): Promise<void> {
    await open(page, '/cart');
    await pictures(page);
    await page.getByRole('button', { name: 'Check out' }).click();
    await page.waitForURL(/\/fake-gateway\/pay\//);
    await settle(page);
}

/** Types the made-up buyer into the test payment page. */
async function fillBuyer(page: Page, buyer: MadeUpBuyer): Promise<void> {
    await page.getByLabel('Name', { exact: true }).fill(buyer.name);
    await page.getByLabel('Email address', { exact: true }).fill(buyer.email);
    await page.getByLabel('Address', { exact: true }).fill(buyer.line1);
    await page
        .getByLabel('Address, second line (optional)', { exact: true })
        .fill(buyer.line2);
    await page.getByLabel('City', { exact: true }).fill(buyer.city);
    await page.getByLabel('State', { exact: true }).fill(buyer.state);
    await page.getByLabel('ZIP code', { exact: true }).fill(buyer.postal_code);
}

/** Pays on the test payment page and waits for the order's own page to say so. */
async function pay(page: Page, buyer: MadeUpBuyer): Promise<string> {
    await fillBuyer(page, buyer);
    await page
        .getByRole('button', { name: /^Pay \$[\d.,]+ \(test\)$/ })
        .click();
    await page.waitForURL(/\/order\/[A-Za-z0-9]{64}$/);
    await expect(
        page.getByRole('heading', {
            level: 1,
            name: 'Thank you. Your order is paid.',
        }),
    ).toBeVisible({ timeout: 30_000 });
    await settle(page);
    await whole(page);

    return orderNumber(page);
}

async function orderNumber(page: Page): Promise<string> {
    const number = /Order (\d{4}-\d{4})/.exec(
        await page.locator('main').innerText(),
    )?.[1];

    expect(number, 'the page names its order').toBeTruthy();

    return number as string;
}

/** The studio's page for the order of that number. */
async function openOrder(page: Page, number: string): Promise<void> {
    await page.goto(`/studio/orders?search=${number}`);
    await settle(page);
    await page
        .getByRole('list', { name: 'Orders' })
        .getByRole('listitem')
        .filter({ hasText: `Order ${number}` })
        .getByRole('link')
        .first()
        .click();
    await page.waitForURL(/\/studio\/orders\/\d+$/);
    await settle(page);
}

/** The studio's page for the request of the person named. */
async function openRequest(page: Page, name: string): Promise<void> {
    await page.goto('/studio/requests?show=all');
    await settle(page);
    await page
        .getByRole('list', { name: 'Requests' })
        .getByRole('listitem')
        .filter({ hasText: name })
        .getByRole('link')
        .first()
        .click();
    await page.waitForURL(/\/studio\/requests\/\d+$/);
    await settle(page);
}

const thanks = (page: Page) =>
    page.getByRole('heading', {
        name: 'Thank you. Your request has been sent.',
    });

/**
 * Presses "Send request" until the request is taken: a form sent within a
 * few seconds of its page being made is asked to be sent again, and a
 * test types faster than a person (as in shop-requests.spec.ts).
 */
async function sendRequest(page: Page): Promise<void> {
    const send = page.getByRole('button', { name: 'Send request' });

    await expect(async () => {
        if (await thanks(page).isVisible()) {
            return;
        }

        await expect(send).toBeEnabled();
        const answered = page.waitForResponse(
            (response) => response.request().method() === 'POST',
        );
        await send.click();
        await answered;
        await expect(thanks(page).or(send)).toBeVisible();
        await expect(thanks(page)).toBeVisible({ timeout: 250 });
    }).toPass({ timeout: 30_000 });
}

async function fillWho(
    page: Page,
    who: { name: string; email: string },
): Promise<void> {
    await page.getByLabel('Your name').fill(who.name);
    await page.getByLabel('Your email address').fill(who.email);
    await page
        .getByLabel(
            'I understand that Cornelia sends within the United States only.',
        )
        .check();
}

/** The commission form filled in, not yet sent. */
async function fillCommission(
    page: Page,
    who: { name: string; email: string },
    kind: string,
    subject: string,
    message: string,
): Promise<void> {
    await open(page, '/commissions');
    await page.getByLabel(kind).check();
    await page.getByLabel(/^What should it show/).fill(subject);
    await page.getByLabel(/^About how big/).selectOption('small');
    await page.getByLabel(/^Your budget/).selectOption('100-250');
    await page.getByLabel('Tell Cornelia about it').fill(message);
    await fillWho(page, who);
}

/** Presses the button of a confirmation and waits for the server's answer. */
async function confirm(page: Page, label: string): Promise<void> {
    const answered = page.waitForResponse(
        (response) => response.request().method() === 'POST',
        { timeout: 60_000 },
    );
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: label })
        .click();
    expect((await answered).status()).toBeLessThan(400);
    await settle(page);
}

type QuoteWords = {
    title: string;
    description: string;
    price: string;
    shipping: string;
    leadTime: string;
    conditions: string;
};

async function fillQuote(page: Page, quote: QuoteWords): Promise<void> {
    const form = page.locator('[data-test="quote-form"]');
    await form.getByRole('textbox', { name: /^Title/ }).fill(quote.title);
    await form
        .getByRole('textbox', { name: /^What you will make/ })
        .fill(quote.description);
    await form
        .getByRole('textbox', { name: /^Price, in dollars/ })
        .fill(quote.price);
    await form
        .getByRole('textbox', { name: /^Shipping, in dollars/ })
        .fill(quote.shipping);
    await form
        .getByRole('textbox', { name: /^How long it takes/ })
        .fill(quote.leadTime);
    await form
        .getByRole('textbox', {
            name: /^Anything else the person who asked should know/,
        })
        .fill(quote.conditions);
}

async function sendQuote(page: Page): Promise<void> {
    await page
        .locator('[data-test="quote-form"]')
        .getByRole('button', { name: 'Send the quote…' })
        .click();
    await confirm(page, 'Send the quote');
    await expect(page.locator('[data-test="request-answer"]')).toContainText(
        'The quote has been sent to',
        { timeout: 20_000 },
    );
}

/**
 * Opens a page known only by its address. Not with page.goto, whose
 * address the report would name (as in shop-requests.spec.ts).
 */
async function openSecret(page: Page, path: string): Promise<void> {
    await page.goto('/cart');
    await settle(page);
    await page.evaluate((target) => {
        setTimeout(() => window.location.assign(target), 0);
    }, path);
    await expect
        .poll(() => new URL(page.url()).pathname.length, { timeout: 30_000 })
        .toBeGreaterThan(60);
    await page.waitForLoadState('load');
    await settle(page);
    await whole(page);
}

/** Three pages of made-up words for the shop's settings to point at. */
async function policyPages(request: APIRequestContext): Promise<void> {
    for (const title of ['Shipping', 'Returns', 'Privacy']) {
        const response = await request.post('/e2e/fixtures/pages', {
            data: {
                title,
                status: 'published',
                body: '<p>A sample page, made up for the guide.</p>',
            },
        });

        expect(response.ok()).toBe(true);
    }
}

test.describe('the shop', () => {
    test.use({ storageState: signedInAs('administrator') });

    test.beforeAll(async ({ request }) => {
        await openShop(request);
    });

    test.afterAll(async ({ request }) => {
        await closeShop(request);
    });

    test('shop settings', async ({ page, request }, testInfo) => {
        test.skip(onPhone(testInfo.project.name), 'laptop only');
        await policyPages(request);

        await page.goto('/studio/site-settings');
        const shop = page.locator('[data-test="shop-settings"]');
        await expect(shop).toBeVisible();

        // Where the studio is told of a new order: an address that does
        // not exist, so that an order's history reads as it will for her.
        await page
            .getByLabel(/^Your email address for messages/)
            .fill('studio@example.com');

        for (const title of ['Shipping', 'Returns', 'Privacy']) {
            await shop
                .getByLabel(new RegExp(`^${title} page`))
                .selectOption({ label: title });
        }

        await page
            .getByRole('button', { name: 'Save changes', exact: true })
            .click();
        await expect(
            page.locator('[data-slot="save-state"]').first(),
        ).toHaveAttribute('data-status', 'saved', { timeout: 20_000 });
        await expect(shop.locator('[data-test="shop-checks"]')).toHaveCount(0);

        const commissions = shop.locator('fieldset').filter({
            has: page.getByText('Take commission requests', { exact: true }),
        });
        await shot(page, 'shop-commissions', { of: commissions, bar: false });

        // The rest of the section, without the part pictured above.
        await commissions.evaluate((part) => {
            (part as HTMLElement).style.display = 'none';
        });
        await shot(page, 'shop-settings', { of: shop, bar: false });
    });

    test('selling, orders and what a buyer sees', async ({
        page,
        browser,
        request,
    }, testInfo) => {
        test.skip(onPhone(testInfo.project.name), 'laptop only');
        test.setTimeout(420_000);

        const heron = await makePiece(request, 'Sample heron stone', 12000);
        const fox = await makePiece(request, 'Sample fox on slate', 9500, [
            { label: 'A4', price: 4500, stock: 10 },
        ]);
        const owl = await makePiece(request, 'Sample owl stone', 15000);
        const wren = await makePiece(request, 'Sample wren pebble', 8000);
        const otter = await makePiece(request, 'Sample otter stone', 11000);
        const hare = await makePiece(request, 'Sample hare stone', 13000);
        const print = (piece: ShopPiece) =>
            `Add print (the A4 print of ${piece.title}) to cart`;

        const grace = await visitor(browser);
        const sam = await visitor(browser);
        const lee = await visitor(browser);
        const waiting = await visitor(browser);
        const odd = await visitor(browser);

        try {
            // Grace buys an original and a print of another piece.
            await addToCart(
                grace.page,
                `/artwork/${heron.slug}`,
                `Add ${heron.title} to cart`,
            );
            await addToCart(grace.page, `/artwork/${fox.slug}`, print(fox));
            await open(grace.page, '/cart');
            await shot(grace.page, 'shop-cart', { top: true, jpeg: true });
            await toThePaymentPage(grace.page);
            const graceOrder = await pay(grace.page, BUYERS.grace);
            await shot(grace.page, 'shop-buyer-order', {
                top: true,
                jpeg: true,
            });

            // Sam's order will be sent; Lee's will not.
            await addToCart(
                sam.page,
                `/artwork/${owl.slug}`,
                `Add ${owl.title} to cart`,
            );
            await toThePaymentPage(sam.page);
            const samOrder = await pay(sam.page, BUYERS.sam);

            await addToCart(
                lee.page,
                `/artwork/${wren.slug}`,
                `Add ${wren.title} to cart`,
            );
            await toThePaymentPage(lee.page);
            const leeOrder = await pay(lee.page, BUYERS.lee);

            // Someone is at the payment page and has not paid.
            await addToCart(
                waiting.page,
                `/artwork/${otter.slug}`,
                `Add ${otter.title} to cart`,
            );
            await addToCart(waiting.page, `/artwork/${fox.slug}`, print(fox));
            await toThePaymentPage(waiting.page);

            // A payment that does not match its order.
            await addToCart(
                odd.page,
                `/artwork/${hare.slug}`,
                `Add ${hare.title} to cart`,
            );
            await toThePaymentPage(odd.page);
            await odd.page
                .getByRole('button', { name: 'Pay a wrong amount' })
                .click();
            await odd.page.waitForURL(/\/order\/[A-Za-z0-9]{64}$/);
            await settle(odd.page);
            const oddOrder = await orderNumber(odd.page);

            // In the studio. Sam's parcel has gone.
            await openOrder(page, samOrder);
            const sending = page.getByRole('region', { name: 'Mark as sent' });
            await sending.getByLabel(/^Carrier/).fill('USPS');
            await sending
                .getByLabel(/^Tracking number/)
                .fill('9400 1000 0000 22');
            await sending.getByRole('button', { name: 'Mark as sent' }).click();
            await expect(
                page.locator('[data-test="order-answer"]'),
            ).toContainText('Marked as sent.');

            // Lee's piece will not be sent after all.
            await openOrder(page, leeOrder);
            await page
                .getByRole('button', { name: 'This will not be sent…' })
                .click();
            const declining = page.getByRole('alertdialog');
            await expect(declining).toBeVisible();
            await shot(page, 'order-will-not-be-sent', { of: declining });
            const declined = page.waitForResponse(
                (response) => response.request().method() === 'POST',
            );
            await declining
                .getByRole('button', { name: 'It will not be sent' })
                .click();
            await declined;
            await expect(
                page.locator('[data-slot="order-status"]').first(),
            ).toHaveText('To refund');
            await shot(page, 'order-to-refund', { top: true });

            // The list, with one of each.
            await page.goto('/studio/orders');
            await settle(page);
            await expect(
                page.locator('[data-test="orders-to-do"]'),
            ).toContainText('3 orders need something from you.');
            await shot(page, 'orders-list', { of: page.locator('main') });

            // Grace's order, to send.
            await openOrder(page, graceOrder);
            await expect(
                page.locator('[data-slot="order-status"]').first(),
            ).toHaveText('To send');
            await shot(page, 'order-to-send', { top: true });
            await shot(page, 'order-buyer', {
                of: page.getByRole('region', { name: 'The buyer' }),
            });

            // The print goes later: one parcel now, with the stone in it.
            const parcel = page.getByRole('region', { name: 'Mark as sent' });
            await parcel.getByLabel(/Sample fox on slate/).uncheck();
            await parcel.getByLabel(/^Carrier/).fill('USPS');
            await parcel
                .getByLabel(/^Tracking number/)
                .fill('9400 1000 0000 37');
            await shot(page, 'order-mark-as-sent', { of: parcel });
            await parcel.getByRole('button', { name: 'Mark as sent' }).click();
            await expect(
                page.locator('[data-test="order-answer"]'),
            ).toContainText('Marked as sent.');
            await expect(
                page.locator('[data-test="order-parcel"]'),
            ).toHaveCount(1);
            await shot(page, 'order-part-sent', {
                of: page.getByRole('region', { name: 'What has been sent' }),
            });
            await shot(page, 'order-history', {
                of: page.getByRole('region', { name: 'What has happened' }),
            });

            // The order that needs a person.
            await openOrder(page, oddOrder);
            const attention = page.locator('[data-test="order-attention"]');
            await expect(attention).toBeVisible();
            await shot(page, 'order-attention', { of: attention });

            // The pieces themselves, under Selling.
            await page.goto(editUrl(fox.id));
            const selling = page.locator('#section-selling');
            await expect(
                selling.locator('[data-test="print-counted"]').first(),
            ).toContainText('1 sold, 1 being paid for, 8 left.');
            await shot(page, 'shop-piece-selling', { of: selling, bar: false });

            await page.goto(editUrl(otter.id));
            await expect(
                page.locator('[data-test="piece-in-shop"]'),
            ).toBeVisible();
            await shot(page, 'shop-piece-on-hold', {
                of: page.locator('#section-selling'),
                bar: false,
            });
        } finally {
            await Promise.all(
                [grace, sam, lee, waiting, odd].map((one) => one.close()),
            );
        }
    });

    test('made to order', async ({ page, browser, request }, testInfo) => {
        test.skip(onPhone(testInfo.project.name), 'laptop only');
        test.setTimeout(240_000);

        const animals = await makeSeries(
            request,
            'Sample felted farm animals',
            {
                price: 8500,
                lead_time: 'About three weeks',
                styles: [
                    { label: 'Pig' },
                    { label: 'Sheep', adds: 1000 },
                    { label: 'Chicken', adds: -500 },
                ],
                photos: [
                    { label: 'Pig', shows: ['Pig'] },
                    { label: 'Sheep', shows: ['Sheep'] },
                    { label: 'All three', shows: ['Pig', 'Sheep', 'Chicken'] },
                ],
            },
        );
        await makeSeries(request, 'Sample river scenes on stone', {
            price: 14000,
            direct: false,
            lead_time: 'About five weeks',
            styles: [{ label: 'Morning' }, { label: 'Evening' }],
            photos: [{ label: 'Morning', shows: ['Morning'] }],
        });

        await page.goto('/studio/made-to-order');
        await settle(page);
        await expect(
            page.getByRole('heading', { level: 1, name: 'Made to order' }),
        ).toBeVisible();
        await shot(page, 'series-list', { top: true });

        await page.goto(`/studio/made-to-order/${animals.id}/edit`);
        await expect(page.locator('#section-styles')).toBeVisible();
        await waitUntilPrepared(page, 3);
        // The fixture's sentence says it was made for a test: hers would not.
        await page
            .getByRole('textbox', { name: /^A sentence about it/ })
            .fill('Small felted animals, each made by hand when you order it.');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await waitForSaved(page);
        await shot(page, 'series-styles', {
            of: page.locator('#section-styles'),
            bar: false,
        });
        await shot(page, 'series-photo', {
            of: photoTiles(page).nth(2),
            bar: false,
        });
        await shot(page, 'series-buying', {
            of: page.locator('#section-buying'),
            bar: false,
        });

        // As a visitor sees it, with a style chosen.
        const guest = await visitor(browser);

        try {
            await open(
                guest.page,
                `/made-to-order/${animals.slug}?style=sheep`,
            );
            await shot(guest.page, 'series-on-site', { top: true, jpeg: true });
        } finally {
            await guest.close();
        }
    });

    test('requests and quotes', async ({
        page,
        browser,
        request,
    }, testInfo) => {
        test.skip(onPhone(testInfo.project.name), 'laptop only');
        test.setTimeout(300_000);

        const scenes = await makeSeries(
            request,
            'Sample garden birds on slate',
            {
                price: 12000,
                direct: false,
                lead_time: 'About four weeks',
                styles: [{ label: 'Robin' }, { label: 'Wren' }],
                photos: [{ label: 'Robin', shows: ['Robin'] }],
            },
        );

        const robin = await visitor(browser);
        const pat = await visitor(browser);
        const jo = await visitor(browser);

        try {
            // Robin asks for a commission: the form as a visitor fills it in.
            await fillCommission(
                robin.page,
                REQUESTERS.robin,
                'A painted stone',
                'Our old cat, asleep',
                'A stone for the mantelpiece, of our grey cat curled up asleep. I can send a photograph.',
            );
            await shot(robin.page, 'commission-form', {
                of: robin.page.locator(
                    'section[aria-labelledby="commission-form-title"]',
                ),
                jpeg: true,
            });
            await sendRequest(robin.page);

            // Jo asks too, and stays new.
            await fillCommission(
                jo.page,
                REQUESTERS.jo,
                'A painting or drawing',
                'A lighthouse',
                'A small painting of a lighthouse for my father’s birthday.',
            );
            await sendRequest(jo.page);

            // Pat asks for a piece from a series that is agreed first.
            await open(
                pat.page,
                `/made-to-order/${scenes.slug}/request?style=wren`,
            );
            await pat.page.getByLabel('How many').fill('2');
            await pat.page
                .getByRole('textbox', { name: /\(optional\)$/ })
                .fill('One for each grandchild, please.');
            await fillWho(pat.page, REQUESTERS.pat);
            await sendRequest(pat.page);

            // In the studio: Pat is sent a quote and waits to pay.
            await openRequest(page, REQUESTERS.pat.name);
            await fillQuote(page, {
                title: 'Two wrens on slate',
                description:
                    'Two wrens on slate, each about 10 x 15 cm, made by hand to order.',
                price: '240',
                shipping: '15',
                leadTime: 'Ready to send in about four weeks',
                conditions: '',
            });
            await sendQuote(page);

            // Robin's request, as it arrives.
            await openRequest(page, REQUESTERS.robin.name);
            await expect(
                page.locator('[data-slot="request-status"]').first(),
            ).toHaveText('New');
            await shot(page, 'request-new', { top: true });

            // A quote being written, then saved without sending.
            await fillQuote(page, {
                title: 'Grey cat asleep, on a river stone',
                description:
                    'A river stone about the size of a hand, painted with your grey cat curled up asleep, from the photograph you sent. Sealed, and signed on the back.',
                price: '180',
                shipping: '15',
                leadTime: 'Ready to send in about four weeks',
                conditions:
                    'I will send you a photograph before I seal it, so that you can tell me if anything should change.',
            });
            const form = page.locator('[data-test="quote-form"]');
            await shot(page, 'request-quote-form', { of: form, bar: false });
            await form
                .getByRole('button', { name: 'Save without sending' })
                .click();
            await expect(
                page.locator('[data-test="request-answer"]'),
            ).toContainText('The quote is saved.');

            // The list: one new, one written and not sent, one waiting.
            await page.goto('/studio/requests');
            await settle(page);
            await expect(
                page
                    .getByRole('list', { name: 'Requests' })
                    .getByRole('listitem'),
            ).toHaveCount(3);
            await shot(page, 'requests-list', { of: page.locator('main') });

            // Sent: what the studio shows, and what the buyer sees.
            await openRequest(page, REQUESTERS.robin.name);
            await sendQuote(page);
            const sent = page.locator('[data-test="sent-quote"]');
            await expect(sent).toBeVisible();
            await shot(page, 'request-quote-sent', { of: sent });

            const email = await latestEmailTo(
                REQUESTERS.robin.email,
                /^Your quote from/,
            );
            await openSecret(robin.page, linkIn(email, '/quote/'));
            await expect(
                robin.page.getByRole('heading', {
                    level: 1,
                    name: 'Your quote from Cornelia',
                }),
            ).toBeVisible();
            await shot(robin.page, 'quote-as-the-buyer-sees-it', {
                of: robin.page.locator('main article').first(),
                jpeg: true,
            });

            // Declining Jo's, kindly.
            await openRequest(page, REQUESTERS.jo.name);
            const ending = page.getByRole('region', {
                name: 'Decline or close',
            });
            await ending
                .getByRole('textbox', {
                    name: /^A message to the person who asked/,
                })
                .fill(
                    'Thank you for thinking of me. I am sorry: I do not paint buildings, and I would not do your lighthouse justice.',
                );
            await shot(page, 'request-decline', { of: ending });
        } finally {
            await Promise.all([robin, pat, jo].map((one) => one.close()));
        }
    });
});
