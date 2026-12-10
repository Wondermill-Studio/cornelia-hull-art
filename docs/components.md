# Public-site components

Presentational building blocks for the public pages, in
`resources/js/components/site/` (import from `@/components/site`) plus the
page shell in `resources/js/layouts/site-layout.tsx`. They take plain props,
fetch nothing and use [token utilities](theming.md) only, so they look right
in every theme.

See them at `/styleguide` (one section each) and the whole home page
assembled from them, with placeholder content, at `/styleguide/home`. Both
take `?theme={slug}` and are not served in production.

## Rules they follow

- **Artwork is never cropped by a component, with two exceptions the owner
  asked for.** Images keep their own aspect ratio and carry `width` and
  `height`, so the page does not jump while they load. Scenery
  (`hero.webp`, `shore.webp`) may be cropped or dissolved at the flanks on
  ultrawide screens; artwork may not. The exceptions, both in lists only:
  a piece's **authored thumbnail**, the part of one photograph the artist
  chose to stand for the piece (`ArtworkThumbnail`, below), which may also
  be shown through a mask; and a gallery tile's _other_ photographs,
  cycled through inside the tile, which cover the frame of its first
  picture (`ArtworkCard` with `photos`, below). A piece without an
  authored thumbnail is shown by its cover photograph, whole. Every
  picture on the artwork page, in the viewer and in "Turn it over" is
  whole, and no source photograph is ever changed.
- **Details only when known.** Optional props that are left out render
  nothing: no empty labels, no "unknown".
- **Alt text is required** on artwork images (`ArtworkImageData.alt`). Use
  an empty string only for a decorative copy next to a link that already
  names the piece.
- **Phone first**, usable from 360px, with touch targets of at least 24px
  (44px for the menu button and pills). Motion is wrapped in
  `motion-safe:`; `app.css` also switches off every animation and
  transition on themed pages under `prefers-reduced-motion`. Timing comes
  from the motion tokens, never from a number in a component: see
  [motion.md](motion.md).
- **Links.** Paths on this site become Inertia visits; anchors, other sites
  and `mailto:` stay plain links (`SiteLink`).

## Shared types

In `resources/js/types/site.ts`:

- `SiteNavLink`: `{ label, href, current? }`. Without `current`, a link is
  current when its path matches the page's.
- `ArtworkImageData`: `{ src, width, height, alt, srcSet?, sizes? }`. Width
  and height are the file's pixel size.
- `ArtworkStatus`: `'available' | 'on-hold' | 'sold'`.

In `resources/js/types/public.ts`, as the server sends them
(`App\Site\Views\OriginalFlag`, `PrintFlag`):

- `OriginalFlag`: `{ state: ArtworkStatus, price? }`. What is said about
  buying the original. The price is there only while the shop is on and the
  piece is still on offer. A piece that is shown only, or not for sale, has
  no flag.
- `PrintFlag`: `{ price, from? }`. That prints can be bought now: the lowest
  price among the sizes on offer, and `from` when they differ in price.
- `TilePhoto`: `{ src, srcSet, width, height, alt, label? }`. One of a
  tile's other photographs (`App\Site\Views\TilePhoto`).

## Page shell

