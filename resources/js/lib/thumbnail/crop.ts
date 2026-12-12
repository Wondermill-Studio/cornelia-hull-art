/*
 * The geometry of a thumbnail's crop, with no drawing in it.
 *
 * A crop is a rectangle in fractions (0 to 1) of the photograph the right
 * way up, origin top left: the form the server stores
 * (App\Photos\Thumbnails\ThumbnailCrop). Every pane of the editor draws
 * from it and changes it through these functions, so the panes cannot
 * disagree, and it is right at any size on screen: a pointer's movement is
 * divided by the pane's size at that moment before it gets here.
 *
 * Proportions are of pixels, so they need the photograph's own size: a
 * square on a 3:2 photograph is two thirds as wide, in fractions, as it is
 * tall.
 */

export type Crop = { x: number; y: number; width: number; height: number };

export type Size = { width: number; height: number };

export type Preset = 'square' | 'landscape' | 'portrait' | 'original' | 'free';

/** A corner or an edge of the crop box, by compass point. */
export type Handle = 'n' | 's' | 'e' | 'w' | 'ne' | 'nw' | 'se' | 'sw';

export const handles: Handle[] = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'];

/** The smallest side, as a fraction (ThumbnailCrop::MIN). */
export const MIN = 0.02;

const PLACES = 1_000_000;

export const presets: { value: Preset; label: string }[] = [
    { value: 'square', label: 'Square' },
    { value: 'landscape', label: 'Wide' },
    { value: 'portrait', label: 'Tall' },
    { value: 'original', label: 'Same as photo' },
    { value: 'free', label: 'Free' },
];

/** Width over height, in pixels, that a preset keeps; null when it keeps none. */
export function presetRatio(preset: Preset, image: Size): number | null {
    switch (preset) {
        case 'square':
            return 1;
        case 'landscape':
            return 4 / 3;
        case 'portrait':
            return 3 / 4;
        case 'original':
            return image.width / image.height;
        default:
            return null;
    }
}

/** Width over height of the crop, in pixels. */
export function cropRatio(crop: Crop, image: Size): number {
    return (crop.width * image.width) / (crop.height * image.height);
}

const clamp = (value: number, low: number, high: number) =>
    Math.min(Math.max(value, low), Math.max(low, high));

const rounded = (value: number) => Math.round(value * PLACES) / PLACES;

/** Inside the photograph, no smaller than MIN, to six places. */
export function fit(crop: Crop): Crop {
    const width = clamp(crop.width, MIN, 1);
    const height = clamp(crop.height, MIN, 1);

    return {
        x: rounded(clamp(crop.x, 0, 1 - width)),
        y: rounded(clamp(crop.y, 0, 1 - height)),
        width: rounded(width),
        height: rounded(height),
    };
}

export function sameCrop(a: Crop, b: Crop): boolean {
    return (
        a.x === b.x &&
        a.y === b.y &&
        a.width === b.width &&
        a.height === b.height
    );
}

/** Moved by a fraction of the photograph each way; stops at its edges. */
export function move(crop: Crop, dx: number, dy: number): Crop {
    return fit({ ...crop, x: crop.x + dx, y: crop.y + dy });
}

/**
 * The largest rectangle of the given proportions that has the centre given
 * and no more than the size given, inside the photograph.
 */
function around(
    centreX: number,
    centreY: number,
    width: number,
    ratio: number,
    image: Size,
): Crop {
    // Width over height in fractions.
    const fraction = (ratio * image.height) / image.width;
    let w = clamp(width, Math.max(MIN, MIN * fraction), 1);
    let h = w / fraction;

    if (h > 1) {
        h = 1;
        w = fraction;
    }

    if (w > 1) {
        w = 1;
        h = 1 / fraction;
    }

    return fit({ x: centreX - w / 2, y: centreY - h / 2, width: w, height: h });
}

/** The largest crop of a preset's proportions, in the middle of the photograph. */
export function largest(preset: Preset, image: Size): Crop {
    const ratio = presetRatio(preset, image);

    if (ratio === null) {
        return { x: 0, y: 0, width: 1, height: 1 };
    }

    return around(0.5, 0.5, 1, ratio, image);
}

/**
 * The crop given a preset's proportions: it keeps its centre and its
 * width where the photograph has room. "Free" changes nothing.
 */
export function withPreset(crop: Crop, preset: Preset, image: Size): Crop {
    const ratio = presetRatio(preset, image);

    if (ratio === null) {
        return fit(crop);
    }

    return around(
        crop.x + crop.width / 2,
        crop.y + crop.height / 2,
        crop.width,
        ratio,
        image,
    );
}

/**
 * The crop after one of its handles moved by a fraction of the photograph
 * each way. With `ratio` (width over height in pixels) the proportions are
 * kept: a corner keeps the opposite corner where it is; an edge keeps the
 * opposite edge and the middle of the other two. Without it each edge
 * moves on its own. It never leaves the photograph or turns inside out.
 */
