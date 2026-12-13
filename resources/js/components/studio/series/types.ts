import type {
    PhotoDetails,
    PhotoItem,
} from '@/components/studio/artwork/types';
import type { RecordState } from '@/lib/saving/transport';

/** One style of a series: its name, what it adds to the price, and its photos. */
export type StyleRow = {
    /** Null until it is first saved. */
    id: number | null;
    /**
     * Made here for a style added in this editor, so the number the
     * server gives it can be matched to it. Not stored; the server
     * ignores it.
     */
    key?: string;
    label: string;
    /** What it adds to the series' price, in dollars: "", "10", "-5". */
    price: string;
    /** The numbers of the photographs that show it. */
    photos: number[];
};

/** The whole intended state of a series (App\Saving\SeriesForm). */
export type SeriesValues = {
    photos: PhotoItem[];
    removed_photos: number[];
    title: string;
    summary: string;
    /** Rich text (HTML). */
    description: string;
    styles: StyleRow[];
    /** direct (bought at its price) or approved_first (asked for). */
    order_mode: string;
    price: string;
    lead_time: string;
    accepts_notes: boolean;
    note_prompt: string;
};

export type SeriesField = keyof SeriesValues;

export type SeriesRecord = RecordState<SeriesValues> & {
    slug?: string | null;
    published_at?: string | null;
    photo_details?: PhotoDetails;
};

export type SeriesProps = SeriesRecord & { id: number };

export type SeriesOptions = {
    orderModes: { value: string; label: string }[];
    labelSuggestions: string[];
    /** The site's own words above a buyer's note, used when hers are empty. */
    defaultNotePrompt: string;
};

/** The server's limits (App\Saving\SeriesForm), one source for each. */
export type SeriesLimits = {
    title: number;
    summary: number;
    description: number;
    leadTime: number;
    notePrompt: number;
    customerNote: number;
    photos: number;
    styles: number;
    styleLabel: number;
    photoLabel: number;
    photoCaption: number;
    altText: number;
    photoBytes: number;
};

/** A line of "what is still missing", or a message, leading to its control. */
export type SeriesMissing = {
    key: string;
    text: string;
    targetId: string;
};

/** Where each field's message leads: the id of its first control. */
export const SERIES_FIELD_IDS: Record<SeriesField, string> = {
    photos: 'artwork-photos',
    removed_photos: 'artwork-photos',
    title: 'series-title',
    summary: 'series-summary',
    description: 'series-description',
    styles: 'series-styles',
    order_mode: 'series-order-mode',
    price: 'series-price',
    lead_time: 'series-lead-time',
    accepts_notes: 'series-accepts-notes',
    note_prompt: 'series-note-prompt',
};

/** What a style adds, as a number of cents; null when it is not one. */
export function adjustmentCents(typed: string): number | null {
    const text = typed.trim();

    if (text === '') {
        return 0;
    }

    const match = /^([-+−–])?\s*\$?\s*(\d{1,9})(?:\.(\d{1,2}))?$/.exec(text);

    if (!match) {
        return null;
    }

    const cents =
        Number(match[2]) * 100 + Number((match[3] ?? '').padEnd(2, '0') || 0);

    return match[1] && match[1] !== '+' ? -cents : cents;
}
