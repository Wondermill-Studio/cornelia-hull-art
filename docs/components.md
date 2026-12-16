# Public-site components

Presentational building blocks for the public pages, in
`resources/js/components/site/` (import each from its own file, for example
`@/components/site/panel`; the folder has no index file) plus the page shell
in `resources/js/layouts/site-layout.tsx`. They take plain props, fetch
nothing and use [token utilities](theming.md) only, so they look right in
every theme.

See them at `/styleguide` (one section each) and the whole home page
assembled from them, with placeholder content, at `/styleguide/home`. Both
take `?theme={slug}` and are not served in production.

## Rules they follow

- **Artwork is never cropped by a component, with three exceptions the owner
  asked for.** Images keep their own aspect ratio and carry `width` and
  `height`, so the page does not jump while they load. Scenery
  (`hero.webp`, `shore.webp`) may be cropped or dissolved at the flanks on
  ultrawide screens; artwork may not. The first two in lists only:
  a piece's **authored thumbnail**, the part of one photograph the artist
  chose to stand for the piece (`ArtworkThumbnail`, below), which may also
  be shown through a mask; and a gallery tile's _other_ photographs,
  cycled through inside the tile, which cover the frame of its first
  picture (`ArtworkCard` with `photos`, below). The third: the two faces of
  **"Turn it over"**, each a square of one size that its photograph
  covers at its own proportions (`D-274`). A piece without an authored
  thumbnail is shown by its cover photograph, whole. Every picture on the
  artwork page and in the viewer is whole, and no source photograph is
  ever changed.
- **Details only when known.** Optional props that are left out render
  nothing: no empty labels, no "unknown".
- **Alt text is required** on artwork images (`ArtworkImageData.alt`). Use
  an empty string only for a decorative copy next to a link that already
  names the piece.
- **A photograph has three kinds of words, kept apart** (`D-241`). Its
  **label** is the artist's own working word for it ("Front", "crop 2,
  retake"): it stays in the studio and is never sent to a public page, in
  a property, in alt text or in a page's description. Its **caption** is
  optional and is the only words of a photograph's shown beside it: a
  public picture carries `caption` only when she wrote one
  (`App\Site\Views\ImageView`, `TilePhoto`). Its **description** (`alt`)
  is for people who cannot see it; without one a picture is named by the
  piece's title, and by the caption too if there is one. A view without a
  caption is named by its place: "View 2 of 4" under the artwork page's
  picture, "Photo 2 of 4" on a tile's dot. The small pictures under it
  are always named by their place ("View 2"); a caption is read out
  after it and is shown, whole, in the line under the large picture.
  "Turn it over" shows the two photographs she chose as the piece's
  front and reverse in the studio (`D-297`) and names them itself,
  "Front" and "Reverse"; her labels play no part.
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

- `SiteNavLink`: `{ label, href, current?, count? }`. Without `current`, a
  link is current when its path matches the page's. `count` is only on the
  link to the cart: how many things it holds.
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
- `TilePhoto`: `{ src, srcSet, width, height, alt, caption? }`. One of a
  tile's other photographs (`App\Site\Views\TilePhoto`); `caption` only
  when she wrote one, never her working label.

## Page shell

| Component         | Purpose                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           | Main props                                                                                                                                                                                                                                                          |
| ----------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `SiteLayout`      | Skip link, header, `<main id="main">`, footer. Rendered by a page inside `ThemedLayout`; adds no theme.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           | `siteName`, `nav`, `footerLinks?` (defaults to `nav`), `header?: 'overlay' \| 'solid'`, `footerScenery?: 'shoreline' \| 'quiet'` (defaults to `'quiet'` when `header` is `'solid'`, else `'shoreline'`), `copyright?`, `homeHref?`, `notice?` (strip on top)        |
| `SiteHeader`      | Wordmark and main navigation (`max-w-[104rem]` inner container); where every link fits on one line beside the signature it uses `SiteNav`, in a narrower window the links move into a menu sheet, so the row never wraps (`navRowFrom` picks the breakpoint, `md` to `2xl`, from the links' words, with the cart's link always counted; no measuring). While the cart holds something the narrow header also shows it as a bag with the number of things, named "Cart, 2 items", beside the menu button. Off `homeHref`, the wordmark is always an enabled `SiteLink` (`cursor-pointer`); on `homeHref` with `onBrandClickAtHome`, it renders as a `<button>` that disables (`cursor-default`) during the brief post-switch pause and restores `cursor-pointer` when reactivated. | `siteName`, `links`, `variant?: 'overlay' \| 'solid'` (overlay lies over hero scenery with `bg-header bg-header-fade backdrop-blur-header`), `homeHref?`, `onBrandClickAtHome?` (runs instead of navigating when clicking the wordmark while already on `homeHref`) |
| `SiteNav`         | Desktop main navigation bar with a feathered active-page radial glow (fades from the old link, glides to the newly selected link, and briefly blooms on arrival) and a spring-gliding, fuzzy charcoal-textured underline rail for hover and keyboard focus; keyboard focus (`:focus-visible`) also shows the site's ordinary ring. Links never wrap. Pure theme tokens; respects `prefers-reduced-motion`.                                                                                                                                                                                                                                                                                                                                                                        | `links`, `isCurrent`, `className?` (the breakpoint classes from `SiteHeader`)                                                                                                                                                                                       |
| `SiteFooter`      | Theme's painted `3.21:1` shoreline panorama (`SceneryStage`), footer links, the optional public `SiteThemePicker` dot to their right (beneath them on a phone), and copyright. Under a sparse exhibition (see "A sparse exhibition") the painting is put away and the links, the dot and the copyright line stand alone.                                                                                                                                                                                                                                                                                                                                                                                                                                                          | `siteName`, `links`, `copyright?` (defaults to "© siteName"), `scenery?: 'shoreline' \| 'quiet'` (`shoreline` for Home/Gallery; `quiet` lower-profile colophon for content pages), `themes?`, `activeTheme?`, `onSelectTheme?`                                      |
| `SiteThemePicker` | One coloured dot for the theme shown (`swatch` in `config/site.php`); pressed, it opens a pill of dots, one per theme, with a ring around the selected one. See below.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            | `themes`, `active`, `onSelect`, `className?`                                                                                                                                                                                                                        |

