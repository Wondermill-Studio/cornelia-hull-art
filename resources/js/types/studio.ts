import type { StudioStatus } from '@/components/studio/status-label';
import type { StudioRole } from './auth';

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

/** One row of the Artwork list (ArtworkSummary::forList). */
export type ArtworkListRow = ArtworkSummary & {
    /** The collection, as one piece of it is called: "Stone". */
    collection: string | null;
    /** "Available" or "Sold"; null when not for sale. */
    availability: string | null;
    /** "$120", when a price is recorded. */
    price: string | null;
    /** The cover's small size, at the studio's private address. */
    cover: { url: string; width: number; height: number } | null;
    trashed: boolean;
    trashedAgo: string | null;
    trashedAt: string | null;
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

/** Whether the person looking may do something, and if not, why, in words. */
export type PeopleDecision = {
    allowed: boolean;
    reason: string | null;
};

/** One person on the People screen (App\Http\Controllers\Studio\PeopleController). */
export type PersonRow = {
    id: number;
    name: string;
    email: string;
    role: StudioRole | null;
    roleLabel: string;
    disabled: boolean;
    /** Has an authenticator app or a passkey. */
    twoFactor: boolean;
    /** Their set-up link, if they have no second factor and one was sent. */
    setUpLink: { expiresAt: string; expired: boolean } | null;
    isYou: boolean;
    /** Why nothing can be done to this person here, if so. */
    note: string | null;
    /** The roles they may be given now (never their current one). */
    roles: { value: StudioRole; label: string }[];
    /** Why their role cannot be changed, when `roles` is empty. */
    roleReason: string | null;
    /** Null when it does not apply (enable for someone enabled, and so on). */
    disable: PeopleDecision | null;
    enable: PeopleDecision | null;
    resetTwoFactor: PeopleDecision | null;
    sendSetUpLink: PeopleDecision | null;
};

/** One invitation not yet accepted or cancelled. */
export type InvitationRow = {
    id: number;
    name: string;
    email: string;
    roleLabel: string;
    invitedBy: string | null;
    sentAt: string;
    /** When the link stops (or stopped) working, in words. */
    expiresAt: string;
    expired: boolean;
    resend: PeopleDecision;
    cancel: PeopleDecision;
};

/** One visitor's message in the Messages list (InquiryController::index). */
export type InquiryRow = {
    id: number;
    name: string;
    /** The start of the message, on one line. Plain text. */
    excerpt: string;
    /** The title of the piece it is about, if any. */
    piece: string | null;
    /** ISO 8601. */
    at: string;
    handled: boolean;
};

/** One visitor's message, in full. Every field is plain text a stranger typed. */
export type InquiryDetail = {
    id: number;
    name: string;
    email: string;
    message: string;
    at: string;
    handled: boolean;
    handledAt: string | null;
    piece: { title: string; url: string | null; trashed: boolean } | null;
};
