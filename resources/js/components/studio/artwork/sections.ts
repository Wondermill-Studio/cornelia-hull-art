import type { ArtworkField, WizardStep } from './types';

export type SectionId = Exclude<WizardStep, 'review'>;

export type ArtworkSection = {
    id: SectionId;
    title: string;
    /** One sentence under the heading: what this part is for. */
    description: string;
    /** The fields of the save contract this section holds. */
    fields: ArtworkField[];
};

/**
 * The parts of a piece (plan section 7, "One set of parts"): the edit form
 * shows them all on one screen under headings, the wizard one at a time, and
 * both render each through <ArtworkSectionFields />. Which errors belong to
 * which part comes from here too.
 */
export const ARTWORK_SECTIONS: readonly ArtworkSection[] = [
    {
        id: 'photos',
        title: 'Photos',
        description:
            'The first photo is the cover, the one visitors see first. You can add more at any time.',
        fields: ['photos', 'removed_photos', 'thumbnail'],
    },
    {
        id: 'about',
        title: 'What it is',
        description:
            'Its title, whether the home page features it, and its collection and subjects.',
        fields: [
            'title',
            'is_featured',
            'category_id',
            'subjects',
            'summary',
            'summary_featured_only',
        ],
    },
    {
        id: 'details',
        title: 'Details',
        description: 'Fill in what you know. Anything left empty is not shown.',
        fields: [
            'year',
            'medium',
            'support',
            'dimensions',
            'description',
            'private_note',
        ],
    },
    {
        id: 'selling',
        title: 'Selling',
        description:
            'Whether the original is for sale, its price, and any prints of it.',
        fields: ['sales_method', 'availability', 'price', 'prints'],
    },
];

export const WIZARD_STEPS: readonly { id: WizardStep; title: string }[] = [
    ...ARTWORK_SECTIONS.map(({ id, title }) => ({ id, title })),
    { id: 'review', title: 'Check and finish' },
];

/** Where each field's message leads: the id of its first control. */
export const FIELD_IDS: Record<ArtworkField, string> = {
    photos: 'artwork-photos',
    removed_photos: 'artwork-photos',
    thumbnail: 'artwork-thumbnail',
    title: 'artwork-title',
    category_id: 'artwork-collection',
    subjects: 'artwork-subjects',
    summary: 'artwork-summary',
    summary_featured_only: 'artwork-summary-featured-only',
    year: 'artwork-year',
    medium: 'artwork-medium',
    support: 'artwork-support',
    dimensions: 'artwork-dimensions',
    description: 'artwork-description',
    is_featured: 'artwork-featured',
    private_note: 'artwork-private-note',
    sales_method: 'artwork-sales-method',
    availability: 'artwork-availability',
    price: 'artwork-price',
    prints: 'artwork-prints',
};

/** The field an error key belongs to: `photos.2.alt_text` → photos. */
export function fieldOfError(key: string): ArtworkField {
    return key.split('.')[0] as ArtworkField;
}

export function sectionOf(field: ArtworkField): SectionId {
    return (
        ARTWORK_SECTIONS.find((section) => section.fields.includes(field))
            ?.id ?? 'about'
    );
}

/** Fields behind a button of their own ("Private note") rather than shown at once. */
export const MORE_DETAILS: readonly ArtworkField[] = ['private_note'];
