/**
 * The widest a public page's own content goes, for pages that otherwise
 * run the window's whole width (a piece's page, a series' page): the
 * header's measure (104rem, site-header.tsx) and the page's side padding
 * at that width (5rem each side) around it, centred. So on a very wide
 * screen the breadcrumb starts under the signature and the page ends under
 * the header's last link. Below about 1824 px it changes nothing: the
 * window is the narrower of the two.
 *
 * For the element that carries the page's side padding (`lg:px-20`).
 */
export const pageMeasure = 'mx-auto w-full max-w-[114rem]';