export function resize(
    crop: Crop,
    handle: Handle,
    dx: number,
    dy: number,
    image: Size,
    ratio: number | null,
): Crop {
    const west = handle.includes('w');
    const east = handle.includes('e');
    const north = handle.includes('n');
    const south = handle.includes('s');
    let left = crop.x;
    let top = crop.y;
    let right = crop.x + crop.width;
    let bottom = crop.y + crop.height;

    if (ratio === null) {
        if (west) {
            left = clamp(left + dx, 0, right - MIN);
        }

        if (east) {
            right = clamp(right + dx, left + MIN, 1);
        }

        if (north) {
            top = clamp(top + dy, 0, bottom - MIN);
        }

        if (south) {
            bottom = clamp(bottom + dy, top + MIN, 1);
        }

        return fit({
            x: left,
            y: top,
            width: right - left,
            height: bottom - top,
        });
    }

    const fraction = (ratio * image.height) / image.width;
    const least = Math.max(MIN, MIN * fraction);
    const wantedWidth = crop.width + (east ? dx : west ? -dx : 0);
    const wantedHeight = crop.height + (south ? dy : north ? -dy : 0);
    const corner = (west || east) && (north || south);
    let width: number;

    if (corner) {
        // The opposite corner stays; whichever way the pointer went
        // further leads, in or out.
        const anchorX = west ? right : left;
        const anchorY = north ? bottom : top;
        const roomX = west ? anchorX : 1 - anchorX;
        const roomY = north ? anchorY : 1 - anchorY;

        const byWidth = wantedWidth - crop.width;
        const byHeight = (wantedHeight - crop.height) * fraction;

        width = clamp(
            crop.width +
                (Math.abs(byWidth) >= Math.abs(byHeight) ? byWidth : byHeight),
            least,
            Math.min(roomX, roomY * fraction),
        );

        const height = width / fraction;

        return fit({
            x: west ? anchorX - width : anchorX,
            y: north ? anchorY - height : anchorY,
            width,
            height,
        });
    }

    if (west || east) {
        // The opposite edge stays; the height grows about its middle.
        const anchorX = west ? right : left;
        const middle = (top + bottom) / 2;
        const roomX = west ? anchorX : 1 - anchorX;
        const roomY = 2 * Math.min(middle, 1 - middle);

        width = clamp(wantedWidth, least, Math.min(roomX, roomY * fraction));

        const height = width / fraction;

        return fit({
            x: west ? anchorX - width : anchorX,
            y: middle - height / 2,
            width,
            height,
        });
    }

    const anchorY = north ? bottom : top;
    const middle = (left + right) / 2;
    const roomY = north ? anchorY : 1 - anchorY;
    const roomX = 2 * Math.min(middle, 1 - middle);

    width = clamp(
        wantedHeight * fraction,
        least,
        Math.min(roomX, roomY * fraction),
    );

    const height = width / fraction;

    return fit({
        x: middle - width / 2,
        y: north ? anchorY - height : anchorY,
        width,
        height,
    });
}

/** The crop in whole pixels of the photograph, as the server cuts it. */
export function toPixels(crop: Crop, image: Size): Crop {
    const width = clamp(Math.round(crop.width * image.width), 1, image.width);
    const height = clamp(
        Math.round(crop.height * image.height),
        1,
        image.height,
    );

    return {
        x: clamp(Math.round(crop.x * image.width), 0, image.width - width),
        y: clamp(Math.round(crop.y * image.height), 0, image.height - height),
        width,
        height,
    };
}

/**
 * The crop with one of its pixel numbers changed. With `ratio` a new
 * width brings its height with it and the other way round, from the same
 * top-left corner.
 */
export function withPixel(
    crop: Crop,
    field: keyof Crop,
    value: number,
    image: Size,
    ratio: number | null,
): Crop {
    if (field === 'x') {
        return fit({ ...crop, x: value / image.width });
    }

    if (field === 'y') {
        return fit({ ...crop, y: value / image.height });
    }

    const fraction =
        ratio === null ? null : (ratio * image.height) / image.width;
    const roomX = 1 - crop.x;
    const roomY = 1 - crop.y;

    if (fraction === null) {
        return field === 'width'
            ? fit({ ...crop, width: clamp(value / image.width, MIN, roomX) })
            : fit({ ...crop, height: clamp(value / image.height, MIN, roomY) });
    }

    const width = clamp(
        field === 'width'
            ? value / image.width
            : (value / image.height) * fraction,
        Math.max(MIN, MIN * fraction),
        Math.min(roomX, roomY * fraction),
    );

    return fit({ ...crop, width, height: width / fraction });
}

/**
 * The same crop on another photograph (the source was replaced): the same
 * part of the picture by fractions, brought back to the preset's
 * proportions if the new photograph has another shape.
 */
export function refit(crop: Crop, preset: Preset, image: Size): Crop {
    return withPreset(fit(crop), preset, image);
}
