# Adding a page in code

Most pages of the site are Cornelia's own: she writes them in the studio
under Pages and they are served at `/{address}`. This is for the other
kind: a page a developer adds because it does something (the cart, an
order's page, a form), with an address of its own. The steps are the same
every time. The cart (`/cart`) and the order's page (`/order/{token}`) are
worked examples; Contact (`/contact`) is the example of a page that also
shows words she can edit.

The convention is `D-177`. Nothing here is new machinery: each step uses
what the public site already has.

## 1. The address

1. **Reserve the first part of the address** in
   `App\Support\ReservedPaths::LIST`. A page of hers is served at
   `/{slug}`; reserving the name means no page she makes can take it, and
   one stored before the name was reserved is never served or linked.
   `tests/Feature/Catalog/ReservedPathsTest.php` fails when a route's first
   part is missing from the list.
2. **Reserve a planned address before it is built** as well, in the same
   list, so she cannot take it meanwhile (`made-to-order`, `commissions`
   and `quote` were there before they were built for that reason).
3. **Register the route in `routes/web.php` above her pages.** Her pages
   are the fallback route at the end of the file: every route written
   before it wins. Name the route; build every link from the name
   (`route('cart', absolute: false)`), never from a typed address.

## 2. The controller and the page

1. A controller under `app/Http/Controllers/` (the shop's are in `Shop/`)
   that answers with `App\Site\PublicPage::render()`:

    ```php
    return $page->render('site/cart', 'Your cart', null, [...props]);
    ```

    `render()` adds what every public page has (the site's name, the
    navigation, the footer links, the head tags). The arguments are the
    component, the title, the description (or null), the page's own props,
    then `canonical:` and `piece:` when they apply (step 4).

2. **Props come from views, never from models.** Build each from a class in
   `App\Site\Views` (or a plain array of public values), read through
   `App\Site\PublicCatalog`, which is the only door to what is published.
   No prop is a record's number, a key or a token, and none is named like
   one. A public page is told nothing about who is signed in.
3. An Inertia page under `resources/js/pages/site/`, with its layout
   stated in one place:

    ```tsx
    Cart.layout = publicPage();
    ```

    `publicPage({ header, scenery, transition })` from
    `@/layouts/public-layout` is where a page names its header (`solid`,
    or `overlay` when it opens with scenery), where its scenery rests, and
    how it arrives and leaves.

4. **Compose it from what exists**: the components in
   `resources/js/components/site` and `components/ui`, token utilities
   only (no colour literals, no font names), and `ArtworkImage` for any
   picture of a piece, which never crops.

## 3. Theme, scenery and motion

- **Theme.** Nothing to do: the layout applies the site's theme, and
  `?theme=` previews another outside production. A page made of token
  utilities is right in all three.
- **Scenery.** Only a page that opens with the theme's scenery says so
  (`header: 'overlay'` and `scenery`). A working page such as the cart
  does not.
- **Motion.** A page that names nothing gets the default preset. To choose
  another, name a preset in `transition` ([motion.md](motion.md), "A page
  chooses"). Do not write a new animation or a new abstraction for one
  page.
- **`useOwnPage()`, not `usePage()`**, for anything read from the page's
  props outside its own arguments (lint refuses `usePage`). While a page
  is being left, `usePage()` already describes the page that replaced it.
- **Stop when leaving.** A page with a timer, a poll or a request of its
  own checks `useIsLeavingPage()` and stops: the order's page stops asking
  about its payment the moment the visitor goes elsewhere
  (`resources/js/pages/site/order.tsx`).

## 4. Head tags, search engines, sitemap, navigation

- **Title and description** are the second and third arguments of
  `render()`.
- **Canonical address.** Pass `canonical:` for a page search engines
  should list. Leave it out for one they should not: the page then says
  `noindex`.
- **A private page** (anything reached by an unguessable address, or that
  shows one visitor's own things) also sends `Cache-Control: no-store,
  private`, `X-Robots-Tag: noindex, nofollow` and
  `Referrer-Policy: no-referrer`, and its address goes in
  `App\Site\SearchEngines::DISALLOWED` (for `robots.txt`). When the
  address itself is the secret, its route name also goes in
  `App\Http\Middleware\StartSession::SECRET_ADDRESSES`, so the address is
  never kept in a session as "the page before".
- **Sitemap.** `App\Site\SearchEngines::addresses()` lists what is
  published. Add a page there only if it is for everyone and has a
  canonical address. Of the shop's addresses only `/commissions` is
  listed, while commission requests are taken; a cart, an order, a
  request and a quote never are.
- **Navigation.** The header lists her published pages; a page added in
  code is not in it unless `App\Site\PublicPage` adds it on purpose, as it
  does the cart's link while the shop is on, and "Commissions" while
  commission requests are taken. Footer links the same way.

## 5. Permissions

A public page needs none and asks nothing about who is looking. A studio
screen is a different thing: it goes under `/studio` with the role
middleware, and `tests/Feature/Studio/StudioRouteAccessTest.php` lists who
may open it. A page that must exist only under some condition (the shop
on; not production) answers "not found" otherwise, in the site's own
look, rather than redirecting.

## 6. Words she can edit

When the page shows words that are hers to write (the text above the
Contact form), they live in **an ordinary studio page found by a fixed
key**, so she edits them where she edits everything else, with the same
rich text, pictures, drafts and publishing.

1. Add the key and a starting title to `App\Pages\SystemPages::PAGES`.
   The key is the page's address and must be reserved (step 1); the helper
   refuses a key that is not.
2. `SystemPages::provision()` makes the page **only if it has never
   existed**: an empty draft, marked as part of the site so it cannot be
   moved to the trash. It runs with the seeder on every deploy and is safe
   to repeat. A page that exists is left exactly as it is, written or not,
   published or not, even in the trash. **No deploy overwrites a word of
   hers.** There is no "default content" to restore.
3. The controller reads it with `PublicCatalog::page('the-key')`, which
   returns it only once she has put it on the site. Decide what the page
   does without her words (Contact is "not found" until she publishes it;
   Commissions, which a setting turns on, shows its form under its title
   alone until she has put her words on the site).
4. `tests/Feature/Catalog/SystemPagesTest.php` proves the rule by
   provisioning twice over an edited, a published and a trashed page.
   A new key needs no new test of that; it needs a test that the page
   shows her words and never a draft's.

Do not put her words in a config file, a language file or a seeder that
writes content: each of those is overwritten by the next deploy.

## 7. Tests to add

- **A feature test for each route**: what it shows, what it refuses, and
  "not found" under each condition it does not exist.
- **The publication boundary.** Add the address to the lists in
  `tests/Feature/Site/PublicBoundaryTest.php` (and, for a shop page,
  `tests/Feature/Shop/ShopBoundaryTest.php`): a marker planted in every
  private field must not appear on it, no prop may be named like a
  record's number or a token, and `auth.user` must be null even for a
  signed-in owner. Plant a marker for every private field the page's
  feature adds.
- **Reserved address**: `ReservedPathsTest` covers it once the route
  exists.
- **Browser** ([browser-testing.md](browser-testing.md)): a spec that uses
  the page as a visitor would, in the three windows, with
  `watchForProblems()`, no sideways scroll and no cropped artwork; the
  page added to the accessibility check in the three themes
  (`public-a11y.spec.ts`, or `shop-a11y.spec.ts`); and to the motion
  checks, with its component added to `componentFor()` in
  `tests/Browser/public-support.ts` so `whole()` knows the page.
- **The sitemap and `robots.txt`**, if step 4 changed either.

## A blog, later

Nothing is built for a blog, and nothing above needs changing for one. An
article would be a record like a page: its body is the same rich text
([rich-text.md](rich-text.md)) with the same placed photographs, stored
and prepared by the same photo pipeline and never cropped; it is a draft
until she publishes it, through the same publication rule, and reaches
visitors only through `PublicCatalog` and a view class, so the boundary
tests cover it by adding its addresses. Its list and its article page
would be two pages added by the steps above (`/journal` reserved, routes
before her pages, `publicPage()` with a preset, canonical addresses, the
sitemap), composed from the existing layout and components. What a blog
would add that does not exist is only its own table, its studio screens
and its two public pages.
