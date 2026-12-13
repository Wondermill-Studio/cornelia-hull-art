import type { APIRequestContext, Locator, Page } from '@playwright/test';
import { expect } from '@playwright/test';

/**
 * Helpers for the artwork browser tests (artwork.spec.ts): pieces made and
 * read through the browser-testing instance's fixture routes
 * (App\Testing\BrowserFixturesController), and photographs made on the spot.
 *
 * No real artwork or photograph is used: every image is drawn here, a few
 * hundred pixels of coloured shapes, different for each seed so that the
 * studio never takes two for the same photo.
 */

export type StoredPhoto = {
    id: number;
    state: 'live' | 'staged';
    position: number;
    /** Her working word for it; never on the public site. */
    label: string | null;
    /** What visitors are shown beside it, if she wrote anything. */
    caption: string | null;
    /** The side of the piece she chose it as, for "Turn it over". */
    face: 'front' | 'reverse' | null;
    alt_text: string | null;
    sizes_state: string;
    removed: boolean;
    /** Where its small size is, or would be, on the public site. */
    public_thumbnail: string;
};

export type StoredThumbnail = {
    photo_id: number;
    crop: { x: number; y: number; width: number; height: number };
    preset: string;
    mask: { type: string } | null;
    hides_source: boolean;
    render_state: string;
    /** Its files are of the definition as it stands. */
    current: boolean;
    sizes: Record<string, { width: number; height: number }>;
    public_token: string;
    /** Where its large size is, or would be, on the public site. */
    public_large: string;
};

export type StoredPiece = {
    id: number;
    title: string;
    summary: string | null;
    /** 1 when the sentence is kept for the home page alone. */
    summary_featured_only: number | boolean;
    slug: string | null;
    status: string;
    category_id: number | null;
    price_cents: number | null;
    availability: string;
    lock_version: number;
    deleted_at: string | null;
    photos: StoredPhoto[];
    /** Its authored thumbnail, if it has one. */
    thumbnail: StoredThumbnail | null;
    prints: {
        id: number;
        label: string;
        price_cents: number;
        stock: number | null;
        sort_order: number;
    }[];
    [column: string]: unknown;
};

export type ImageFile = { name: string; mimeType: string; buffer: Buffer };

export async function createPiece(
    request: APIRequestContext,
    data: {
        title: string;
        status?: 'draft' | 'published';
        featured?: boolean;
    },
): Promise<StoredPiece> {
    const response = await request.post('/e2e/fixtures/artwork', { data });
    expect(response.status()).toBe(201);

    return (await response.json()) as StoredPiece;
}

export async function storedPiece(
    request: APIRequestContext,
    id: number,
): Promise<StoredPiece> {
    const response = await request.get(`/e2e/fixtures/artwork/${id}`);
    expect(response.ok()).toBe(true);

    return (await response.json()) as StoredPiece;
}

/** The photographs that are part of the piece, in order. */
export function photosInOrder(piece: StoredPiece): StoredPhoto[] {
    return piece.photos
        .filter((photo) => !photo.removed)
        .sort((a, b) => a.position - b.position || a.id - b.id);
}

/**
 * A small PNG or JPEG, drawn by the browser's canvas in the page: a
 * coloured field with a circle, its colours from the seed.
 */
