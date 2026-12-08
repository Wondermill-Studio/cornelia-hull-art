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

export async function loadSamples(
    request: APIRequestContext,
): Promise<SamplePiece[]> {
    const response = await request.post('/e2e/fixtures/demo-artwork', {
        data: { count: sampleCount },
        timeout: 300_000,
    });

    if (!response.ok()) {
        throw new Error(
            `The samples could not be made: ${response.status()} ${await response.text()}`,
        );
    }

    return ((await response.json()) as { pieces: SamplePiece[] }).pieces;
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
