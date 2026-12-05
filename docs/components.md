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

- **Artwork is never cropped.** Images keep their own aspect ratio and carry
  `width` and `height`, so the page does not jump while they load. Scenery
  (hero, shore, cairn) may be cropped; artwork may not.
- **Details only when known.** Optional props that are left out render
  nothing: no empty labels, no "unknown".
- **Alt text is required** on artwork images (`ArtworkImageData.alt`). Use
  an empty string only for a decorative copy next to a link that already
  names the piece.
- **Phone first**, usable from 360px, with touch targets of at least 24px
  (44px for the menu button and pills). Motion is wrapped in
  `motion-safe:`; `app.css` also switches off every animation and
  transition on themed pages under `prefers-reduced-motion`.
- **Links.** Paths on this site become Inertia visits; anchors, other sites
  and `mailto:` stay plain links (`SiteLink`).

## Shared types

In `resources/js/types/site.ts`:

- `SiteNavLink`: `{ label, href, current? }`. Without `current`, a link is
  current when its path matches the page's.
- `ArtworkImageData`: `{ src, width, height, alt, srcSet?, sizes? }`. Width
  and height are the file's pixel size.
- `ArtworkStatus`: `'available' | 'on-hold' | 'sold'`.

## Page shell

| Component    | Purpose                                                                                                 | Main props                                                                                                                                                    |
| ------------ | ------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `SiteLayout` | Skip link, header, `<main id="main">`, footer. Rendered by a page inside `ThemedLayout`; adds no theme. | `siteName`, `nav`, `footerLinks?` (defaults to `nav`), `header?: 'overlay' \| 'solid'`, `footerScenery?`, `copyright?`, `homeHref?`, `notice?` (strip on top) |
| `SiteHeader` | Wordmark and main navigation; below `md` the links move into a menu sheet.                              | `siteName`, `links`, `variant?: 'overlay' \| 'solid'` (overlay lies over a hero, filled with `bg-header`), `homeHref?`                                        |
| `SiteFooter` | Theme shore with its reflection and water glints, the cairn, footer links, copyright.                   | `siteName`, `links`, `copyright?` (defaults to "© siteName"), `scenery?: 'shoreline' \| 'cairn'`                                                              |

Pages in `resources/js/pages/site/` already get `ThemedLayout` from
`resources/js/app.tsx`. Render `SiteLayout` inside the page:

```tsx
<SiteLayout siteName="Cornelia Hull" nav={nav}>
    <SceneryHero title="…" />…
</SiteLayout>
```

Use `header="overlay"` (the default) when the page starts with a
`SceneryHero`, and `header="solid"` otherwise.

## Sections and surfaces

| Component        | Purpose                                                                                                        | Main props                                                                                                             |
| ---------------- | -------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------- |
| `SceneryHero`    | Full-width theme scenery (`hero.svg`, decorative, loaded first) with the display headline.                     | `title`, `eyebrow?`, `subline?`, `action?: { label, href }`, `children?`, `level?` (h1 by default), `priority?` (true) |
| `SceneryImage`   | One of the theme's scenery files (`hero.svg`, `shore.svg`, `cairn.svg`) with its canvas size, empty alt, lazy. | `file`, image props such as `className`, `loading`, `fetchPriority`                                                    |
| `Panel`          | The large rounded panel. `glass` is the frosted one over scenery; `solid` an opaque card.                      | `variant?: 'glass' \| 'solid'`, `asChild?` (e.g. a `<section>`), `className` (padding is built in; override it here)   |
| `SectionHeading` | Eyebrow, heading and lead at the top of a section.                                                             | `title`, `eyebrow?`, `lead?`, `level?` (h1–h4, default 2), `size?` (type size if it should differ), `align?`, `id?`    |
| `Eyebrow`        | Small spaced capitals above a heading, in `text-eyebrow`.                                                      | `asChild?`, `className` (e.g. `text-foreground` on scenery)                                                            |
| `QuoteBlock`     | A short quotation in the heading font (About teaser).                                                          | `children` (the quote), `cite?`, `align?: 'start' \| 'center'`                                                         |
| `MoreLink`       | Text link in the link colour with a trailing arrow ("View the painting →").                                    | `href`, `plain?` (no arrow), anchor props                                                                              |
| `SiteLink`       | Inertia link for site paths, plain anchor otherwise. No styling.                                               | `href`, `native?` (always a full page load), anchor props                                                              |

## Artwork

| Component      | Purpose                                                                                                                             | Main props                                                                                                                               |
| -------------- | ----------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| `ArtworkImage` | One artwork image, whole, lazy-loaded, with its size reserved.                                                                      | `image: ArtworkImageData`, `fit?: 'width' \| 'contain'`, `loading?`                                                                      |
| `ArtworkCard`  | An artwork in a gallery: image, title, then whatever is known (medium and year, status badge, price). A link when `href` is given.  | `image`, `title`, `medium?`, `year?`, `status?`, `price?` (pre-formatted), `href?`, `surface?: 'tile' \| 'plain'`                        |
| `StatusBadge`  | "Available", "On hold" or "Sold".                                                                                                   | `status: ArtworkStatus`                                                                                                                  |
| `MasonryGrid`  | CSS-columns masonry of whole items: 1 column below 20rem of container width, 2 up to 48rem, then 3. No JavaScript layout.           | `children` (each becomes an `<li>`), list props such as `aria-label`                                                                     |
| `FilterPills`  | One choice from a row of pills with counts ("Stones · 106"). Radio group with arrow keys, or links when every option has an `href`. | `options: { value, label, count?, href? }[]`, `label` (accessible name), `value?` + `onValueChange?` (controlled) or `defaultValue?`     |
| `CategoryCard` | A way into the gallery: an illustration on a pebble, the category name and its count. Always a link.                                | `name`, `href`, `count?` or `countLabel?`, `illustration?` (e.g. `<ArtworkImage fit="contain" image={{ …, alt: '' }} />`), `shape?: 0–2` |
| `TurnItOver`   | Front and reverse of one piece: side by side from 28rem of container width, otherwise one at a time with a pair of pills to switch. | `front`, `reverse` (each `{ image, label }`), `label?` (name of the switcher)                                                            |

`MasonryGrid` and `TurnItOver` respond to the width of their container
(Tailwind container queries), not the window, so they also fit inside a
panel column. In CSS columns items run down one column and then the next;
reading and tab order follow the same path.
