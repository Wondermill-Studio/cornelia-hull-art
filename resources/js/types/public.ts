/*
 * What the public pages are given by the server (App\Site\Views and
 * App\Site\PublicPage). A field that is not known is left out, never sent
 * empty, so every optional field here may be missing.
 */
import type { RichTextBlock } from '@/components/rich-text/types';
import type { ThumbnailMask } from '@/lib/thumbnail/mask';
import type { ArtworkImageData, ArtworkStatus, SiteNavLink } from './site';

/** A published photograph of a piece (App\Site\Views\ImageView). */
export type PublicImage = ArtworkImageData & {
    srcSet: string;
    /**
     * Her caption for this photograph, when she wrote one. Her working
     * label stays in the studio and is never sent (D-241).
     */
    caption?: string;
    /** The largest published size, for zooming in. */
    fullSrc?: string;
    /**
     * True when this is the piece's authored thumbnail, a part of one
     * photograph: in lists only (PublicPresenter::thumbnail()).
     */
    authored?: boolean;
    /** The shape she chose to show her thumbnail through. */
    mask?: ThumbnailMask;
};

/**
 * One of a tile's other photographs, for cycling through inside the tile
 * (App\Site\Views\TilePhoto). `width` and `height` are its true size.
 */
export type TilePhoto = {
    src: string;
    srcSet: string;
    width: number;
    height: number;
    alt: string;
    /** Her caption for it, when she wrote one. */
    caption?: string;
};

export type PublicLink = { label: string; href: string };

/** The site's name and links, shared by every public page. */
export type SiteChrome = {
    name: string;
    nav: SiteNavLink[];
    footer: SiteNavLink[];
};

/**
 * What the document head says about the page (App\Site\PublicPage): its
 * title and description, its one true address, "noindex" when it is not
 * to be listed, and the picture a link to it is previewed with.
 */
export type PageMeta = {
    title: string;
    description?: string;
    /** In full, from the configured site address. */
    canonical?: string;
    robots?: string;
    image?: { url: string; width: number; height: number; alt: string };
};

export type PublicPageProps = {
    site: SiteChrome;
    meta: PageMeta;
};

/**
 * What is said about buying the original (App\Site\Views\OriginalFlag):
 * for sale, held by a buyer for the moment, or sold. The price is sent
 * only while the shop is on and the piece is still on offer. A piece that
 * is shown only, or not for sale, has no flag.
 */
export type OriginalFlag = {
    state: ArtworkStatus;
    price?: string;
};

/**
 * That prints can be bought now (App\Site\Views\PrintFlag): the lowest
 * price among the sizes on offer, and `from` when they differ in price.
 */
export type PrintFlag = {
    price: string;
    from?: boolean;
};

/** A piece in a list (App\Site\Views\PieceCard). */
export type PieceCard = {
    slug: string;
    href: string;
    title: string;
    /** Her authored thumbnail, or the cover photograph, whole. */
    image: PublicImage;
    medium?: string;
    year?: string;
    original?: OriginalFlag;
    print?: PrintFlag;
    summary?: string;
    /**
     * The piece's other photographs, in order, when it has any and the
     * list cycles through them (the gallery). `image` is the first. With
     * an authored thumbnail, its source photograph is not among them.
     */
    photos?: TilePhoto[];
};

/**
 * A featured piece of the home page: a card, with the picture shown large.
 * `image` may be her authored thumbnail (the small picture the piece is
 * chosen by); `picture` is always the cover photograph, whole.
 */
export type FeaturedPiece = PieceCard & { picture: PublicImage };

export type PrintOffer = {
    label: string;
    price?: string;
    soldOut?: boolean;
    /** It can be put in a cart now (the shop is on, and it is not sold out). */
    canBuy?: boolean;
};

/** Everything the artwork page shows (App\Site\Views\PieceDetail). */
export type PieceDetail = {
    slug: string;
    title: string;
    views: PublicImage[];
    summary?: string;
    /** Rich text, sanitized on the server when stored and again when sent. */
    description?: string;
    collection?: PublicLink;
    subjects?: PublicLink[];
    year?: string;
    medium?: string;
    support?: string;
    dimensions?: string;
    /** The original, as the lists flag it. */
    original?: OriginalFlag;
    /** That prints can be bought now, and their lowest price. */
    printFlag?: PrintFlag;
    prints?: PrintOffer[];
    /** The original can be put in a cart now. */
    canBuy?: boolean;
    /** Where "Add to cart" posts, and the most of one print on a line. */
    cart?: { href: string; quantityMax: number };
};

/** One line of the cart (App\Site\Views\CartLineView). */
export type CartLine = {
    /** The line's own made-up name; never a record's number. */
    line: string;
    kind: 'original' | 'print' | 'made_to_order';
    title: string;
    quantity: number;
    href?: string;
    image?: PublicImage;
    detail?: string;
    unitPrice?: string;
    total?: string;
    /** The most that may be asked for now: the line's limit, or what is left if fewer. */
    quantityMax?: number;
    /** Why the line cannot be ordered as it stands. */
    problem?: string;
    /** The problem is with how many: it is said at that field. */
    problemAtQuantity?: boolean;
    /** The buyer's note on something made to order: plain text. */
    note?: string;
    /** Where a changed note is sent, the words above its box, and its limit. */
    noteForm?: { href: string; prompt: string; max: number };
    updateHref?: string;
    removeHref?: string;
};

/** A made-to-order series in the list of them (App\Site\Views\SeriesCard). */
export type SeriesCard = {
    slug: string;
    href: string;
    title: string;
    image: PublicImage;
    summary?: string;
    /** Only while the shop is on: "$85", or "From $85". */
    price?: string;
    /**
     * The series' other photographs, in her order, when it has any and
     * the list cycles through them (made to order). `image` is the first.
     */
    photos?: TilePhoto[];
    /**
     * Only while the shop is on: a piece of this series is asked for and
     * quoted, not put in a cart.
     */
    byRequest?: true;
};

/** One style of a series that is offered (App\Site\Views\StyleChoice). */
export type StyleChoice = {
    /** How the page's address names it: `?style=pig`. Made from its name. */
    value: string;
    label: string;
    href: string;
    chosen?: boolean;
    price?: string;
};

/** Everything a series' page shows (App\Site\Views\SeriesDetail). */
export type SeriesDetail = {
    slug: string;
    title: string;
    /** The chosen style's photographs first; the first is the main one. */
    views: PublicImage[];
    styles?: StyleChoice[];
    /** The page with no style chosen. */
    href?: string;
    /** The key of the chosen style. */
    style?: string;
    summary?: string;
    description?: string;
    leadTime?: string;
    price?: string;
    /** Only when a piece can be put in a cart now. */
    cart?: {
        href: string;
        quantityMax: number;
        note?: { prompt: string; max: number };
    };
    /** Cornelia agrees each piece before it is paid for. */
    byRequest?: boolean;
};

/** A published page (App\Site\Views\PageView). */
export type PublicPageContent = {
    slug: string;
    title: string;
    intro?: string;
    /**
     * The main text as blocks of text and pictures
     * (App\Pages\PageBodyRenderer::forSite()): text sanitized when stored
     * and again when sent, pictures by their public addresses only.
     */
    body?: RichTextBlock[];
};

/** One choice of a gallery filter: a real address with its count. */
export type GalleryFilterOption = {
    value: string;
    label: string;
    count: number;
    href: string;
};