| Component         | Purpose                                                                                                                                                                                                                                                                                                                                                                                                    | Main props                                                                                                                                                                                                                                                          |
| ----------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `SiteLayout`      | Skip link, header, `<main id="main">`, footer. Rendered by a page inside `ThemedLayout`; adds no theme.                                                                                                                                                                                                                                                                                                    | `siteName`, `nav`, `footerLinks?` (defaults to `nav`), `header?: 'overlay' \| 'solid'`, `footerScenery?: 'shoreline' \| 'quiet'` (defaults to `'quiet'` when `header` is `'solid'`, else `'shoreline'`), `copyright?`, `homeHref?`, `notice?` (strip on top)        |
| `SiteHeader`      | Wordmark and main navigation (`max-w-[104rem]` inner container); desktop uses `SiteNav`, below `md` links move into a menu sheet. Off `homeHref`, the wordmark is always an enabled `SiteLink` (`cursor-pointer`); on `homeHref` with `onBrandClickAtHome`, it renders as a `<button>` that disables (`cursor-default`) during the brief post-switch pause and restores `cursor-pointer` when reactivated. | `siteName`, `links`, `variant?: 'overlay' \| 'solid'` (overlay lies over hero scenery with `bg-header bg-header-fade backdrop-blur-header`), `homeHref?`, `onBrandClickAtHome?` (runs instead of navigating when clicking the wordmark while already on `homeHref`) |
| `SiteNav`         | Desktop main navigation bar with a feathered active-page radial glow (fades from the old link, glides to the newly selected link, and briefly blooms on arrival) and a spring-gliding, fuzzy charcoal-textured underline rail for hover and keyboard focus (replacing the focus box on desktop nav links). Pure theme tokens; respects `prefers-reduced-motion`.                                           | `links`, `isCurrent`                                                                                                                                                                                                                                                |
| `SiteFooter`      | Theme's painted `3.21:1` shoreline panorama (`SceneryStage`), footer links, optional public `SiteThemePicker` pill on the right end, and copyright.                                                                                                                                                                                                                                                        | `siteName`, `links`, `copyright?` (defaults to "© siteName"), `scenery?: 'shoreline' \| 'quiet'` (`shoreline` for Home/Gallery; `quiet` lower-profile colophon for content pages), `themes?`, `activeTheme?`, `onSelectTheme?`                                      |
| `SiteThemePicker` | Compact horizontal pill of coloured dots (one per theme from `config/site.php` `swatch`), with an outer ring around the selected theme.                                                                                                                                                                                                                                                                    | `themes`, `active`, `onSelect`, `className?`                                                                                                                                                                                                                        |

A public page does not render the shell itself. It names it once, in its
`layout` property, with `publicPage()` from `@/layouts/public-layout`,
and returns only what goes inside `<main>`:

```tsx
export default function Gallery(props: GalleryProps) {
    return <>…</>;
}

Gallery.layout = publicPage({ header: 'overlay', scenery: {} });
```