export async function drawnImage(
    page: Page,
    {
        seed,
        type = 'image/png',
        width = 320,
        height = 240,
    }: {
        seed: number;
        type?: 'image/png' | 'image/jpeg';
        width?: number;
        height?: number;
    },
): Promise<ImageFile> {
    const base64 = await page.evaluate(
        async ({ seed, type, width, height }) => {
            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const context = canvas.getContext('2d');

            if (!context) {
                throw new Error('No 2d canvas');
            }

            const hue = (seed * 67) % 360;
            context.fillStyle = `hsl(${hue} 60% 70%)`;
            context.fillRect(0, 0, width, height);
            context.fillStyle = `hsl(${(hue + 150) % 360} 50% 35%)`;
            context.beginPath();
            context.arc(
                width * (0.3 + (seed % 5) / 10),
                height / 2,
                Math.min(width, height) / 3,
                0,
                Math.PI * 2,
            );
            context.fill();
            context.fillStyle = 'black';
            context.font = '24px sans-serif';
            context.fillText(`Test image ${seed}`, 12, 32);

            const blob = await new Promise<Blob | null>((resolve) =>
                canvas.toBlob(resolve, type, 0.9),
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
        { seed, type, width, height },
    );

    return {
        name: `test-image-${seed}.${type === 'image/png' ? 'png' : 'jpg'}`,
        mimeType: type,
        buffer: Buffer.from(base64, 'base64'),
    };
}

/**
 * The start of a HEIC file: enough for the studio to recognise one (its
 * `ftyp` box names the `heic` brand), and nothing more.
 */
export function heicFile(): ImageFile {
    const box = Buffer.alloc(24);
    box.writeUInt32BE(24, 0);
    box.write('ftyp', 4, 'latin1');
    box.write('heic', 8, 'latin1');
    box.writeUInt32BE(0, 12);
    box.write('mif1', 16, 'latin1');
    box.write('heic', 20, 'latin1');

    return {
        name: 'IMG_0001.HEIC',
        mimeType: 'image/heic',
        buffer: Buffer.concat([box, Buffer.alloc(2000, 7)]),
    };
}

export function editUrl(id: number): string {
    return `/studio/artwork/${id}/edit`;
}

export function chooser(page: Page): Locator {
    return page.locator('input[data-slot="photo-chooser"]');
}

export function photoTiles(page: Page): Locator {
    return page.locator('[data-slot="photo-tile"]');
}

export function saveState(page: Page): Locator {
    return page.locator('[data-slot="save-state"]');
}

/** Waits until every photo shown has its sizes (the queue worker made them). */
export async function waitUntilPrepared(
    page: Page,
    count: number,
): Promise<void> {
    await expect(photoTiles(page)).toHaveCount(count, { timeout: 30_000 });
    await expect(page.locator('[data-slot="photo-preparing"]')).toHaveCount(0, {
        timeout: 60_000,
    });
    await expect(page.locator('[data-slot="upload-tile"]')).toHaveCount(0);
}

/** Describes each photo shown, in order. */
export async function describePhotos(
    page: Page,
    texts: string[],
): Promise<void> {
    const fields = page.getByRole('textbox', { name: 'What the photo shows' });
    await expect(fields).toHaveCount(texts.length);

    for (const [index, text] of texts.entries()) {
        await fields.nth(index).fill(text);
    }
}

/** The order of the photo tiles on screen, as photograph numbers. */
export async function tileOrder(page: Page): Promise<number[]> {
    return (await photoTiles(page).evaluateAll((tiles) =>
        tiles.map((tile) => Number(tile.getAttribute('data-photo-id'))),
    )) as number[];
}

export function idFromUrl(url: string): number {
    const match = /\/studio\/artwork\/(\d+)\//.exec(url);
    expect(match, `no piece in ${url}`).not.toBeNull();

    return Number(match?.[1]);
}

/**
 * Holds every photo upload (the file itself, POST /uploads/photos) until
 * release() is called, as a slow connection would. held() says how many
 * are waiting.
 */
export async function holdUploads(
    page: Page,
): Promise<{ release: () => void; held: () => number }> {
    let release = () => {};
    const released = new Promise<void>((resolve) => {
        release = resolve;
    });
    let held = 0;

    await page.route(/\/uploads\/photos(\?|$)/, async (route) => {
        if (route.request().method() !== 'POST') {
            await route.continue();

            return;
        }

        held++;
        await released;
        await route.continue();
    });

    return { release: () => release(), held: () => held };
}

/**
 * Drags the photo at `from` onto the photo at `to` with the mouse, as she
 * would: taken by its picture; where the other photo is out of the window,
 * held at the window's edge until the page has scrolled it into reach (the
 * browser scrolls while something is dragged there), then dropped on it.
 *
 * Not locator.dragTo(): that scrolls the target into view by itself, which
 * no person can do with a photo in hand, and the tiles are taller than half
 * a laptop's window.
 */
export async function dragPhoto(
    page: Page,
    from: number,
    to: number,
): Promise<void> {
    // Only Playwright's Chromium scrolls the page while something is held
    // at the window's edge; its Firefox and WebKit do not, though the real
    // browsers are believed to (not checked in a real Firefox or Safari).
    // There the window is made tall enough for every photo to be within
    // reach: taking, dropping and the new order are tested in those
    // engines; scrolling with a photo in hand is not.
    if (page.context().browser()?.browserType().name() !== 'chromium') {
        const size = page.viewportSize();
        const needed = await page.evaluate(
            () => document.documentElement.scrollHeight,
        );

        if (size && size.height < needed) {
            await page.setViewportSize({ width: size.width, height: needed });
        }
    }

    const viewport = page.viewportSize();

    if (!viewport) {
        throw new Error('No viewport');
    }

    // Clear of the bars that stay in view at the top and the bottom.
    const band = { top: 120, bottom: viewport.height - 140 };
    const picture = photoTiles(page)
        .nth(from)
        .locator('[data-slot="photo-picture"]');
    await picture.evaluate((element) =>
        element.scrollIntoView({ block: 'center' }),
    );
    const start = await picture.boundingBox();

    if (!start) {
        throw new Error(`Photo ${from + 1} has no picture to take hold of`);
    }

    const x = start.x + start.width / 2;
    await page.mouse.move(x, start.y + start.height / 2);
    await page.mouse.down();
    await page.mouse.move(x, start.y + start.height / 2 + 12, { steps: 4 });

    const target = photoTiles(page).nth(to);
    let nudge = 0;

    /** A point of the target tile inside the band, if there is one yet. */
    const reach = async (): Promise<number | null> => {
        const box = await target.boundingBox();

        if (!box) {
            return null;
        }

        const top = Math.max(box.y + 24, band.top);
        const bottom = Math.min(box.y + box.height - 24, band.bottom);

        if (top <= bottom) {
            return (top + bottom) / 2;
        }

        // Out of reach: hold the photo at the edge it lies beyond. Below
        // is wherever the part of the tile that can be dropped on starts
        // under the band, so also a tile whose top edge alone has come
        // into it; holding the photo at the top for that one sent the page
        // back up, away from the tile.
        nudge = (nudge + 1) % 2;
        await page.mouse.move(
            x + nudge,
            box.y + 24 > band.bottom ? viewport.height - 4 - nudge : 3 + nudge,
        );

        return null;
    };

    /** Holds the photo at the edge until the target is within reach. */
    const within = async (): Promise<number> => {
        let y: number | null = null;
        await expect
            .poll(async () => (y = await reach()), {
                message: `photo ${to + 1} came within reach while dragging`,
                intervals: [25],
                timeout: 20_000,
            })
            .not.toBeNull();

        return y ?? band.top;
    };

    await within();

    // The page may still be moving for a moment: follow the tile, wherever
    // it is by then (never where it was), then drop.
    for (let step = 0; step < 3; step++) {
        await page.mouse.move(x, await within(), { steps: 3 });
    }

    await expect(target).toHaveClass(/ring-ring/);
    await page.mouse.up();
}