**The theme picker** (`SiteThemePicker`). Closed, it is one button: the
dot of the theme shown, named "Site theme: {name}. Change theme", with
`aria-expanded`. Open, the group "Site theme" holds one `aria-pressed`
button per theme. The pill is not in the flow of the page: it is placed
over it, from the dot, so opening and closing move nothing. It grows to
the right; where that would leave the window, or an ancestor that clips
(the footer), it grows to the left instead, and where neither fits it is
shifted to stay 8px inside. It closes when a theme is chosen (the active
one included), on Escape, on a press outside it, and when focus leaves
it. Keyboard: Enter or Space opens it and puts focus on the active dot;
arrows, Home and End, or Tab, move among the dots; Escape and a choice
give focus back to the button. Opening and closing are CSS transitions
on the motion tokens ([motion.md](motion.md)).

**Where the dot sits in the footer.** From `sm` up the links and the dot
share one row that does not wrap: with one line of links it is as it was
(the dot after the last link); when many links take several lines the
dot stays at their right, level with the last line, and is never left on
a line of its own. Below `sm` it sits beneath the links, centred.

**The phone menu's close button** is the header's own, not the sheet's
(`SheetContent` takes `showCloseButton={false}`): round, and ringed only
on keyboard focus. Radix gives focus to the first control in an opening
dialog that is not a link, which here is that button. Opened by a press
or a tap, the header gives focus to the menu itself instead (inside the
dialog, so focus stays trapped and Tab goes to the first link); opened
from the keyboard, to the close button, with its ring. Escape, the
button and a followed link behave as before.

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

### When something fails

Nobody is shown the framework's own error window or a blank page
(`D-163`). Three layers, each using only the tokens and parts already
here; the public ones are modelled on the "not found" page.

| Part                                                        | When                                                                                                                                                                                                                                | What it does                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| ----------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `SiteProblemNotice`, `StudioProblemNotice`                  | A visit inside the page gets no page back: the server failed, the site is away, the connection dropped, the form's token grew old, too many tries, a refusal. `lib/visit-problems.ts` listens to Inertia and chooses the words.     | A notice over the page (`role="alert"`): at the foot of the window, in the studio as far above it as the studio's other messages (clear of an editor's Save bar), so the header, the menu and a page's links back stay in reach; above those messages and under an open dialog. The page underneath and everything typed into it stay. A page that was asked for gets "Try again"; something that was sent is never sent again by the notice. It goes when she starts something else or closes it. |
| `SitePageProblem`, `StudioPageProblem`, `PageErrorBoundary` | A page fails while being drawn, or its script cannot be fetched (`app.tsx` gives the page a stand-in).                                                                                                                              | A sentence and the ways on, inside `<main>`: the header and footer, or the studio's menu, stay. "Load this page again" is a fresh page load, which she chooses. Public pages get theirs through the page transition (`fallback`, [motion.md](motion.md)); the studio's and the sign-in frame wrap the page in `PageErrorBoundary`.                                                                                                                                                                 |
| `AppErrorBoundary`                                          | Something outside every page fails (a layout).                                                                                                                                                                                      | A plain page in the colours already on the document, with "Load the page again" and "Home".                                                                                                                                                                                                                                                                                                                                                                                                        |
| `studio/unavailable`, `auth/unavailable` (pages)            | A studio address that is refused (403), missing (404) or asked for too often (429), when someone asks to open it. `App\Http\ProblemPages` chooses: the studio's frame for a person the studio would let in, else the sign-in frame. | The words for the status and the way back. Only for reading requests: anything sent is answered as before, and the notice above says it.                                                                                                                                                                                                                                                                                                                                                           |
| `resources/views/errors/*.blade.php`                        | Nothing of the application can be counted on: a server error (500), maintenance (503), and refusals outside the site's pages.                                                                                                       | Plain pages with no script, session or database, in the look the visitor's cookie names (else the configured default): the site's name, a sentence, "Try again" for a page that was being read, "Home".                                                                                                                                                                                                                                                                                            |

The words say whether something went through. "That may not have gone
through" is for an answer that never came or a server failure, where it
is not known; "that was not sent" and "nothing was changed" are for
refusals, where it is. After a form's token has grown old the refusal
brings a fresh one, so pressing the same button again works. (A current
browser says where its requests come from and is let through without the
token, so this is for the others.) In the studio a form sent after she
was signed out is answered "signed out", not with the sign-in page, which
would take the place of her page: the notice says so and offers "Sign in
again" in a new tab, so the page and her typing stay.

Where the failure belongs to one part of a page, that part says it and
the notice stays out of it: the gallery's "More pieces" (a batch that
does not come is asked for once, said beside the link, and tried again
when she chooses), and the editors' save queue.

Two hooks the studio's screens share for where the keyboard focus goes
after she has done something:

- `useReturnFocus()` (`hooks/use-return-focus.ts`): gives the focus back
  when a dialog opened by state, which has no trigger of its own, closes:
  to the control that opened it, or, when that has gone, to the first
  control of the nearest part of the page that is still there. `remember`
  goes on the dialog's `onOpenAutoFocus` and `giveBack` on its
  `onCloseAutoFocus`.
- `useActionAnswer(available)` (`hooks/use-action-answer.ts`): shows the
  studio's answer to an action where she pressed. Each action names the
  places its answer may be drawn, nearest first; `answered([...])` draws it
  at the first the page still has, gives it the focus and scrolls it into
  view only if it is not there already, and `refused()` gives the focus to
  the first field the server refused instead.

And one part the screens of a single record share: `Section`
(`components/studio/section.tsx`), a titled part of an order's or a
request's screen, a `<section>` named by its own `h2` (`id`, `title`,
`className?`).

The short messages themselves ("Saved", an undo) are drawn by `Toaster`
(`components/ui/sonner.tsx`), which the studio's frame, the account
set-up frame and the sign-in frame each mount once. The public site
mounts none: no public page has a message of that kind to show.

The styleguide renders `SiteLayout` directly:

```tsx
<SiteLayout siteName="Cornelia Hull" nav={nav}>
    <SceneryHero title="…" />…
</SiteLayout>
```

## Sections and surfaces

