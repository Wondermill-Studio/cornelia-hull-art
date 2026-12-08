/*
 * What the public pages are given by the server (App\Site\Views and
 * App\Site\PublicPage). A field that is not known is left out, never sent
 * empty, so every optional field here may be missing.
 */
import type { RichTextBlock } from '@/components/rich-text/types';
import type { ArtworkImageData, ArtworkStatus, SiteNavLink } from './site';

/** A published photograph of a piece (App\Site\Views\ImageView). */
export type PublicImage = ArtworkImageData & {
    srcSet: string;
    /** The view's name, such as "Front" or "Reverse". */
    label?: string;
    /** The largest published size, for zooming in. */
    fullSrc?: string;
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

/** A piece in a list (App\Site\Views\PieceCard). */
export type PieceCard = {
    slug: string;
    href: string;
    title: string;
    image: PublicImage;
    medium?: string;
    year?: string;
    status?: ArtworkStatus;
    price?: string;
    summary?: string;
};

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
    /** In words: "Available", "On hold", "Sold" or "Not for sale". */
    availability: string;
    status?: ArtworkStatus;
    summary?: string;
    /** Rich text, sanitized on the server when stored and again when sent. */
    description?: string;
    collection?: PublicLink;
    subjects?: PublicLink[];
    year?: string;
    medium?: string;
    support?: string;
    dimensions?: string;
    price?: string;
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
    quantityMax?: number;
    /** Why the line cannot be ordered as it stands. */
    problem?: string;
    note?: string;
    updateHref?: string;
    removeHref?: string;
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

/** One gallery filter pill: a real address with its count. */
export type GalleryFilterOption = {
    value: string;
    label: string;
    count: number;
    href: string;
};
