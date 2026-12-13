/** A link in the site header, the mobile menu or the footer. */
export type SiteNavLink = {
    label: string;
    href: string;
    /**
     * Marks the link as the current page. Left out, the link is current
     * when its path matches the page's path.
     */
    current?: boolean;
    /**
     * Only on the link to the cart: how many things it holds. A narrow
     * header shows that link as an icon with this number beside it.
     */
    count?: number;
};

/**
 * One image of an artwork. Width and height are the file's pixel size: the
 * browser reserves the right space before it loads, and the image is always
 * shown whole at that aspect ratio.
 */
export type ArtworkImageData = {
    src: string;
    width: number;
    height: number;
    /**
     * Describes the piece for people who cannot see it. Use an empty string
     * only when the image is decorative, e.g. next to a link that already
     * names it.
     */
    alt: string;
    srcSet?: string;
    sizes?: string;
};

export type ArtworkStatus = 'available' | 'on-hold' | 'sold';
