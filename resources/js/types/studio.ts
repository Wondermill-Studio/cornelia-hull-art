import type { StudioStatus } from '@/components/studio/status-label';
import type { StudioRole } from './auth';
import type { PublicImage } from './public';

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
    /** She marked it "Featured on the home page". */
    featured: boolean;
    /** She chose its front and reverse for the home page's "Turn it over". */
    turnItOver: boolean;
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

/** One collection of the gallery on the Site settings screen. */
export type CollectionRow = {
    id: number;
    name: string;
    /** What one piece of it is called: "Stone". */
    singular: string;
    /** How many pieces (not in the trash) are in it. */
    pieces: number;
};

/** A piece that stands for a collection, or may (App\Support\Studio\CollectionCovers). */
export type CoverPiece = {
    id: number;
    title: string;
    picture: PublicImage | null;
};

/** One that is showing, with what she chose for it on the home page (D-305). */
export type ShownCollectionRow = CollectionRow & {
    onHomePage: boolean;
    /** The piece that stands for it now; null while none of its pieces can be seen. */
    cover: (CoverPiece & { chosen: boolean }) | null;
    /** The piece she chose, while it cannot be shown, and why. */
    asleep: { title: string; reason: string } | null;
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

/** The one plain status of an order (App\Shop\Orders\OrderStatus). */
export type OrderStatusView = {
    key:
        | 'attention'
        | 'to_send'
        | 'to_refund'
        | 'waiting'
        | 'sent'
        | 'partly_refunded'
        | 'refunded'
        | 'cancelled'
        | 'not_completed';
    label: string;
    /** What to do next, in a sentence. */
    next: string;
};

/** One order in the Orders list (App\Shop\Orders\OrderScreen::row). */
export type OrderRow = {
    id: number;
    number: string;
    /** ISO 8601. */
    at: string;
    /** Known once the order is paid. */
    buyer: string | null;
    what: string;
    total: string;
    status: OrderStatusView;
};

export type OrderLine = {
    id: number;
    title: string;
    detail: string;
    quantity: number;
    unitPrice: string;
    total: string;
    /** The buyer's note on something made to order: plain text. */
    note: string | null;
    /** Paid from a quote: what was agreed, as the quote said it. */
    agreed: { description: string; conditions: string | null } | null;
    /** Made for the buyer first, then sent. */
    toMake: boolean;
    /** How long making it takes, in her words as they stood at the order. */
    leadTime: string | null;
    state: { key: 'declined' | 'sent' | 'to_send' | 'not_yet'; label: string };
    /** Whole, never cropped. */
    image: { url: string; width: number; height: number } | null;
    pieceUrl: string | null;
    canSend: boolean;
    canDecline: boolean;
    /**
     * What saying it will not be sent would leave to refund, this item
     * and any other counted; null when earlier refunds cover it.
     */
    owedIfDeclined: string | null;
    canUndecline: boolean;
    canPutBack: boolean;
};

export type OrderParcel = {
    id: number;
    at: string | null;
    by: string | null;
    carrier: string | null;
    tracking: string | null;
    items: string[];
    buyerTold: boolean;
    canTakeBack: boolean;
};

/** One order, in full (App\Shop\Orders\OrderScreen::detail). */
export type OrderDetail = {
    id: number;
    number: string;
    at: string;
    status: OrderStatusView;
    payment: string;
    sending: string;
    lines: OrderLine[];
    totals: {
        subtotal: string;
        shipping: string;
        tax: string | null;
        total: string;
        refunded: string | null;
        /** Still to refund for what will not be sent. */
        owed: string | null;
    };
    buyer: {
        name: string | null;
        email: string | null;
        removed: boolean;
        address: { lines: string[]; text: string } | null;
        page: string;
    };
    shipments: OrderParcel[];
    /** Made from a quote: the request it answers. */
    request: { title: string; url: string } | null;
    history: { at: string; text: string }[];
    note: string;
    attention: {
        label: string;
        happened: string;
        siteDid: string;
        steps: string[];
        recorded: string | null;
        at: string | null;
    } | null;
    can: { send: boolean; cancel: boolean; end: boolean; check: boolean };
    /** Why "Cancel this order" is not offered, when it would only be refused. */
    cannotCancel: string | null;
    technical: { label: string; value: string }[];
};

/** What came of an action on an order, said on its page. */
export type OrderAnswer = { type: 'success' | 'warning'; message: string };

export type RequestStatusView = {
    key:
        | 'new'
        | 'draft'
        | 'being_withdrawn'
        | 'ran_out'
        | 'withdrawn'
        | 'quoted'
        | 'paid'
        | 'declined'
        | 'closed';
    label: string;
    /** What to do next, in a sentence. */
    next: string;
    /** Whether it waits for her. */
    toDo: boolean;
};

export type RequestRow = {
    id: number;
    kind: 'series' | 'commission';
    kindLabel: string;
    /** ISO 8601. */
    at: string;
    name: string;
    what: string;
    excerpt: string;
    status: RequestStatusView;
};

/** The fields of a quote's form, as text. */
export type QuoteForm = {
    title: string;
    description: string;
    price: string;
    shipping: string;
    lead_time: string;
    conditions: string;
    /** YYYY-MM-DD. */
    valid_until: string;
};

export type SentQuote = {
    state:
        | 'sent'
        | 'being_withdrawn'
        | 'withdrawn'
        | 'replaced'
        | 'expired'
        | 'paid';
    stateLabel: string;
    title: string;
    kind: string;
    description: string;
    leadTime: string | null;
    conditions: string | null;
    price: string;
    shipping: string;
    total: string;
    /** The last day it can be paid, in words. */
    payUntil: string;
    sent: string;
    opened: string | null;
    /** Whether its invitation is still to be sent: never handed over, or could not be sent. */
    invitation: 'owed' | 'failed' | null;
    /** The buyer started paying and has not finished. */
    paying: boolean;
    order: { number: string; url: string } | null;
};

export type RequestDetail = {
    id: number;
    kind: 'series' | 'commission';
    title: string;
    at: string;
    status: RequestStatusView;
    name: string;
    email: string | null;
    detailsRemoved: boolean;
    mailSubject: string;
    asked: { label: string; value: string }[];
    series: { title: string; url: string | null; trashed: boolean } | null;
    /** What the requester wrote: plain text. */
    message: string | null;
    note: string | null;
    declineNote: string | null;
    /** The quote she is writing and has not sent. */
    draft: QuoteForm | null;
    /** What a new quote's form starts with. */
    suggested: QuoteForm;
    /** The last quote sent. */
    quote: SentQuote | null;
    earlier: { sent: string; total: string; state: string }[];
    can: {
        writeQuote: boolean;
        replaces: boolean;
        withdraw: boolean;
        decline: boolean;
        close: boolean;
        reopen: boolean;
    };
    canBePaid: boolean;
    history: { at: string; text: string }[];
};
