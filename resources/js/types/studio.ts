import type { StudioStatus } from '@/components/studio/status-label';

/** One piece as the studio's lists receive it (App\Support\Studio\ArtworkSummary). */
export type ArtworkSummary = {
    id: number;
    /** The title, or "Untitled piece" when it has none yet. */
    title: string;
    hasTitle: boolean;
    status: StudioStatus;
    statusLabel: string;
    /** "3 days ago" */
    changedAgo: string | null;
    changedAt: string | null;
};

/** One page in the studio's list of pages. */
export type PageSummary = {
    id: number;
    /** The title, or "Untitled page" when it has none yet. */
    title: string;
    hasTitle: boolean;
    status: StudioStatus;
    statusLabel: string;
    /** About and Contact: part of the site, never trashed. */
    isSystem: boolean;
    changedAgo: string | null;
    changedAt: string | null;
};

/** One page in the Trash. */
export type TrashedPageSummary = Omit<
    PageSummary,
    'changedAgo' | 'changedAt'
> & {
    /** "3 days ago" */
    trashedAgo: string | null;
    trashedAt: string | null;
};

/** One look for the public site on the Site settings screen. */
export type ThemeChoice = {
    slug: string;
    name: string;
    description: string;
    scheme: 'light' | 'dark';
    /** The home page headline that goes with this look. */
    headline: string;
    /** The look's page colour, painted behind its picture while it loads. */
    background: string;
    /** A picture of the look: its scenery. */
    picture: string;
};

/** One subject (a filter on the gallery) on the Site settings screen. */
export type SubjectRow = {
    id: number;
    name: string;
    /** How many pieces (not in the trash) are tagged with it. */
    pieces: number;
};

/** One line of the activity log, ready to show. */
export type ActivityRow = {
    id: number;
    /** ISO 8601. */
    at: string;
    actionLabel: string;
    who: { name: string; note: string | null };
    summary: string;
    /** The screen of the item it is about, when that screen exists. */
    url: string | null;
};
