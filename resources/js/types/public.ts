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

/** The document's title and description. */
export type PageMeta = {
    title: string;
    description?: string;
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