| Component                | Purpose                                                                                                                                                                                                                                                                                                                                                                                                       | Main props                                                                                                                                                                                                                                                                                                                                                                              |
| ------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `SceneryHero`            | Full-width theme scenery (`hero.webp` via `SceneryStage`, decorative, loaded first) with display headline and `bg-hero-cta` action. An `eyebrow` given as text with marks between phrases ("A • B • C") is a `PhraseLine`: one line where it fits, one phrase to a line without the marks where it does not, never a broken phrase.                                                                           | `title`, `eyebrow?`, `subline?`, `action?: { label, href }`, `children?`, `level?` (h1 by default), `priority?` (true), `bleedBottom?` (false; lets the gradual bottom fade extend `10rem` below the hero behind following content)                                                                                                                                                     |
| `SceneryStage`           | Extended + Mist panoramic backdrop layer shared by `SceneryHero`, `ExhibitionPage` and `SiteFooter`; dissolves flanks on ultrawide displays via CSS container queries.                                                                                                                                                                                                                                        | `variant: 'hero' \| 'shoreline' \| 'quiet'` (`hero` for Home and for the exhibition pages alike), `priority?`, `extendedFade?` (false; appends a pixel-aligned mirrored water-reflection tail beneath `hero.webp` and dissolves the whole stage to transparent `1rem` before its bottom edge via CSS `mask-image` so fractional transforms never leave a bottom hairline), `className?` |
| `SceneryImage`           | One of the theme's scenery files (`hero.webp`, `shore.webp`) with its `2424 × 756` canvas size, empty alt, lazy by default.                                                                                                                                                                                                                                                                                   | `file`, image props such as `className`, `loading`, `fetchPriority`                                                                                                                                                                                                                                                                                                                     |
| `Panel`                  | The large rounded panel. `glass` is the frosted one over scenery; `solid` an opaque card.                                                                                                                                                                                                                                                                                                                     | `variant?: 'glass' \| 'solid'`, `asChild?` (e.g. a `<section>`), `className` (padding is built in; override it here)                                                                                                                                                                                                                                                                    |
| `SectionHeading`         | Eyebrow, heading and lead at the top of a section.                                                                                                                                                                                                                                                                                                                                                            | `title`, `eyebrow?`, `lead?`, `level?` (h1–h4, default 2), `size?` (type size if it should differ), `align?`, `id?`                                                                                                                                                                                                                                                                     |
| `Eyebrow`                | Small spaced capitals above a heading, in `text-eyebrow`.                                                                                                                                                                                                                                                                                                                                                     | `asChild?`, `className` (e.g. `text-foreground` on scenery)                                                                                                                                                                                                                                                                                                                             |
| `QuoteBlock`             | A short quotation in the heading font (About teaser).                                                                                                                                                                                                                                                                                                                                                         | `children` (the quote), `cite?`, `align?: 'start' \| 'center'`                                                                                                                                                                                                                                                                                                                          |
| `PageFrame`, `PageTitle` | The frame of a plain page (Contact, a page of her own, Commissions, the cart, an order, a request, a quote, the test payment page): one centred column of reading width with the page's padding, an `<article>` named by its heading. `PageTitle` is that heading (`h1#page-title`).                                                                                                                          | `PageFrame`: `className?` (the request form of a series starts nearer the top, under its breadcrumb), article attributes such as `data-state`. `PageTitle`: `className?` (a smaller size), heading attributes                                                                                                                                                                           |
| `Breadcrumb`             | The way back up from a page ("Gallery / Stones / this piece"): a `nav` named "Breadcrumb", the pages above as links, this page as the last word, marked `aria-current`. On a piece's page and a series' page it is a line of its own, placed with `className` (`pageMeasure` of `page-measure.ts` and the page's padding); in a series' request form it sits in the page's column above the heading, `quiet`. | `crumbs: PublicLink[]`, `current`, `quiet?` (links and last word keep the line's quiet colour), `className?`                                                                                                                                                                                                                                                                            |
| `MoreLink`               | Text link in the link colour with a trailing arrow ("View the painting →").                                                                                                                                                                                                                                                                                                                                   | `href`, `plain?` (no arrow), anchor props                                                                                                                                                                                                                                                                                                                                               |
| `SiteLink`               | Inertia link for site paths, plain anchor otherwise. No styling.                                                                                                                                                                                                                                                                                                                                              | `href`, `native?` (always a full page load), anchor props                                                                                                                                                                                                                                                                                                                               |

## Exhibition

What a page that exhibits things in a grid is built from, in
`resources/js/components/exhibition/` (import from
`@/components/exhibition`). The gallery and made to order are both built
from it. They were taken out of the gallery as it stood, so the gallery
draws exactly what it drew before.

They are presentation only. A page gives them pictures, words and content
of its own; none of them takes a piece, a series, a price or a state of
sale, and none fetches or decides anything. What is said about buying is
always the page's own content, placed in a slot.

