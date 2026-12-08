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

| Address                           | Shows                                                                                                                                                                                                     |
| --------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `/`                               | Hero with the headline and "Enter the gallery"; featured pieces; the three collections with live counts of published pieces; "Turn it over" for a featured piece that has a reverse; About teaser; footer |
| `/gallery`                        | Every published piece in the studio's default order, as a masonry grid; filter pills for collection and subject                                                                                           |
| `/gallery?collection=…&subject=…` | The same, filtered. Filters are links with real addresses, so they work without scripts, can be shared and can be gone back from                                                                          |
| `/artwork/{slug}`                 | The piece whole; a view selector over its photographs by label; zoom to the largest size; the details that are known; availability; prints if any; related pieces from the same collection                |
| `/about`, `/{page}`               | A published page's rich text, rendered by the existing renderer                                                                                                                                           |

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