`publicPage()` gives the page `ThemedLayout` and `PublicLayout`, which
renders the `<head>` tags, `SiteLayout` and the page transition from the
page's `site` and `meta` props. The shell is then built once and stays
while public pages change inside it. Its options: `header` (`'overlay'`
when the page starts with scenery, otherwise `'solid'`, the default),
`scenery` (the page opens with the theme's scenery, and where it rests)
and `transition` (how the page arrives and leaves). Marking the parts of
a page that move (`PageMotion`, `PageScenery`) is described in
[motion.md](motion.md).

The styleguide renders `SiteLayout` directly:

```tsx
<SiteLayout siteName="Cornelia Hull" nav={nav}>
    <SceneryHero title="…" />…
</SiteLayout>
```

## Sections and surfaces

| Component        | Purpose                                                                                                                                                         | Main props                                                                                                                                                                                                                                                                                                                                      |
| ---------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `SceneryHero`    | Full-width theme scenery (`hero.webp` via `SceneryStage`, decorative, loaded first) with display headline and `bg-hero-cta` action.                             | `title`, `eyebrow?`, `subline?`, `action?: { label, href }`, `children?`, `level?` (h1 by default), `priority?` (true), `bleedBottom?` (false; lets the gradual bottom fade extend `10rem` below the hero behind following content)                                                                                                             |
| `SceneryStage`   | Extended + Mist panoramic backdrop layer shared by `SceneryHero`, `Gallery` and `SiteFooter`; dissolves flanks on ultrawide displays via CSS container queries. | `variant: 'hero' \| 'gallery' \| 'shoreline' \| 'quiet'`, `priority?`, `extendedFade?` (false; appends a pixel-aligned mirrored water-reflection tail beneath `hero.webp` and dissolves the whole stage to transparent `1rem` before its bottom edge via CSS `mask-image` so fractional transforms never leave a bottom hairline), `className?` |
| `SceneryImage`   | One of the theme's scenery files (`hero.webp`, `shore.webp`) with its `2424 × 756` canvas size, empty alt, lazy by default.                                     | `file`, image props such as `className`, `loading`, `fetchPriority`                                                                                                                                                                                                                                                                             |
| `Panel`          | The large rounded panel. `glass` is the frosted one over scenery; `solid` an opaque card.                                                                       | `variant?: 'glass' \| 'solid'`, `asChild?` (e.g. a `<section>`), `className` (padding is built in; override it here)                                                                                                                                                                                                                            |
| `SectionHeading` | Eyebrow, heading and lead at the top of a section.                                                                                                              | `title`, `eyebrow?`, `lead?`, `level?` (h1–h4, default 2), `size?` (type size if it should differ), `align?`, `id?`                                                                                                                                                                                                                             |
| `Eyebrow`        | Small spaced capitals above a heading, in `text-eyebrow`.                                                                                                       | `asChild?`, `className` (e.g. `text-foreground` on scenery)                                                                                                                                                                                                                                                                                     |
| `QuoteBlock`     | A short quotation in the heading font (About teaser).                                                                                                           | `children` (the quote), `cite?`, `align?: 'start' \| 'center'`                                                                                                                                                                                                                                                                                  |
| `MoreLink`       | Text link in the link colour with a trailing arrow ("View the painting →").                                                                                     | `href`, `plain?` (no arrow), anchor props                                                                                                                                                                                                                                                                                                       |
| `SiteLink`       | Inertia link for site paths, plain anchor otherwise. No styling.                                                                                                | `href`, `native?` (always a full page load), anchor props                                                                                                                                                                                                                                                                                       |

## Artwork

| Component       | Purpose                                                                                                                                                                                                                                                                                                                                                                                        | Main props                                                                                                                                                                                                                  |
| --------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `ArtworkImage`  | One artwork image, whole, lazy-loaded, with its size reserved.                                                                                                                                                                                                                                                                                                                                 | `image: ArtworkImageData`, `fit?: 'width' \| 'contain'`, `loading?`                                                                                                                                                         |
| `ArtworkCard`   | An artwork in a gallery: image, title, then whatever is known (medium and year, what can be bought). A link when `href` is given. With `photos`, a visitor can go through the piece's photographs inside the card (see "Photographs inside a tile").                                                                                                                                           | `image`, `photos?: TilePhoto[]`, `title`, `medium?`, `year?`, `original?: OriginalFlag`, `print?: PrintFlag`, `price?` (pre-formatted; for a made-to-order series, not a piece), `href?`, `surface?: 'tile' \| 'plain'`     |
| `CommerceFlags` | What can be bought of a piece, as two quiet, independent notes in plain text: "Original: $85", "Original: on hold" or "Sold" ("Original available" while the shop is off), and "Print: $15" or "Print: from $15". Either is left out when there is nothing to say. Used by `ArtworkCard` and the artwork page.                                                                                 | `original?: OriginalFlag`, `print?: PrintFlag`, `size?: 'card' \| 'page'`                                                                                                                                                   |
| `PrintPurchase` | Buying a print, behind a "Buy a print" button that opens a panel in place (Radix Collapsible: `aria-expanded`, `aria-controls`): the sizes as one choice (radio buttons; a size that cannot be bought is shown and cannot be chosen), how many, the chosen size's price, and "Add print to cart" (`AddToCart`). Stays open after a print is added. Renders nothing when no size can be bought. | `href` (where the form posts), `piece` (slug), `title`, `prints: PrintOffer[]`, `quantityMax`                                                                                                                               |
| `AddToCart`     | "Add to cart" for an original, or with `print` "Add print to cart" with a "How many" field. A form post that names the piece and the size, never a price.                                                                                                                                                                                                                                      | `href`, `piece`, `what` (for the button's full name), `print?`, `quantityMax?`                                                                                                                                              |
| `MasonryGrid`   | Masonry of whole items: 1 column below 20rem of container width, 2 up to 48rem, then 3. Each item goes to the shortest column.                                                                                                                                                                                                                                                                 | `children` (each becomes an `<li>`), list props such as `aria-label`                                                                                                                                                        |
| `FilterPills`   | One choice from a row of pills with counts ("Stones · 106"). Radio group with arrow keys, or links when every option has an `href`.                                                                                                                                                                                                                                                            | `options: { value, label, count?, href? }[]`, `label` (accessible name), `value?` + `onValueChange?` (controlled) or `defaultValue?`                                                                                        |
| `FilterMenu`    | One filter of a list as a compact icon button that opens a menu of links (Radix dropdown: arrow keys, Home, End, typing, Enter, Escape). The button is named "Collection: Stones", says the same in a tooltip, and when a filter is on it is filled and shows the choice beside the icon. In `resources/js/components/filter-menu.tsx`, shared with the studio.                                | `label`, `icon` (a lucide icon), `options: { value, label, count?, href }[]`, `value`, `allValue?` (`'all'`), `link?` (the link component; `SiteLink` on the site), `size?: 'site' \| 'studio'`, `align?: 'start' \| 'end'` |
| `CategoryCard`  | A way into the gallery: an illustration on a pebble, the category name and its count. Always a link.                                                                                                                                                                                                                                                                                           | `name`, `href`, `count?` or `countLabel?`, `illustration?` (e.g. `<ArtworkImage fit="contain" image={{ …, alt: '' }} />`), `shape?: 0–2`                                                                                    |
| `TurnItOver`    | Front and reverse of one piece: side by side from 28rem of container width, otherwise one at a time with a pair of pills to switch.                                                                                                                                                                                                                                                            | `front`, `reverse` (each `{ image, label }`), `label?` (name of the switcher)                                                                                                                                               |

`MasonryGrid` and `TurnItOver` respond to the width of their container
(Tailwind container queries), not the window, so they also fit inside a
panel column.

`MasonryGrid` places its items by script once it has measured them: each
goes, in order, to the column that is shortest so far. Reading and tab
order are the order given, which runs roughly across the rows. Items
added later (more pieces) are placed after the ones already there, which
do not move, and fade in. Before it has measured (the first render, and
HTML rendered on the server, which only the development site does), the
items stand in plain rows of the same columns. Heights are added up with
their fractions of a pixel, so places do not drift down a column. It used to be CSS
columns, and the gallery drew one list per batch of pieces; each list was
balanced on its own, which left a hole wherever one batch met the next.

### A piece's thumbnail

`<ArtworkThumbnail>` (`resources/js/components/site/artwork-thumbnail.tsx`)
is the one way a list draws a piece's picture. The server has one way to
supply it, `PublicPresenter::thumbnail()`: the artist's authored thumbnail
when the piece has one that may be shown, else the cover photograph. The
data is an `ArtworkImageData` with two optional fields, `authored` and
`mask`, so a consumer does not need to know which it was given.

| Prop        | What it does                                                                                                                                                         |
| ----------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `thumbnail` | The picture, as the server sent it.                                                                                                                                  |
| `aspect`    | The frame's proportions (`1`, `'4 / 3'`) when the place has a shape of its own. Left out, the picture keeps its own proportions, as a list has always shown a cover. |
| `fit`       | Without `aspect`: `width` (default) or `contain`, as `ArtworkImage`. With `aspect`: `cover` (default) or `contain`.                                                  |
| `position`  | With `aspect`: which part stays in view (CSS `object-position`).                                                                                                     |
| `mask`      | A mask of this place's own, or `false` for none. Left out, the piece's own.                                                                                          |
| `sizes`     | The `sizes` attribute here, when it differs from the thumbnail's own.                                                                                                |

Also `maxHeight`, `loading`, `draggable` and `className`. Used by
`ArtworkCard` (through `TilePhotoFrame` when the card has `photos`), the
home page's featured pieces and collections, and `TurnItOver` (which is
given whole photographs and passes `mask={false}`).

**Masks** are in `resources/js/lib/thumbnail/mask.ts`, shared by the site
and the studio's editor. A mask is `{ type }`; the registry `shapes` maps
each type to a CSS `clip-path`, today `ellipse` only. A new shape (a
stone's outline as a `polygon()` or `path()`) is one entry there and its
name in `App\Photos\Thumbnails\ThumbnailMask::TYPES`. `resolveMask(consumer,
own)` holds the precedence:

1. the consumer's mask, or its `false` for none;
2. the piece's own mask;
3. none.

A mask is applied where the picture is shown, with CSS. The file is the
unmasked crop, so one file serves every mask and a mask can change
without making a file again.

### Photographs inside a tile

`resources/js/components/site/tile-photos.tsx`, put together by
`ArtworkCard` when it is given `photos` (only the gallery does; related
pieces and the home page pass none, and the server sends them none).

| Part             | What it is                                                                                                                                                                                                                                           |
| ---------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `useTilePhotos`  | One tile's state: which photograph is chosen and which is on show, what has been fetched, and the drag. `useTilePhotos(first, photos)`; each tile has its own, and it lasts while the tile is on the page (more pieces loading does not disturb it). |
| `TilePhotoFrame` | The pictures, inside the card's link. The first is in the flow, whole, exactly as a card without `photos` draws it, and holds the frame's shape; another photograph is laid over it with `object-fit: cover`. The tile's size never changes.         |
| `TilePhotoDots`  | A dot for each photograph, beside the link (buttons cannot go inside a link) and laid over the foot of the frame: a group named "Photos of {title}", buttons named "Photo 2 of 4, Reverse", the chosen one `aria-current="true"` and ringed.         |

- **The first picture** is the card's `image`: the piece's authored
  thumbnail, or its cover photograph, whole (see "A piece's thumbnail").
  It holds the frame's shape. With an authored thumbnail the other
  photographs are the piece's public photographs without the one the
  thumbnail is cut from. The thumbnail's mask clips the frame, so every
  photograph cycled through is seen through it; the dots are beside the
  frame and the focus ring is on the link, so neither is clipped.
- **By pointer:** a drag sideways across the frame (mouse, pen or finger)
  of more than 10 pixels, and more sideways than up or down, goes one step:
  to the left the next, to the right the previous, round at the ends. The
  click that ends a drag does not follow the link; any other click or tap
  does. `touch-action: pan-y pinch-zoom` leaves scrolling and zooming to
  the browser. The wheel and a trackpad's sideways scroll are not used.
- **By keyboard:** the row is one stop after the card's link. Left and
  Right go round, Home and End to the first and last, and focus follows.
- **The dots** are `.photo-dots` and `.photo-dot` in `app.css`: 6 pixels to
  see, inside a button of 24 by 24; the chosen one has a 1 pixel ring 2
  pixels off. They are black in every theme because the owner asked for
  black: `--photo-dot`, set on `.photo-dots`, is the one place that colour
  is written, and `--photo-dot-halo` beside it is the thin light edge that
  keeps dot and ring visible on a dark photograph. Neither is a theme
  token. Five dots at most: with more photographs the row shows the five
  around the chosen one (the buttons keep their true numbers).
- **Loading.** Nothing but the first picture is in the page or fetched
  until a visitor shows interest in the tile: a mouse resting on it for
  150 ms, focus reaching its dots, or a drag starting. Then the next and
  the previous are fetched. A photograph that is chosen replaces the one
  on show only when it has been decoded. Each is asked for with a `sizes`
  worked out from the frame as measured and the photograph's proportions,
  so a wide photograph that has to cover a square frame gets a file large
  enough for it.
- **Motion:** the new photograph fades in over the one before (`base`);
  nothing under reduced motion ([motion.md](motion.md)).

On the server, `App\Site\PieceMedia` is the one place that answers which
photographs of a piece go where: `viewer()` (the artwork page, the share
image), `cover()` and `tile()` (a tile's sequence, first picture first).
`PublicPresenter::card()` sends the first as `image` and, when the list
asks (`cards($pieces, photos: true)`, the gallery), the rest as `photos`,
each an `App\Site\Views\TilePhoto`: `src`, `srcSet`, `width`, `height`,
`alt`, `label?`.

The gallery's three filters (collection, subject, and what can be bought)
are `FilterMenu`s beside its title, in a group named "Filter the gallery";
the purchasing one is there only while the shop is on and something can be
bought. `FilterPills` is no longer used by the gallery; it remains for the
styleguide and for a choice that should stay in view.

What can be bought is decided on the server (`App\Site\PublicPresenter`,
by `Artwork::isOriginalOnOffer()`, `PrintOption::isOnOffer()` and
`App\Shop\PrintStock`); `CommerceFlags` and `PrintPurchase` only put it
into words and controls.
