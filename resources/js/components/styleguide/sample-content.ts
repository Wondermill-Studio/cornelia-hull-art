import type { ArtworkImageData, OriginalFlag, PrintFlag } from '@/types';

/*
 * Placeholder content for /styleguide and /styleguide/home. The images are
 * flat grey shapes in public/placeholders/, in several aspect ratios; none
 * of this is real artwork or real copy.
 */

const image = (
    file: string,
    width: number,
    height: number,
    alt: string,
): ArtworkImageData => ({
    src: `/placeholders/${file}.svg`,
    width,
    height,
    alt,
});

export const placeholderImages = {
    stoneWide: image(
        'stone-wide',
        600,
        450,
        'Placeholder: a wide painted stone',
    ),
    stoneRound: image(
        'stone-round',
        480,
        480,
        'Placeholder: a round painted stone',
    ),
    stoneTall: image(
        'stone-tall',
        420,
        560,
        'Placeholder: a tall painted stone',
    ),
    stoneFront: image(
        'stone-front',
        600,
        470,
        'Placeholder: the front of a painted stone',
    ),
    stoneReverse: image(
        'stone-reverse',
        540,
        440,
        'Placeholder: the reverse of the same stone',
    ),
    paintingLandscape: image(
        'painting-landscape',
        640,
        480,
        'Placeholder: a landscape painting',
    ),
    paintingPortrait: image(
        'painting-portrait',
        480,
        620,
        'Placeholder: a portrait-format painting',
    ),
    paintingWide: image(
        'painting-wide',
        720,
        405,
        'Placeholder: a wide painting',
    ),
    egg: image('egg', 440, 600, 'Placeholder: a painted egg'),
    sandDollar: image(
        'sand-dollar',
        500,
        500,
        'Placeholder: a painted sand dollar',
    ),
};

export type SampleArtwork = {
    id: number;
    title: string;
    category: 'stones' | 'objects' | 'paintings';
    image: ArtworkImageData;
    medium?: string;
    year?: number;
    original?: OriginalFlag;
    print?: PrintFlag;
};

const {
    stoneWide,
    stoneRound,
    stoneTall,
    stoneFront,
    paintingLandscape,
    paintingPortrait,
    paintingWide,
    egg,
    sandDollar,
} = placeholderImages;

/** Details vary on purpose: anything not known is left out. */
export const sampleArtworks: SampleArtwork[] = [
    {
        id: 1,
        title: 'Sample stone one',
        category: 'stones',
        image: stoneWide,
        medium: 'Painted stone',
        year: 2024,
        original: { state: 'available', price: '$000' },
        print: { price: '$00', from: true },
    },
    {
        id: 2,
        title: 'Sample painting one',
        category: 'paintings',
        image: paintingPortrait,
        medium: 'Framed painting',
    },
    {
        id: 3,
        title: 'Sample stone two',
        category: 'stones',
        image: stoneRound,
        medium: 'Painted stone',
        original: { state: 'sold' },
        print: { price: '$00' },
    },
    {
        id: 4,
        title: 'Sample object one',
        category: 'objects',
        image: egg,
        medium: 'Painted egg · 2 faces',
        original: { state: 'on-hold', price: '$000' },
    },
    {
        id: 5,
        title: 'Sample object two',
        category: 'objects',
        image: sandDollar,
        medium: 'Painted sand dollar',
    },
    {
        id: 6,
        title: 'Sample painting two',
        category: 'paintings',
        image: paintingWide,
        year: 2023,
    },
    {
        id: 7,
        title: 'Sample stone three',
        category: 'stones',
        image: stoneTall,
        medium: 'Painted stone',
    },
    {
        id: 8,
        title: 'Sample painting three',
        category: 'paintings',
        image: paintingLandscape,
        medium: 'Painting',
        original: { state: 'available', price: '$000' },
    },
    {
        id: 9,
        title: 'Sample stone four',
        category: 'stones',
        image: stoneFront,
        medium: 'Painted stone · 2 faces',
    },
];

export const sampleCategories = [
    {
        value: 'stones',
        name: 'Stones',
        label: 'Stones',
        count: 12,
        image: stoneWide,
    },
    {
        value: 'objects',
        name: 'Painted objects',
        label: 'Objects',
        count: 3,
        image: sandDollar,
    },
    {
        value: 'paintings',
        name: 'Paintings',
        label: 'Paintings',
        count: 7,
        image: paintingPortrait,
    },
] as const;

export const sampleSiteName = 'Cornelia Hull';

export const sampleTotal = sampleCategories.reduce(
    (total, category) => total + category.count,
    0,
);
