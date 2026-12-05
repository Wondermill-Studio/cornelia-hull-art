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
