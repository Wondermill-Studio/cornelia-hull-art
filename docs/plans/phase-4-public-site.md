# Phase 4 plan: the public site (first part)

Written 5 December 2026 under the owner's authorisation to build the
established public pages locally before Phase 3 is accepted (`D-124`). It
is deliberately short. It covers only what that authorisation names; the
rest of Phase 4 in the [brief](../project-brief.md#7-phases-and-acceptance-criteria)
waits for its own approval.

## 1. Scope

| In, now                                                  | Phase 4, but not yet authorised           | Never in Phase 4         |
| -------------------------------------------------------- | ----------------------------------------- | ------------------------ |
| Home page from site settings and the catalog             | Contact page and inquiry forms            | Cart, checkout, payments |
| Gallery with collection and subject filters              | "Ask about this piece"                    | Auctions                 |
| Artwork page with a view selector and zoom               | The home-to-gallery scene transition      | 3D viewers               |
| About, from the stored page                              | Share images, sitemap, search-engine work | Made to order            |
| Other published pages at their own addresses             |                                           |                          |
| Responsive, accessibility and browser coverage for these |                                           |                          |

Price, "Buy" and print prices are **shown as information only where the
studio has recorded them**; nothing can be bought. Whether to show prices
at all before the shop exists is question 1 below.

## 2. What it is built from

Nothing new is designed. The boards approved in Phase 2 (`D-059`) are the
visual reference, and the parts already exist in `resources/js/components/site`
and are shown at `/styleguide`: header, scenery hero, panel, category
card, filter pills, masonry grid, artwork card and image, "Turn it over",
quote block, footer. `/styleguide/home` is the home page with sample data;
the real home page is the same composition with real data.

The active theme comes from site settings (`Themes::active()`), as do the
headline, the home text and the subjects.

## 3. The publication boundary

One rule, enforced in one place on the server, and tested from outside:

- A piece is public when it is published and not in the trash. The
  existing `published` scope is the only way public controllers read
  pieces, pages and subjects.
- A photograph is public only as decided by `PhotoPublisher` (Phase 3,
  package 6). Public pages use only the addresses it publishes. They never
  link to a studio route, a source file or a private derivative.
- Staged edits of a published piece are never shown. The public page shows
  the last published state.
- Private fields never leave the server: the private note, source
  references, original file names, checksums, who edited what, lock
  versions. Each public page is given a purpose-built list of fields, not
  a model.
- A draft, archived or trashed piece, a page that is not published, and an
  unknown address all answer the same "not found".

## 4. Pages

| Address                           | Shows                                                                                                                                                                                                                                                                                                                       |
| --------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `/`                               | Hero with the headline and "Enter the gallery"; featured pieces; the three collections with live counts of published pieces; "Turn it over" for a piece whose front and reverse are chosen in the studio, a different one at each view (`D-297`; first built for a featured piece that has a reverse); About teaser; footer |
| `/gallery`                        | Every published piece in the studio's default order, as a masonry grid; filter pills for collection and subject                                                                                                                                                                                                             |
| `/gallery?collection=…&subject=…` | The same, filtered. Filters are links with real addresses, so they work without scripts, can be shared and can be gone back from                                                                                                                                                                                            |
| `/artwork/{slug}`                 | The piece whole; a view selector over its photographs by label; zoom to the largest size; the details that are known; availability; prints if any; related pieces from the same collection                                                                                                                                  |
| `/about`, `/{page}`               | A published page's rich text, rendered by the existing renderer                                                                                                                                                                                                                                                             |

Details:

- **Never cropped.** Every image is shown at its own shape. Width and
  height are in the markup, so nothing jumps as images load.
- **Images.** `srcset` over the three published sizes; lazy loading below
  the fold; the home hero and the first gallery row load eagerly. No
  image is enlarged beyond its true size.
- **Empty states.** A new site has no published pieces. The home page and
  gallery must look intended with none, one and many: sections without
  content are left out, not shown empty.
- **Large gallery.** The brief asks that the gallery stay smooth with 142
  pieces. Pages of results are loaded as she scrolls, with a plain "More"
  link underneath that works without scripts.
- **Without scripts (added 6 December, after the independent review).**
  The filters and "More" are real links with real addresses, so they can
  be shared, opened in a new tab and gone back from. That they "work
  without scripts" holds only where pages are rendered on the server:
  the development site. The test instance and the host (no Node) do not
  render on the server, so there a browser without scripts gets the
  title, description and share tags and a plain notice that the site
  needs JavaScript (`D-151`). Whether to add server rendering or
  prerendering is the owner's decision
  ([project-status.md](../project-status.md#pending-owner-decisions)).
- **Old addresses.** A piece's slug is fixed at first publication
  (Phase 3). Nothing more is needed now.
- **The sign-in link** is not shown on the public site.
- **Not found and errors** get themed pages.

## 5. Sample artwork

The repository is public and holds no real artwork. A seeder that is
**never part of `db:seed`** (`php artisan demo:artwork`, local and e2e
only) creates published, draft and trashed sample pieces with photographs
generated in code: plain painted shapes at varied sizes and proportions,
several views per piece. They go through the real upload and conversion
code, so the public pages are exercised end to end. It refuses to run in
production and adds only pieces marked as samples, which it can remove
again.

## 6. Tests

- **Boundary, from outside:** for every state of piece and photograph, the
  public pages and the public disk show exactly what the rule allows. No
  private field appears in any public response, checked by planting
  recognisable values in every private field and searching every public
  page's data for them.
- **Feature tests:** filters, counts, ordering, not-found for everything
  unpublished, pages.
- **Browser tests** on phone, tablet and desktop, in all three themes for
  the home page and one theme elsewhere: filters by keyboard, view
  selector, zoom, no cropped image (rendered proportions compared with the
  stored ones), no horizontal scroll, no console problems.
- **Accessibility:** headings in order, landmarks, alt text from the
  studio, visible focus, filter state announced, contrast as measured in
  Phase 2.

## 7. Branch and order

Branch `phase-4-public-site`, made from the Phase 3 branch once the
photograph and artwork interfaces exist, with its own draft pull request.
Phase 3 fixes are made on the Phase 3 branch and brought across; Phase 4
does not change Phase 3's models, policies or studio screens. If it needs
something from them, the change is made in Phase 3.

1. Public data layer and the boundary tests (needs only the models).
2. Home, gallery, artwork page, pages.
3. Sample artwork command.
4. Browser and accessibility coverage; independent review of the boundary.

## 8. Questions that can wait for the owner

1. **Prices before the shop exists.** Proposed: show availability ("Sold",
   "Not for sale", "Available") and hide prices and print prices until
   Phase 5, since nothing can be bought. One setting.
2. **Featured pieces.** The archive records none. Proposed: the studio's
   existing "featured" mark if the data model has one; otherwise the
   newest published pieces.
3. **Scene transition** between home and gallery: in the boards, not in
   this authorisation. Left for the rest of Phase 4.

## 9. Depends on the host

Public images are plain files served by the web server with long cache
lifetimes; that it does so, and honours the `public/storage` link, is
unverified (`hosting-verification.md`, rows 11, 12 and 15).

## 10. The rest of Phase 4 (authorised 6 December, `D-136`)

In this order, each a separate commit series:

1. **Development data from the archive** (section 11). First, so that
   everything after it is judged against real pieces.
2. **Motion** (section 12): the shared vocabulary, page transitions, then
   component and artwork motion.
3. **Contact and inquiries:** the Contact page from stored content with a
   form; "Ask about this piece" on artwork pages; inquiries stored and
   listed in the studio with "handled"; spam protection without an outside
   service (a hidden field, a minimum time, limits per address); mail
   through the existing daily allowance. Made-to-order stays out; the
   commission transition is defined as a preset and used when that page
   exists.
4. **Share images, titles and descriptions, sitemap.** The share image is
   a published size of the piece's first photograph, never cropped by us.
   The sitemap lists only what the publication boundary allows.

**State, 6 December.** Items 1 and 2 are committed (`D-139` to `D-145`).
Items 3 and 4 are built and tested in the working tree, as the steward's
choices `D-146` to `D-150`, and wait for the owner's review. Not built:
structured data (JSON-LD), a JPEG share size, a commission page.

## 11. Development data from the archive (`D-138`)

A development-only command reads the archive's ledgers and photographs
through a read-only mount and creates pieces through the same storage and
conversion code as an upload.

- The archive's location is given on the command line or in the
  developer's own environment; no workstation path is committed.
- Parsing the ledgers and mapping their fields is written as its own
  classes, apart from the demonstration command, for Phase 6 to reuse.
- Each record keeps the archive's permanent identifier. A repeat run adds
  what is missing and leaves anything edited by hand alone.
- What the archive states (identifier, title as proposed, category,
  support) is kept apart from what is inferred for demonstration
  (collection, subjects, descriptions of photographs, availability). The
  private note of each piece says which is which. No date, size or price
  is invented.
- A dry run prints what would happen; `--remove` moves the records to the
  trash and touches nothing else.
- Refuses to run outside the local environment.

## 12. Motion (`D-137`)

Reviewed first: the scene-transition requirement in the brief, `D-047`,
`D-050` (reduced motion) and the transition shown in the approved design
canvas.

- **Vocabulary:** durations, easings, distances, scale and perspective as
  theme tokens; named presets built from them (`fade-rise`, `rise`,
  `turn-left`, `turn-right`, `reveal`), each with an entering and a
  leaving half and a reduced-motion form.
- **Pages:** each public page names its entering and leaving preset, with
  a default. The header, scenery and footer persist where the design
  allows. Filter changes and ordinary data updates do not replay a page
  transition.
- **Technology:** chosen after measuring the candidates against the
  installed versions; recorded in `docs/motion.md` with the reasons. One
  mechanism per responsibility.
- **Components:** dialogs, popovers, toasts, drawers, gallery filtering,
  the view selector and zoom take their timing from the same tokens.
  Radix behaviour is kept; nothing satisfactory is rewritten.
- **Shown in the styleguide**, and tested for behaviour, not timing: back
  and forward, rapid navigation, deep links, scroll and focus, reduced
  motion, no lost form state.
- **Not built:** an editor, stored definitions, a choreography engine,
  per-piece settings. A piece could later name one of the presets; the
  3D viewer would enter and leave through the same presets.

**As built** (`D-140` to `D-145`): [motion.md](../motion.md). Motion for
React plays the page transitions; CSS on the same tokens does everything
else. Not built, and left for the owner: a picture growing from its
gallery tile into the artwork page.