| Part                  | What it is                                                                                                                                                                                                                                                                                                                                                                                                                                                            | What a page gives it                                                                                                                                                                                                                                                                           |
| --------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `ExhibitionPage`      | The composition: the theme's scenery behind the top of the page (`PageScenery`, `SceneryStage`), and over it one frosted `Panel` that is the page's moving part (`PageMotion`) and its `<section>`, named by the title. Its children stand one under another. Never shorter than the scenery and its fade, so a short page does not end part of the way down the fade. Given `count`, it says when it shows no more than a row of things (see "A sparse exhibition"). | `titleId` (the heading's `id`), `count?` (how many things are shown now), `sparseUpTo?: { phone, tablet, desktop } \| false` (a row of the grid at each width; 2, 2, 3 by default), `children` (in turn: the header, a status line or other words, the grid, what follows it)                  |
| `ExhibitionHeader`    | The head of the panel: the title (`h1`, the largest type) with the controls at the end of its line (under it on a phone).                                                                                                                                                                                                                                                                                                                                             | `title`, `id`, `controls?` (a node)                                                                                                                                                                                                                                                            |
| `exhibitionLayout`    | What such a page says to the layout around it: the header over the scenery, where the scenery rests, and the `rise` transition in parts ([motion.md](motion.md)).                                                                                                                                                                                                                                                                                                     | `Page.layout = publicPage(exhibitionLayout)`                                                                                                                                                                                                                                                   |
| `ExhibitionControls`  | The controls region: a named group, a row that wraps, at the end of the title's line from `sm`. It has no controls of its own.                                                                                                                                                                                                                                                                                                                                        | `label` (the group's name), `children` (the gallery's three `FilterMenu`s), other `div` props such as `data-test`                                                                                                                                                                              |
| `ExhibitionStatus`    | The quiet line under the title that says what is shown, a live `status`. When a choice leaves nothing to show the page says so here and draws no grid ("No pieces match this choice.").                                                                                                                                                                                                                                                                               | `children` (the words), `action?` (a link beside them: the gallery's "Clear filters")                                                                                                                                                                                                          |
| `ExhibitionEmpty`     | An exhibition with nothing in it at all: one sentence at lead size, a `status`, and under it one or two quiet links to somewhere that has something. In place of the status line and the grid; words only, no picture or sign, with some room kept under it. Used by made to order with no series on the site and by the gallery of a site with no piece on it.                                                                                                       | The sentence (children); `links` (each a label and an address), none when left out. The page gives `ExhibitionPage` a `count` of 0.                                                                                                                                                            |
| `ExhibitionGrid`      | The tiles: `MasonryGrid` (below: its columns, its places, and tiles added later fading in), with the grid alone fading in when the same exhibition is shown again with other things in it. Where two tiles share a phone's width, their titles take a quieter step (`text-h5`); no title is ever cut short.                                                                                                                                                           | `children` (each becomes a list item), `columns?: 1 \| 2 \| 3` (the most columns; fewer than 3 when there are fewer things than that), `roomy?` (one column on a phone, for tiles with sentences in them), `refreshed?`, `ref?` (the element around the list), list props such as `aria-label` |
| `exhibitionTileSizes` | The `sizes` of a tile's picture in an `ExhibitionGrid` inside an `ExhibitionPage`: the width it is really drawn at, from the page's and panel's padding, the grid's columns and the tile's padding, and no wider than the panel's 88rem allows (386 pixels from a 1552-pixel window up). `roomyExhibitionTileSizes` is the same for a `roomy` grid. Change them with any of those.                                                                                    | `image={{ ...image, sizes: exhibitionTileSizes }}`                                                                                                                                                                                                                                             |
| `ExhibitionTile`      | One thing exhibited: its picture, whole, at its own proportions, on a tile; its title; a quiet line beside the title; and a region under the title for whatever the page says of it. The whole tile is one link. With `photos`, the photographs are gone through inside it (below).                                                                                                                                                                                   | `image`, `title`, `href?`, `detail?` (a node beside the title), `children?` (the region under the title: no controls, it is inside the link), `photos?: TilePhoto[]`, `mask?`, `draggableImage?`, `surface?: 'tile' \| 'plain'`, `loading?`, `className?`                                      |
| `tile-photos.tsx`     | `useTilePhotos`, `TilePhotoFrame` and `TilePhotoDots`: the photographs inside a tile (see "Photographs inside a tile"). `ExhibitionTile` puts them together.                                                                                                                                                                                                                                                                                                          | Nothing directly: a page gives `photos` to the tile.                                                                                                                                                                                                                                           |

The picture itself is drawn by `ArtworkThumbnail` and `ArtworkImage`
(below), which stay where they were: the home page and "Turn it over" use
them too. A tile's picture may carry a `mask`; a page may also give one,
or `false` for none.

**What stays with the page.** Its data and types as the server sends
them, its addresses, loading and history, where focus goes, its words,
and everything about buying. The two pages are not given one data model:

- The gallery (`pages/site/gallery.tsx`) keeps its filters by collection,
  subject and what can be bought, its batches and "More pieces", the
  status line's words, and `ArtworkCard`, which says of a `PieceCard` what
  a tile should: medium and year as `detail`, `CommerceFlags` (original
  and prints) as the tile's children. Authored thumbnails and their masks
  come with the picture from the server.
- Made to order (`pages/site/made-to-order.tsx`) keeps its series, their
  prices and photographs, its sentence under the title, and what a tile
  says of a series: her summary, if any, and `SeriesPrice`. It has no
  controls. See "The made-to-order list" below.

**Without the words** (`D-303`). A list that passes `labelsHidden`
(`true` or `false`; the gallery does) can put the words under its pieces
away:

- `ArtworkLabelsToggle` stands beside the filters, outside their group: 44
  pixels, the filters' two looks, `aria-pressed`, and a tooltip with what
  pressing it does. `lib/artwork-labels.ts` holds the answer for the whole
  visit, so it is the same across filters, more pieces and coming back from
  a piece; it is written to `localStorage` only when the toggle is pressed,
  and removed when it is released.
- The picture keeps its size; the tile is shorter and the grid closes up.
  The words stay in the tile's link, unseen, so its name does not change.
- `TilePlacard` is the "i" in the picture's corner (`.photo-info`, the
  dots' tokens) and the card it opens, with exactly what the tile would
  have said and nothing fetched. It is beside the link and outside the
  frame that photographs are dragged across. A clear sheet under the open
  card takes the press that closes it, so that press neither opens a piece
  nor turns a photograph; a press on another piece's "i" opens that one.
  Escape, and Tab past its "Close", give the focus back.

**Another exhibition** would be composed the same way, with its own page
and server data:

```tsx
export default function Somewhere({ things }: Props) {
    return (
        <ExhibitionPage titleId="somewhere-title">
            <ExhibitionHeader title="Somewhere" id="somewhere-title" />
            <ExhibitionStatus>{things.length} things</ExhibitionStatus>
            <ExhibitionGrid aria-label="Things">
                {things.map((thing) => (
                    <ExhibitionTile
                        key={thing.slug}
                        href={thing.href}
                        title={thing.title}
                        image={{ ...thing.image, sizes: exhibitionTileSizes }}
                        photos={thing.photos}
                    >
                        {/* what this page says of a thing */}
                    </ExhibitionTile>
                ))}
            </ExhibitionGrid>
        </ExhibitionPage>
    );
}

Somewhere.layout = publicPage(exhibitionLayout);
```

Auctions are an anticipated third consumer: a lot's bid, state and
countdown would be that page's own content in the tile's `children` (and
`detail`), and its filters its own controls in `ExhibitionControls`,
given to `ExhibitionHeader`.
Nothing for auctions is built, and nothing here was shaped for them beyond
keeping those two regions the page's.

### A sparse exhibition

With no more than a row of things an exhibition ends soon after the
scenery at its head does, and the footer's own painting would begin
straight under it: two shorelines, one on top of the other (audit, AU-41).
The shared composition deals with it by count, not by measuring anything:

- **The page says how much it shows.** `ExhibitionPage` takes `count`
  (the gallery's pieces on the page; made to order's series; 0 for an
  exhibition with nothing in it) and `sparseUpTo`: how many things are
  one row of its grid on a phone (below `sm`), on a tablet (from `sm`)
  and wider (from `lg`). Left out, that is `ExhibitionGrid` as it comes
  (2, 2, 3), which is the gallery; made to order, whose grid is `roomy`,
  gives 1, 2, 3; `false` switches it off. The page's root then carries
  `data-exhibition-sparse` with the widths at which `count` is a row or
  less (`phone tablet desktop`, `desktop`, or no attribute). Without
  `count` it says nothing.
- **The footer reads it in CSS.** `SiteFooter` stays where it is in the
  layout and is told nothing by script. The custom variant
  `sparse-exhibition` in `app.css` (`:root:has([data-exhibition-sparse~=…])
  &` inside the media query of each width) lets it put the painting away
  (`opacity-0`) and stand only as tall as its links, the theme dot and
  the copyright line need.
- **Why a row.** Measured on the gallery and on made to order at 390,
  768, 1366 and 1920 pixels in two themes, with the painting kept: with
  a row or less, the footer's painting began within a tenth of a window
  of the end of the header's fade. With two rows, on a tablet and a
  desktop, there was a quarter of a window or more between them, which
  reads as one page with two paintings. Two cases keep the painting
  though the measure is small: four to six pieces in a 1920-pixel window
  (an eighth to a quarter of a window), and three or four on a phone,
  where the footer's painting is a faint band behind the links and did
  not read as a second shoreline. The owner started the threshold at
  six; one row is where the pictures put it.
- **It follows what is shown.** The mark is worked out from `count` at
  each render, so a filter that leaves two pieces puts the painting away
  and clearing it brings the painting back. Only then does the footer
  move gradually (`min-height` and the painting's opacity, over
  `duration-slow`): an exhibition made anew by a filter, in a frame that
  had already arrived (`useArrivedEarlier`), also carries
  `data-exhibition-changed`, which is what turns the transitions on
  (`changed-exhibition`). A page that arrives, by
  address or by a link, finds the footer already as it should be. A page
  on its way out says nothing (`useIsLeavingPage`), so the page taking
  its place has its own footer at once. Reduced motion needs nothing
  more: the site's rule stops every transition.
- **What never changes.** The footer and everything in it stay in the
  page (nothing is taken out and put back, so the keyboard's place in it
  is kept), and its links, the theme dot and the copyright line are
  always shown. Pages that are not exhibitions carry no mark, so their
  footers, `shoreline` or `quiet`, are as the layout has them whatever
  their length. A browser without `:has()` keeps the painting.

`public-exhibition-footer.spec.ts` checks each of these on the gallery,
and `shop-series-list.spec.ts` on made to order.

### The made-to-order list

`pages/site/made-to-order.tsx`: the gallery's companion. The same scenery,
panel, entrance (`exhibitionLayout`), title type, grid and tiles; a
series' photographs are gone through inside its tile exactly as a piece's
are (dots, drag, keys, the sweep, the other photographs covering the
first one's frame, nothing picked up by the browser's drag).

- **Words.** One sentence under the title says what made to order means
  ("Pieces Cornelia makes by hand, one at a time, when you ask for one."),
  so no tile carries a "made to order" label. There is no count and no
  status line.
- **A tile** is an `ExhibitionTile`: the series' first photograph, whole,
  its title, then her summary if she wrote one, then `SeriesPrice`
  (`components/site/series-price.tsx`): "From $85" or "$85" in the manner
  of `CommerceFlags`, the amount alone standing out; nothing while the
  shop is off. A series has no stock and no "sold", so no state is
  flagged. A series whose pieces are asked for and quoted, not put in a
  cart, says so in the same quiet line: "From $30 · by request", or
  "Price by request" when she gave no price (the card's `byRequest`,
  sent only while the shop is on). One bought directly says nothing
  more. The note is the page's, through `SeriesPrice`; the shared tile
  knows nothing of it. How long one takes is said on the series' page.
- **Columns.** The grid is `roomy`: one series to a row on a phone,
  because a tile carries a sentence and a price under its picture; two
  from 28rem of grid (a window of about 506 pixels), three from 48rem.
  The gallery, whose tiles carry a name and a line, has two from a
  360-pixel phone.
- **Photographs.** The server sends a series card's `photos` when the list
  asks (`PublicPresenter::seriesCard($series, photos: true)`), as
  `TilePhoto`s through `PieceMedia::tile()`: every public photograph of
  the series after the first, in her order, whichever style it shows. The
  list chooses no style, so this is the series' page with none chosen.
  Which photograph shows which style is still decided only on that page
  (`seriesImages()`). A series has no authored thumbnail and no mask.
- **Fewer series than columns.** With one series (from `lg`) or two (from
  `xl`) the tiles stand beside the title and the sentence, not under
  them, and the grid has as many columns as there are series
  (`columns`): one tile is half the panel, two share two thirds of it.
  Narrower, and from three series on, the grid is under the words as the
  gallery's is. The `sizes` of the pictures in the two small cases are the
  page's own (`fewSizes`).
- **The footer.** The page gives `ExhibitionPage` its number of series
  and what a row of them is (one on a phone, two on a tablet, three
  wider), so a list of one row or less has the plain footer (see "A
  sparse exhibition").
- **No filters.** With a handful of series there is nothing to filter.
  When there is, they are an `ExhibitionControls` given to the header's
  `controls`, as the gallery's are, with no change to the layout (from
  three series on, the title's line is free for them).
- **Empty.** While made to order is offered (Site settings, D-242) and
  no series is on the site, the address is still answered (D-234): the
  panel holds the title, the page's sentence and an `ExhibitionEmpty`,
  "Nothing is being made to order just now.", with "Go to the gallery"
  and, as the server says (`elsewhere`), "Ask for a commission" while
  requests are taken or else "Write to Cornelia" when Contact is on the
  site. The menu and the sitemap do not lead there and the page is
  `noindex`. While made to order is switched off the address is "not
  found" (`MadeToOrderController`).

## Artwork

| Component         | Purpose                                                                                                                                                                                                                                                                                                                                                                                                                           | Main props                                                                                                                                                                                                                                                                          |
| ----------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `ArtworkImage`    | One artwork image, whole, lazy-loaded, with its size reserved.                                                                                                                                                                                                                                                                                                                                                                    | `image: ArtworkImageData`, `fit?: 'width' \| 'contain'`, `loading?`                                                                                                                                                                                                                 |
| `ArtworkCard`     | An artwork in a list: an `ExhibitionTile` (see "Exhibition") given what is known of a piece: its picture, title, medium and year beside the title, and what can be bought (`CommerceFlags`) under it. A link when `href` is given. With `photos`, a visitor can go through the piece's photographs inside the card (see "Photographs inside a tile"). Used by the gallery, related pieces on the artwork page and the styleguide. | `image`, `photos?: TilePhoto[]`, `draggableImage?: boolean` (`false` in the gallery: the browser's own drag does not pick the picture up), `title`, `medium?`, `year?`, `original?: OriginalFlag`, `print?: PrintFlag`, `href?`, `surface?: 'tile' \| 'plain'`, `mask?`, `loading?` |
| `ArtworkViewer`   | The artwork page's picture: one view of the piece, whole, a choice of views, and "Zoom in"; a drag or swipe across it goes to the next or previous view. See "The artwork page's picture". Also on a made-to-order series' page.                                                                                                                                                                                                  |
| `CommerceFlags`   | What can be bought of a piece, as two quiet, independent notes in plain text: "Original: $85", "Original: on hold" or "Sold" ("Original available" while the shop is off), and "Print: $15" or "Print: from $15". Either is left out when there is nothing to say. Used by `ArtworkCard` and the artwork page.                                                                                                                    | `original?: OriginalFlag`, `print?: PrintFlag`, `size?: 'card' \| 'page'`                                                                                                                                                                                                           |
| `PrintPurchase`   | Buying a print, behind a "Buy a print" button that opens a panel in place (Radix Collapsible: `aria-expanded`, `aria-controls`): the sizes as one choice (radio buttons; a size that cannot be bought is shown and cannot be chosen), how many, the chosen size's price, and "Add print to cart" (`AddToCart`). Stays open after a print is added; opens for a refused number. Renders nothing when no size can be bought.        | `href` (where the form posts), `piece` (slug), `title`, `prints: PrintOffer[]`, `quantityMax`, `quantityError?`                                                                                                                                                                     |
| `AddToCart`       | "Add to cart" for an original, or with `print` "Add print to cart" with a "How many" field. A form post that names the piece and the size, never a price. While it is sent the button says "Adding…" at the same width (`BusyLabel`); with `print`, a refusal about how many is said at that field.                                                                                                                               | `href`, `piece`, `what` (for the button's full name), `print?`, `quantityMax?`, `quantityError?`                                                                                                                                                                                    |
| `MasonryGrid`     | Masonry of whole items: 1 column below 18.75rem of container width (28rem with `roomy`), 2 up to 48rem, then 3. Each item goes to the shortest column.                                                                                                                                                                                                                                                                            | `children` (each becomes an `<li>`), `columns?: 1 \| 2 \| 3` (the most columns, 3 by default), `roomy?` (the second column from 28rem, not 18.75rem), list props such as `aria-label`                                                                                               |
| `FilterPills`     | One choice from a row of pills with counts ("Stones · 106"). Radio group with arrow keys, or links when every option has an `href`.                                                                                                                                                                                                                                                                                               | `options: { value, label, count?, href? }[]`, `label` (accessible name), `value?` + `onValueChange?` (controlled) or `defaultValue?`                                                                                                                                                |
| `FilterMenu`      | One filter of a list as a compact icon button that opens a menu of links (Radix dropdown: arrow keys, Home, End, typing, Enter, Escape). The button is named "Collection: Stones", says the same in a tooltip, and when a filter is on it is filled and shows the choice beside the icon. In `resources/js/components/filter-menu.tsx`, shared with the studio.                                                                   | `label`, `icon` (a lucide icon), `options: { value, label, count?, href }[]`, `value`, `allValue?` (`'all'`), `link?` (the link component; `SiteLink` on the site), `size?: 'site' \| 'studio'`, `align?: 'start' \| 'end'`                                                         |
| `CategoryCard`    | A way into the gallery: an illustration on a pebble, the category name and its count. Always a link.                                                                                                                                                                                                                                                                                                                              | `name`, `href`, `count?` or `countLabel?`, `illustration?` (e.g. `<ArtworkImage fit="contain" image={{ …, alt: '' }} />`), `shape?: 0–2`                                                                                                                                            |
| `CollectionCards` | The home page's collections as `CategoryCard`s, any number of them, in centred rows (`D-305`): `collectionsAcross()` says how many lie side by side, and the pictures' `sizes` follow from it.                                                                                                                                                                                                                                    |
| `FeaturedPieces`  | The home page's featured pieces in the frosted panel, one at a time, chosen by the visitor with a small picker: see "The featured pieces".                                                                                                                                                                                                                                                                                        | `pieces: FeaturedPieceData[]` (a `PieceCard` with `picture`), `eyebrow?` ("Featured"), `id?` (of the section's name)                                                                                                                                                                |
| `TurnItOver`      | Front and reverse of one piece, each in a square of one size that its photograph covers (`D-274`): side by side from 28rem of container width, each with its name under it, otherwise one at a time with a pair of pills to switch.                                                                                                                                                                                               | `front`, `reverse` (each `{ image, label }`), `label?` (name of the switcher) A face with an `href` is a link to the piece at that photograph (`D-305`).                                                                                                                            |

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

| Prop        | What it does                                                                                                                                                                                                                                                                                                               |
| ----------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `thumbnail` | The picture, as the server sent it.                                                                                                                                                                                                                                                                                        |
| `aspect`    | The frame's proportions (`1`, `'4 / 3'`) when the place has a shape of its own. Left out, the picture keeps its own proportions, as a list has always shown a cover. Covering a frame narrower than itself, a picture is drawn wider than the frame, so its `sizes` is widened by as much and the file chosen stays sharp. |
| `fit`       | Without `aspect`: `width` (default) or `contain`, as `ArtworkImage`. With `aspect`: `cover` (default) or `contain`.                                                                                                                                                                                                        |
| `position`  | With `aspect`: which part stays in view (CSS `object-position`).                                                                                                                                                                                                                                                           |
| `mask`      | A mask of this place's own, or `false` for none. Left out, the piece's own.                                                                                                                                                                                                                                                |
| `sizes`     | The `sizes` attribute here, when it differs from the thumbnail's own.                                                                                                                                                                                                                                                      |

Also `maxHeight`, `loading`, `draggable` and `className`. Used by
`ExhibitionTile` (through `TilePhotoFrame` when the tile has `photos`), the
home page's collections, the picker of its featured pieces (the picture
shown large there is the cover photograph, whole, never the thumbnail),
and `TurnItOver` (which is given whole photographs and passes
`mask={false}`).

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

### The featured pieces

`<FeaturedPieces>` (`resources/js/components/site/featured-pieces.tsx`),
used by the home page and by the sample at `/styleguide/home`. It shows
one featured piece at a time; a visitor chooses which. Nothing rotates by
itself.

- **Composition:** from `lg`, the words on the left and the picture on
  the right, and the picker in the section's lower left corner; narrower,
  the picker above the picture and the words under it (below). The words are, from the top: "Featured" (the section's name),
  the chosen piece's title (the `h2`), its description, what can be bought
  of it (`CommerceFlags`, as in the gallery) and "View the piece". The
  picture is a link to the piece too.
    - From `lg` the section is a grid of twelve columns and two rows: the
      words in five columns of the first row, beginning level with the top
      of the stage; the picker in the same five columns of the second row,
      its underline ending level with the foot of the stage; the stage in
      the other seven columns, across both rows. The room between the words
      and the picker is whatever the description leaves, never less than the
      grid's gap, so they cannot meet. If the longest description makes the
      column taller than the stage (a narrow window), the stage is centred
      beside it.
    - Narrower than `lg` there is one column (the owner's choice, `AU-42`,
      `D-259`): "Featured", the picker, the picture, then the shown piece's
      words, so that the picker and the picture are seen together. The
      stage takes the shown piece's own proportions, never flatter than
      4:3 nor taller than the desktop stage would be, and only the shown
      piece's words take room: the section is as tall as that piece needs,
      and the picker, above it all, never moves.
    - The words' column is five twelfths (it was four) so that a description
      is set at some 27 to 63 characters a line between 1024 pixels and the
      widest; the description is never wider than `max-w-prose`.
    - With one piece there is no picker, and the words are centred beside
      the picture as they were.
- **Order in the page is the order seen, at either width.** From `lg`:
  the section's name, the shown piece's words and link, the picker, the
  picture; Tab goes "View the piece", the picker, the picture. Narrower:
  the name, the picker, the picture, the words; Tab goes the picker, the
  picture, "View the piece". No CSS `order` is used. The words come before
  the picker in one and after the picture in the other, so they are
  written twice: every piece's words in the desktop column
  (`max-lg:hidden`) and the shown piece's under the picture
  (`lg:hidden`). The copy not displayed is neither read nor reached.
- **Which pieces** is the server's decision, `PublicCatalog::featured()`:
  the public pieces marked "Featured on homepage" in the studio, in the
  default order (`D-083`), at most `PublicCatalog::FEATURED_LIMIT` (6).
  While none is marked, the `FEATURED_FALLBACK` (3) most recently
  published stand in. With no public piece the section is absent.
  `HomeController` sends each as a card with `picture`, the cover
  photograph (`PublicPresenter::cover()`, so a thumbnail's source she left
  out is honoured); `image` stays what every list gets, her authored
  thumbnail if any.
- **The picker** is there with two pieces or more; with one there is no
  control at all. A group named "Featured pieces" of buttons 44 pixels
  square (56 from `xl`, with a picture of 48 pixels in place of 36), each
  a small `ArtworkThumbnail` of the piece (whole, with its mask) and named
  "Title, 2 of 4". The chosen one has
  `aria-current="true"`, full strength and a line under it in
  `foreground`; the others are dimmed. Six fit one row from 360 pixels,
  and in the words' column at every width from `lg`; narrower than 360,
  the row wraps. Its place is the same whichever piece is shown. It is deliberately not the gallery's dots,
  which mean "photographs of this piece".
- **By keyboard** the picker is one stop: Left and Right go round, Home
  and End to the ends, and focus follows. After a change a polite live
  region says "Showing Title, 2 of 4"; focus is never moved for the
  visitor.
- **From `lg` nothing jumps.** The picture's stage is as tall as the
  tallest of the featured pieces needs at the current width, and never
  more than 34rem, 72% of the screen's height, or the pictures' own
  height; each picture is drawn whole inside it, centred, never enlarged
  (the stage is a size container and the picture is sized in `cqw` and
  `cqh`). Every piece's words are laid out in the same grid cell, the
  shown piece's alone visible (the others `visibility: hidden`, so out of
  reading and tab order), so the cell is as tall as the longest. The
  section keeps one size whichever piece is shown.
- **Loading.** Only the first piece's picture is in the page at first.
  The next one is fetched when the browser is idle, any other when its
  button is pointed at or focused. A chosen piece replaces the one on
  show, words and picture in the same frame, once its picture is decoded.
- **Motion:** the picture fades in while the one before fades out, and
  the words fade in rising `--motion-distance-sm` (`base`, `standard`);
  nothing under reduced motion, where the one before is not kept either
  ([motion.md](motion.md)).
- **Narrower, a change of height is put in order** so that no picture is
  ever cut by a moving edge and nothing jumps. The picture and the words
  under it are one box (`featured-view`). When a piece is chosen it is put
  in the page and its height read before the first frame; then:
    - **taller:** the old words go and the box eases to its new height
      (`slow`); the pictures cross-fade meanwhile if the new one already
      fits in the box as it was, else once the box has grown; then the
      words rise (`base`);
    - **shorter:** the pictures cross-fade first, the old one kept in the
      place it had; then the box eases up (`slow`) as the words rise;
    - **as tall:** as from `lg`.
      What follows the section moves with the box's edge. The height is
      Motion's `animate` (`motionAnimate`, timed by `readMotionTokens`), the
      fades the CSS ones above with a delay; while the box eases it clips, and
      only what is not yet shown ever overflows it. A choice made in the
      middle starts from the height of that moment, and the picture still
      seen stays the one going. Under reduced motion, or before the animation
      code has arrived, the section takes its new height at once.
- Not built: rotation by a timer, swiping across the picture, an order of
  its own for the featured pieces.

### The artwork page's picture

`resources/js/components/site/artwork-viewer.tsx` (`ArtworkViewer`), on
the artwork page and a made-to-order series' page.

- **Whole, always.** Each view is shown whole at its own proportions, no
  wider than the photograph itself and no taller than 70% of the window.
  The frame takes the shape of the view on show.
- **Another view** by its small picture (a radio group: Tab reaches the
  chosen one; the arrow keys, Home and End choose), or **by a drag or
  swipe sideways across the picture** (`D-300`). The drag is the gallery
  tile's, from the same code (`useTilePhotos`, see "Photographs inside a
  tile"): the same 10 pixels before it is a drag, the same three tenths
  of the frame's width or a flick to keep it, the same sweep
  (`.photo-reveal`, `photoReveal`). The view coming in lies over the
  whole frame on the frame's own ground, and the frame's height goes
  from the one shape to the other as far as the view has crossed
  (`--viewer-from`, `--viewer-to`, `--photo-reveal`), so nothing jumps
  when it is in. With reduced motion the view changes at once.
- **Zoom.** "Zoom in" is a link to the largest file, and with scripts
  opens it in a dialog at full size, to be scrolled around. A press on
  the picture does the same; the press that ends a drag does not. The
  link is the control with a name: the picture is not a second stop for
  the keyboard.
- **Leaving the zoom.** Escape, "Close", or a press or tap anywhere else,
  the picture included (`D-303`). Not the end of a drag or a swipe (more
  than 10 pixels), a press on a scroll bar, or the second half of a double
  click. The browser's own drag cannot pick the picture up.
- **In the zoom view**, with more than one view: Left and Right go to the
  previous and next view (round the ends), wherever the focus is; the
  dialog's title says which, and is read out. Shift with Left or Right
  moves the picture sideways instead; up and down scroll as before. A
  finger pans the picture; a swipe sideways that began with the picture
  already at that edge (or with nothing to pan) is the next or previous
  view. Each view opens on its middle.

### Photographs inside a tile

`resources/js/components/exhibition/tile-photos.tsx`, put together by
`ExhibitionTile` when it is given `photos` (through `ArtworkCard`, only
the gallery does; related pieces and the home page pass none, and the
server sends them none).

| Part             | What it is                                                                                                                                                                                                                                                               |
| ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `useTilePhotos`  | One tile's state: which photograph is chosen, which is on show and which is coming in, what has been fetched, and the drag. `useTilePhotos(first, photos)`; each tile has its own, and it lasts while the tile is on the page (more pieces loading does not disturb it). |
| `TilePhotoFrame` | The pictures, inside the card's link. The first is in the flow, whole, exactly as a card without `photos` draws it, and holds the frame's shape; another photograph is laid over it with `object-fit: cover`. The tile's size never changes.                             |
| `TilePhotoDots`  | A dot for each photograph, beside the link (buttons cannot go inside a link) and laid over the foot of the frame: a group named "Photos of {title}", buttons named "Photo 2 of 4, Reverse", the chosen one `aria-current="true"` and ringed.                             |

- **The first picture** is the card's `image`: the piece's authored
  thumbnail, or its cover photograph, whole (see "A piece's thumbnail").
  It holds the frame's shape. With an authored thumbnail the other
  photographs are the piece's public photographs without the one the
  thumbnail is cut from. The thumbnail's mask clips the frame, so every
  photograph cycled through is seen through it; the dots are beside the
  frame and the focus ring is on the link, so neither is clipped.
- **By pointer:** a movement sideways across the frame (mouse, pen or
  finger) of more than 10 pixels, and more sideways than up or down, is a
  drag. From then on the neighbouring photograph is drawn in over the one
  on show as far as the pointer has gone: to the left the next, from the
  right edge; to the right the previous, from the left edge; round at the
  ends. Going back through where the drag began changes the neighbour.
  Let go three tenths of the frame's width or more from where it began,
  or flicked that way, the drag is kept: the dot changes then, and the
  photograph finishes coming in. Let go sooner, flicked back, cancelled
  by the browser, or with the page hidden meanwhile, it is undone: the
  photograph on show comes back. One step for a drag, however long. The
  click that ends a drag does not follow the link, kept or undone; any
  other click or tap does. `touch-action: pan-y pinch-zoom` leaves
  scrolling and zooming to the browser. The wheel and a trackpad's
  sideways scroll are not used.
- **By keyboard:** the row is one stop after the card's link. Left and
  Right go round, Home and End to the first and last, and focus follows.
  A key or a dot sweeps its photograph in the same way: a step comes from
  the side it goes to (round the ends too), a dot's photograph from the
  right if it is later than the one on show and from the left if earlier.
- **Not picked up.** No picture in the frame, and not the card's link,
  can be carried off by the browser's own drag. The gallery asks the same
  of its tiles with one photograph (`draggableImage={false}` on
  `ArtworkCard`); cards elsewhere, the artwork page and every other
  picture are as the browser has them.
- **A drag is not a click, with one photograph too.** On a tile that asks
  not to be picked up and has one photograph, a pointer that goes down on
  the picture and travels sideways more than the same 10 pixels does not
  follow the link when it is let go (`useDragIsNotAClick`). Nothing is
  drawn and nothing said; any other click, a tap and the keyboard open
  the piece as ever.
- **The dots** are `.photo-dots` and `.photo-dot` in `app.css`: 7 pixels to
  see, inside a button of 24 by 24; the chosen one is nearly solid with a
  ring 3 pixels off. Their colour is the theme's (`--indicator` and its
  three companions, `D-303`): light with its hue in a light theme, dark
  with it in the dark one, a little of the photograph showing through. A
  fine edge of the opposite lightness keeps them visible on any
  photograph, whose lightness does not follow the theme. Keyboard focus is
  a ring in the same colours, not the theme's ring colour. Five dots at most: with more photographs the row shows the five
  around the chosen one (the buttons keep their true numbers).
