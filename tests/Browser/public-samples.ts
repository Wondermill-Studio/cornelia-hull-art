import type { APIRequestContext } from '@playwright/test';

/**
 * The sample pieces of `php artisan demo:artwork`, as the browser-testing
 * instance stored them (e2e fixture route). public.setup.ts makes them once
 * per run; asking again only reads them back.
 */
export type SamplePhoto = {
    label: string | null;
    state: 'live' | 'staged';
    removed: boolean;
    largest: { width: number; height: number } | null;
};

export type SamplePiece = {
    title: string;
    slug: string | null;
    status: 'draft' | 'published' | 'archived';
    trashed: boolean;
    featured: boolean;
    photos: SamplePhoto[];
};

/**
 * Enough samples that the gallery has three pages of pieces: the 24 made
 * by hand and simple ones after them.
 */
export const sampleCount = 60;

/**
 * How many samples one request makes. PHP's built-in server hands a
 * connection to one of its four workers when the connection is opened, and
 * a worker answers one request at a time. Making all the samples in one
 * request kept a worker for 80 to 110 seconds; a browser that had opened a
 * connection to that worker beforehand and not yet used it waited as long,
 * and now and then a test running beside this spent its 30 seconds on one
 * page load. A few at a time keeps a worker for a few seconds.
 */
const samplesPerRequest = 4;

/**
 * Makes the samples, a few with each request, and lists every sample as
 * stored. Asking again for samples that exist only checks them.
 */
export async function loadSamples(
    request: APIRequestContext,
): Promise<SamplePiece[]> {
    for (let count = samplesPerRequest; ; count += samplesPerRequest) {
        const response = await request.post('/e2e/fixtures/demo-artwork', {
            data: { count: Math.min(count, sampleCount) },
            timeout: 300_000,
        });

        if (!response.ok()) {
            throw new Error(
                `The samples could not be made: ${response.status()} ${await response.text()}`,
            );
        }

        if (count >= sampleCount) {
            return ((await response.json()) as { pieces: SamplePiece[] })
                .pieces;
        }
    }
}

export function sample(pieces: SamplePiece[], title: string): SamplePiece {
    const piece = pieces.find((candidate) => candidate.title === title);

    if (!piece) {
        throw new Error(`No sample called ${title}`);
    }

    return piece;
}

/** Whether a piece of the samples is on the site. */
export function isPublic(piece: SamplePiece): boolean {
    return (
        piece.status === 'published' &&
        !piece.trashed &&
        piece.photos.some((photo) => photo.state === 'live' && !photo.removed)
    );
}
