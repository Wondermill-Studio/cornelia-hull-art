import type { StudioPhoto } from '@/lib/photos/upload';
import type { RecordState } from '@/lib/saving/transport';
import type { Crop, Preset } from '@/lib/thumbnail/crop';
import type { ThumbnailMask } from '@/lib/thumbnail/mask';

/** A side of a piece, for the home page's "Turn it over" (App\Enums\PhotoFace). */
export type PhotoFace = 'front' | 'reverse';

/** The photographs chosen as a piece's two sides, by number. */
export type Sides = { front: number | null; reverse: number | null };

/** One photograph in the order she arranged (App\Saving\ArtworkForm). */
export type PhotoItem = {
    id: number;
    /** Her working word for it; seen only in the studio (D-241). */
    label: string;
    /** What visitors are shown beside it; empty for none. */
    caption: string;
    /**
     * The side of the piece it shows for "Turn it over". A piece's list
     * holds a front and a reverse or neither (the server keeps no side
     * alone); a series' list does not have the field.
     */
    face?: PhotoFace | null;
    alt_text: string;
    /** The photograph this one takes the place of (Replace), until saved. */
    replaces: number | null;
};

/**
 * The piece's authored thumbnail (App\Saving\ArtworkForm): which of its
 * photographs it is cut from, the part to show as fractions of that
 * photograph, the proportions she chose, a mask if any, and whether that
 * photograph is left out of the piece's ordinary photographs.
 */
export type ThumbnailValue = {
    photo_id: number;
    crop: Crop;
    preset: Preset;
    mask: ThumbnailMask | null;
    hides_source: boolean;
};

/** Whether the thumbnail's files have been made (ArtworkForm::thumbnailState()). */
export type ThumbnailState = {
    state: 'none' | 'pending' | 'regenerating' | 'ready' | 'failed';
    /** Why they could not be made, in her words. */
    message: string | null;
    try_again_url: string;
    status_url: string;
};

/** One print offered: its size, price and, if limited, how many. */
export type PrintRow = {
    /** Null until it is first saved. */
    id: number | null;
    /**
     * Made here for a row added in this editor, so the number the server
     * gives it can be matched to it (and its messages stay with it). Not
     * stored; the server ignores it.
     */
    key?: string;
    label: string;
    /** What she typed, in dollars: "45" or "45.50". */
    price: string;
    /** A whole number, or "" for no limit. */
    stock: string;
};

/** The whole intended state of a piece, as the save contract carries it. */
export type ArtworkValues = {
    photos: PhotoItem[];
    removed_photos: number[];
    /** Null when she has not made one: lists show the cover. */
    thumbnail: ThumbnailValue | null;
    title: string;
    category_id: number | null;
    subjects: number[];
    summary: string;
    /** The sentence is for the home page alone, not the piece's page. */
    summary_featured_only: boolean;
    year: string;
    medium: string;
    support: string;
    dimensions: string;
    /** Rich text (HTML). */
    description: string;
    /** fixed_price (for sale at a set price) or display_only (shown only). */
    sales_method: string;
    availability: string;
    price: string;
    prints: PrintRow[];
    is_featured: boolean;
    private_note: string;
};

export type ArtworkField = keyof ArtworkValues;

export type PhotoDetails = { photos: StudioPhoto[]; removed: StudioPhoto[] };

/** The stored piece, as the editor receives it and every save answers. */
export type ArtworkRecord = RecordState<ArtworkValues> & {
    slug?: string | null;
    published_at?: string | null;
    photo_details?: PhotoDetails;
    thumbnail_state?: ThumbnailState;
    turn_it_over?: TurnItOverState;
    collection_cover?: CollectionCoverState;
    site?: PieceOnSite;
    shop?: PieceInTheShop;
};

/** Whether the piece is its collection's cover, as last saved (ArtworkForm::collectionCover()). */
export type CollectionCoverState = {
    /** The collection it is in; null for none, or one that was removed. */
    collection: { id: number; name: string } | null;
    /** She chose it as that collection's cover. */
    is_cover: boolean;
    /** And visitors can see it, so it is the one shown. */
    in_use: boolean;
    /** Whoever is signed in may change the cover. */
    can_choose: boolean;
};

/** Where the piece stands with "Turn it over", as last saved (ArtworkForm::turnItOver()). */
export type TurnItOverState = {
    /** It has a front and a reverse. */
    chosen: boolean;
    /** It is one of the pieces the home page chooses from now. */
    on_home_page: boolean;
    /** How many pieces those are. */
    pieces: number;
};

/** "View on site" (App\Support\Studio\ViewOnSite). */
export type PieceOnSite = {
    /** Its public address, when visitors can see it. */
    url: string | null;
    /** Otherwise, why there is nothing to open: "Hidden from the site." */
    reason: string | null;
};

/** How many copies of one print size the shop has sold and holds. */
export type PrintCount = {
    id: number;
    label: string;
    sold: number;
    held: number;
    /** Null when there is no limit. */
    left: number | null;
    /** "3 sold, 1 being paid for, 6 left." */
    text: string;
};

/** What the shop is doing with the piece (App\Shop\Orders\PieceInTheShop). */
export type PieceInTheShop = {
    original: {
        state: 'held' | 'sold';
        text: string;
        /** Only for those who may see orders. */
        order: { number: string; url: string } | null;
    } | null;
    prints: PrintCount[];
    /** Sizes taken off sale that orders still name. */
    retired: PrintCount[];
};

export type PieceProps = ArtworkRecord & { id: number };

export type ArtworkOptions = {
    categories: { id: number; name: string; singular: string }[];
    /** The piece's collection, when it was removed in Site settings. */
    removedCategory: { id: number; name: string } | null;
    subjects: { id: number; name: string }[];
    availability: { value: string; label: string }[];
    salesMethods: { value: string; label: string }[];
    labelSuggestions: string[];
    /**
     * The home page's featured pieces: how many it offers at most, and how
     * many pieces that are on the site she has marked (as last saved).
     */
    featured: { limit: number; count: number };
};

/** The server's limits (App\Saving\ArtworkForm), one source for each. */
export type ArtworkLimits = {
    title: number;
    summary: number;
    year: number;
    detail: number;
    description: number;
    privateNote: number;
    photos: number;
    prints: number;
    printLabel: number;
    photoLabel: number;
    photoCaption: number;
    altText: number;
    photoBytes: number;
};

export type WizardStep = 'photos' | 'about' | 'details' | 'selling' | 'review';