- **Loading.** Nothing but the first picture is in the page or fetched
  until a visitor shows interest in the tile: a mouse resting on it for
  150 ms, focus reaching its dots, or a drag starting. Then the next and
  the previous are fetched. A photograph is put in the frame only when it
  has been decoded. A drag that begins before its neighbour has arrived
  (a finger, which rests on nothing first) leaves the photograph on show
  as it is; the neighbour joins the drag when it arrives, coming up to
  the pointer in a moment and not all at once. Let go far enough before
  then, the dot changes and the photograph is swept in when it can be
  drawn. One that cannot be fetched is never shown: the photograph on
  show stays and its dot is the chosen one again. Each is asked for with
  a `sizes` worked out from the frame as measured and the photograph's
  proportions, so a wide photograph that has to cover a square frame gets
  a file large enough for it.
- **In the frame:** at rest, the first picture and, when another is on
  show, that one over it. During a drag or a sweep, one more: the
  photograph coming in, which becomes the one on show when it is in (the
  same element). Each keeps its own fitting: the first whole, the others
  covering. The mask of an authored thumbnail clips the frame, so the
  sweep happens inside its shape.
- **Motion:** a sweep with a feathered edge, by `photoReveal`
  ([motion.md](motion.md), "A reveal that follows a drag"); no sweep
  under reduced motion, where a photograph changes at once.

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
