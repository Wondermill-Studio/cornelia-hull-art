# Project status

The current operational state. Update it whenever work is finished,
started or blocked, something is verified, or a defect is found.

- What the project is and how we work: [project-brief.md](project-brief.md)
- Why things are the way they are: [decisions.md](decisions.md)

**Last updated:** 5 December 2026

## Summary

|                    |                                                                                                                                                    |
| ------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| Current phase      | 2, Design system: built, browser-verified and reviewed independently; awaiting the owner's visual acceptance                                       |
| Working branch     | `phase-2-design-system` (pushed; no pull request yet, by the owner's instruction)                                                                  |
| `main`             | Phase 1, MariaDB everywhere, and one round of dependency upgrades; CI green                                                                        |
| Open pull requests | None                                                                                                                                               |
| Next gate          | Owner accepts Phase 2, then one pull request for the phase. The [Phase 3 plan](plans/phase-3-studio-and-catalog.md) awaits his approval separately |
| Blocked on         | Owner review; see [Pending owner decisions](#pending-owner-decisions)                                                                              |

Do not merge, open the Phase 2 pull request or start Phase 3 until the
owner says so.

## Phase progress

| Phase                 | State                                                      |
| --------------------- | ---------------------------------------------------------- |
| 1. Foundation         | Done and merged                                            |
| 2. Design system      | Built; verified in a headless browser; awaiting acceptance |
| 3. Studio and catalog | Not started. A plan is proposed and awaits approval        |
| 4. Public site        | Not started                                                |
| 5. Shop               | Not started                                                |
| 6. Launch             | Not started                                                |
| After launch          | Not started                                                |

## What exists

### On `main`

- Laravel 13 + Inertia React starter kit: sign-in, TOTP, passkeys, settings
  pages, shadcn components.
- Rootless Podman dev stack: app, Vite with hot reload, queue worker,
  scheduler, MariaDB, Mailpit. See [development.md](development.md).
- Doppler wiring; CI (lint and static analysis, tests on MariaDB,
  production build); issue and pull request templates; CODEOWNERS.
- Dependencies for later phases installed but not wired: media library,
  permissions, Stripe, HTML sanitizer, Tiptap.

### Added on `phase-2-design-system`

- **Theme system:** three themes as CSS-variable files, per-theme fonts and
  scenery, a registry, and a `themed` route middleware. `?theme=slug`
  previews a theme outside production. See [theming.md](theming.md).
- **Public components:** layout, header with phone menu, shoreline footer,
  scenery hero, glass panel, artwork card and image, masonry grid, filter
  pills, category card, "Turn it over", quote block. See
  [components.md](components.md).
- **Rich text:** one editor with `default` and `minimal` presets, a lazy
  loading wrapper, a read-only renderer and a server-side sanitizer. See
  [rich-text.md](rich-text.md).
- **Styleguide:** `/styleguide` (tokens and every component) and
  `/styleguide/home` (a sample home page with placeholder content).
  Non-production only.
- **Browser testing:** Playwright in a dedicated container. See
  [browser-testing.md](browser-testing.md).
- **Local address** `http://corneliahull.localhost:8000`.
- **Quieter Dependabot** configuration. `main` still has the old weekly
  configuration until this branch merges.
- **Project documentation:** brief, this status document, decision
  register, agent instructions.

### Still the starter kit's

`/` is the kit's welcome page. `/dashboard`, settings and sign-in pages are
the kit's. Public registration is still enabled and must be turned off in
Phase 3 (`D-006`).

### Local-only material

These exist only in the owner's checkout, not in the repository:

- `.design-reference/`: the design boards (git-ignored).
- Branch `wip/domain-drafts`: unreviewed, never-run drafts for Phase 3
  (enums, models, migrations, a settings store, a Hostinger deploy
  workflow). Raw material, not finished work. It includes 3D `Spin` drafts
  that must be left out until after launch.
- `.git-sha1-backup/`: the pre-conversion history (`D-027`). The owner may
  delete it.

A stray private repository, `tennysonhull/cornelia-hull-art`, was created by
mistake before the correct one was known. It is the owner's to delete.

## Verification

Results for Phase 2 as of the last update. "Verified" means observed in
headless Chromium or produced by an automated run, not inferred.

### Automated

| Check                                                                             | Result                                                                                                                                                                                 |
| --------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `make ci`: production build, Pint, `vp check`, PHPStan level 7, `tsc`, PHPUnit    | Pass. 108 PHP tests, 350 assertions                                                                                                                                                    |
| `make e2e`: Playwright on desktop, tablet and mobile, against the Vite dev server | Pass. 140 passed, 43 skipped by design (behaviour tests that do not depend on viewport run on desktop only)                                                                            |
| The same full suite against compiled production assets (Vite stopped)             | Pass. 140 passed, 43 skipped. `make e2e-build` runs the smoke subset this way: 18 passed                                                                                               |
| Stability                                                                         | The site specs passed 3 repeats on all viewports; the editor specs passed 5 repeats                                                                                                    |
| GitHub CI                                                                         | Has not run on this branch: CI runs on `main` and on pull requests, and no pull request is open. It will run when the Phase 2 pull request is opened. Browser tests are not in CI yet. |

### Browser test coverage

| File                           | Covers                                                                                                                                                                                                                                                                                                                    |
| ------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `smoke.spec.ts`                | Both styleguide pages in every theme and viewport: correct theme, no console errors, no failed requests, no horizontal overflow                                                                                                                                                                                           |
| `site-home.spec.ts`            | One h1 and landmarks; theme and colour scheme; decorative scenery; artwork never cropped, distorted or clipped; no sideways scroll at 360px; visible focus on every focusable element; skip link; the sign-in page carries no theme; system dark mode does not alter a light theme; nothing animates under reduced motion |
| `site-navigation.spec.ts`      | Desktop navigation and current page; phone menu by keyboard (open, focus kept inside, Escape, focus return); a menu link closes the menu and reaches its target; close button                                                                                                                                             |
| `site-controls.spec.ts`        | Filter pills as a radio group (arrow keys, Home, End, one tab stop) and as links; "Turn it over" side by side when wide and switchable on phones                                                                                                                                                                          |
| `rich-text-formatting.spec.ts` | Each formatting command produces the expected markup; pressed and disabled states; shortcuts; undo and redo; keyboard focus stays visible on a pressed button in every theme                                                                                                                                              |
| `rich-text-dialogs.spec.ts`    | Link dialog: validation, normalising addresses, new-tab option, remove, focus handling. Picture dialog: upload, description required or marked decorative                                                                                                                                                                 |
| `rich-text-variants.spec.ts`   | Minimal preset exposes only its controls and does not crash; character limit including paste; disabled editor; value sent with a form                                                                                                                                                                                     |
| `rich-text-layout.spec.ts`     | Toolbar never covers the text; no overflow; editor and renderer typography match in every theme; pictures keep their shape                                                                                                                                                                                                |
| `styleguide-page.spec.ts`      | Theme switcher, contents navigation and anchors                                                                                                                                                                                                                                                                           |

### Manual browser review

Carried out through the headless browser at 360, 390/412, 820, 1440 and
1920 pixels wide, in all three themes.

- **Fidelity.** The boards themselves were rendered in the same browser and
  compared with `/styleguide/home`. Layout, type, spacing and scenery
  composition match closely at 1440 and 1920. The boards are desktop-only;
  phone and tablet layouts are the steward's interpretation.
- **Contrast**, measured from rendered pixels, worst case per theme:

    | Text                                          | Misty lake | Alpine dusk | Winter birches |
    | --------------------------------------------- | ---------- | ----------- | -------------- |
    | Headings and body                             | 12.04      | 14.69       | 14.23          |
    | Muted text                                    | 5.38       | 7.83        | 5.52           |
    | Eyebrow on glass                              | 5.07       | 7.49        | 7.26           |
    | Links                                         | 6.08       | 9.31        | 6.94           |
    | Footer copyright                              | 5.81       | 9.49        | 6.95           |
    | Headline over scenery (large text, needs 3:1) | 3.76       | 3.14        | 4.97           |
    | Tagline over scenery                          | 8.62       | 9.08        | 10.34          |
    | Editor error text                             | 5.27       | 7.78        | 6.12           |

- **Round trip.** Done once by hand: content made with every editor feature
  was passed through the server sanitizer in a console and loaded back
  into the editor unchanged. This is not persistence; see the closeout
  section below.
- **Fourth theme.** A throwaway theme was added with only a registry entry,
  a CSS file and a scenery folder, worked end to end, and was removed.
- **Steward's own check.** After integrating both reviews, the steward
  viewed fresh screenshots of the phone hero and open menu in Alpine dusk,
  the editor section, and a 1920-wide hero.

### Closeout verification (5 December)

**Rich text toolbar contrast**, computed from rendered colours in all three
themes:

| State                                                            | Misty lake   | Alpine dusk  | Winter birches |
| ---------------------------------------------------------------- | ------------ | ------------ | -------------- |
| Label and icon on the toolbar                                    | 10.73        | 11.42        | 12.51          |
| Hover                                                            | 12.39        | 9.20         | 13.34          |
| Pressed                                                          | 12.15        | 9.31         | 14.23          |
| Pressed, hovered                                                 | 9.42         | 7.96         | 10.89          |
| Disabled (exempt from the contrast rule; shown at half strength) | 2.80         | 4.09         | 2.96           |
| Focus ring against the toolbar                                   | 5.42         | 7.24         | 6.10           |
| Placeholder                                                      | 5.38         | 7.83         | 5.52           |
| Text / link in the editor                                        | 12.04 / 6.08 | 14.69 / 9.31 | 14.23 / 6.94   |

**Hover states.** Every visible link and button on both styleguide pages
(139 per theme) was hovered in each theme, and its colours, underline and
position compared with the resting state.

- No hovered control on a flat background fell below 4.5:1.
- Controls over scenery or glass (32 per theme) cannot be computed this
  way. The hero button and header links were screenshotted while hovered in
  each theme and read clearly.
- Controls with no hover change are, by design, the ones already selected
  (current page, current theme, chosen pill, chosen face), plus the
  "Cornelia Hull" wordmark link, which shows only the pointer cursor.

**Compiled assets.** The whole browser suite passed with the Vite dev
server stopped and pages served from `public/build`; the served HTML was
checked to reference `build/assets/…` files. This verifies the production
_assets_: the bundles, per-theme stylesheets, fonts and lazy editor chunk.
It does **not** verify production _hosting_: the app still ran in the dev
container with debug on, without config or route caching, on PHP's built-in
server, not on Hostinger.

**What the rich text verification does and does not show:**

| Layer                                                                              | Evidence                                                                                                                                   | Automated |
| ---------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------ | --------- |
| Editor behaviour in the browser                                                    | Playwright tests assert the HTML the editor produces, and that the value is present in the form's data in the browser                      | Yes       |
| Server sanitizer                                                                   | PHPUnit tests of `RichText::clean()`, including a fixture of the editor's exact output that must pass through unchanged, and hostile input | Yes       |
| Editor to sanitizer and back                                                       | Done once by hand: editor output was passed through `clean()` in a console and pasted back into the editor                                 | No        |
| HTTP submission to a controller, storage in the database, reload from the database | **Not verified. Nothing stores rich text yet.**                                                                                            | No        |

So the claim is: the editor and the sanitizer agree on the same HTML. End
to end persistence is a Phase 3 requirement with its own regression test.

### Defects found and corrected in the Phase 2 review

Public layout:

1. Alpine dusk headline was hard to read over the snow peaks on phones and
   tablets. A theme-level text halo was added for that theme only.
2. On screens wider than 1440 the hero cropped the sky and the headline
   landed on the mountains. The hero now keeps the scenery's proportions up
   to 1920.
3. The hero text box was too narrow for the Winter birches headline to fit
   on one line as on the board.
4. In the phone menu, choosing an in-page link scrolled back to the top.
5. The menu backdrop still animated under reduced motion. Motion is now off
   everywhere, studio included, for people who ask for less.
6. Misty lake footer copyright was below AA contrast.
7. Footer links were 19–22px tall; now 40px.
8. Several sizes differed from all three boards (tagline, wordmark, link
   size, button spacing, category spacing) and were corrected.

Rich text editor:

1. The toolbar wrapped over the text on desktop, making Undo and Redo
   unclickable.
2. The "on" state of toolbar buttons never showed, and hover was invisible.
3. Buttons that could not apply did nothing silently; they are now
   disabled.
4. An empty line was saved after a final heading, list, quote or picture.
5. Text typed after a link became part of the link.
6. Pictures from addresses the sanitizer rejects appeared in the editor and
   vanished on save; they are now refused up front.
7. Error text was below contrast in Alpine dusk; the toolbar focus ring was
   too faint; every toolbar button was a separate tab stop.
8. Link dialog focus started on the wrong field and did not move to the
   field with the error.
9. A class passed to the renderer was overridden by the editor stylesheet.
10. Editor typography did not use the theme tokens (link colour, heading
    font and weight, sizes).
11. A plain lazy import logged server-rendering errors; a wrapper now loads
    the editor after the page is interactive.
12. Earlier, found by the owner: the minimal editor crashed the page by
    asking for undo state that did not exist.

Shared:

1. Focus rings on buttons, inputs and similar controls were below 3:1 on
   two themes; they now use the full ring colour.
2. Menu and dialog close buttons were 16–20px targets; now 40px.
3. The link-style button used the primary colour rather than the link
   colour.
4. Vite reloaded pages mid-test when the browser tests wrote trace files.
5. A merged dependency update had moved a build package outside the range
   another package accepts, which blocked adding any dependency.
6. Found in the closeout check: keyboard focus was invisible on a pressed
   toolbar button, and on any primary button, in Alpine dusk, because the
   ring is the same colour as the fill. The ring now sits 2px away from the
   control. A regression test covers the toolbar in every theme.

## Known defects and limitations

### Differences from the boards that remain

- Winter birches header is about 11px taller than the board (28px padding
  against 22px); matching it needs a per-theme token.
- "Turn it over" heading is 44px; the board uses 40px, which is not a step
  in the type scale.
- Footer reflection opacity is 0.30 in every theme; the boards use 0.30,
  0.32 and 0.35.
- Hero button letter-spacing is 0.2em against the boards' 0.18em.
- Category "pebble" shapes are a flat tint rather than gradients.
- The Alpine dusk headline has a soft halo the board does not.
- The animated home-to-gallery transition is not built (`D-047`).
- Below about 830px the hero crops the scenery's sides and the headline
  overlaps the mountains. Contrast still passes.

### Not verified

- Real phones and touch gestures; Safari and Firefox. Only Chromium was
  used.
- Screen-reader output. Roles and accessible names were checked, not
  speech.
- Hover states on controls over scenery or glass were judged from
  screenshots, not measured.
- Real artwork: only grey placeholders exist.
- Production hosting: caching, the real web server, Hostinger. Compiled
  assets were verified; see above. Typing speed and font-swap shifts in the
  compiled build were not measured.
- End-to-end persistence of rich text; nothing stores it yet.
- Navigating between real pages from the phone menu; only an in-page link
  exists to test.

### Technical limitations

- Browser tests are not in CI.
- Scenery SVGs are 0.5–0.9 MB each; conversion is planned for Phase 6.
- The editor chunk is 436 kB (139 kB gzipped), loaded only where an editor
  appears.
- The editor's character limit is enforced in the browser only; validate
  length on the server when it is used.
- Typing an image in Markdown form into the editor bypasses the up-front
  address check. The server sanitizer still removes it on save.
- A font swap shifts the styleguide-only review strip on Misty lake at
  phone width. `fontaine` could remove such shifts; the owner has said not
  to add it now (`D-056`).
- `config/site.php` names the default theme twice; unify when settings
  arrive in Phase 3.
- The page-load progress bar colour in `app.tsx` is a colour literal.
- Running `make e2e` twice at once makes the runs delete each other's trace
  files.
- Branch protection for `main` is described in `CONTRIBUTING.md` but not
  configured on GitHub.
- On a phone the default editor toolbar is four to five rows tall.

## Assumptions introduced in Phase 2

Steward choices awaiting the owner's visual review. The earlier ones are
`D-041` to `D-047` in the [decision register](decisions.md); those from the
browser review are `D-048` to `D-055`. The owner has accepted `D-034`,
`D-050`, `D-051`, `D-052` and `D-053` as technical recommendations, pending
his visual acceptance.

## Hosting capabilities

Nothing about the owner's actual Hostinger plan has been verified yet.
Verify before the photo pipeline is finalised in Phase 3.

| Capability                           | State                                | Needed for                              |
| ------------------------------------ | ------------------------------------ | --------------------------------------- |
| PHP 8.4 available                    | Assumed                              | Everything                              |
| MariaDB version                      | Unknown; dev and CI use `mariadb:11` | Matching dev to production              |
| `imagick` or `gd` with WebP support  | Assumed                              | Image sizes                             |
| Upload size and memory limits        | Unknown                              | Large photographs                       |
| SSH access                           | Assumed                              | Deployment                              |
| Cron, and how often                  | Assumed every minute                 | Queue and scheduler                     |
| Document root can point at `public/` | Assumed                              | Deployment layout                       |
| Outbound HTTPS and inbound webhooks  | Assumed                              | Stripe                                  |
| Sending mail (SMTP details)          | Unknown                              | Order and inquiry emails                |
| Disk space and inode limits          | Unknown                              | Source photographs and three sizes each |
| Off-host backup destination          | Undecided                            | Backups                                 |

## Pending owner decisions

1. **Phase 2 acceptance.** Review `/styleguide` and `/styleguide/home` in
   the three themes on desktop and phone.
2. **Remaining differences from the boards**, listed above. None will be
   changed without the owner's review (`D-057`): which, if any, should be?
3. **The Phase 3 plan**,
   [plans/phase-3-studio-and-catalog.md](plans/phase-3-studio-and-catalog.md),
   and the fourteen questions in its section 13.
4. **Repository visibility.** It is public. Is that intended?
5. **Doppler workplace.** Is the workplace the CLI is logged into the right
   home for this project?
6. **Branch protection** for `main`: turn it on?
7. **Dependabot:** push the quieter configuration to `main` now rather than
   with the Phase 2 merge?
8. **Hostinger facts:** the table above, MariaDB version first.
9. **Launch date:** is there a target?
10. **Backups:** where should off-host backups go?
11. **Before Phase 5:** re-confirm pay in full for made-to-order (`D-010`),
    flat US shipping (`D-011`) and our own payment interface rather than an
    open-source one (`D-004`).

## Next steps

1. The owner's visual acceptance of Phase 2.
2. Fix whatever that finds, on the same branch.
3. On the owner's word, open one pull request for Phase 2.
4. The owner reviews the Phase 3 plan and answers its questions. Phase 3
   starts only when he approves the plan, on a new branch.
5. First in Phase 3: verify the Hostinger capabilities above.

Requirements the owner has set for later phases are listed in the
[brief](project-brief.md#requirements-set-during-review).
