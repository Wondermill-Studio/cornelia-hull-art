# Project status

The current operational state. Update it whenever work is finished,
started or blocked, something is verified, or a defect is found.

- What the project is and how we work: [project-brief.md](project-brief.md)
- Why things are the way they are: [decisions.md](decisions.md)

**Last updated:** 5 December 2026

## Summary

|                    |                                                                                                                |
| ------------------ | -------------------------------------------------------------------------------------------------------------- |
| Current phase      | 2, Design system: built and browser-verified; awaiting the owner's visual acceptance and an independent review |
| Working branch     | `phase-2-design-system` (pushed; no pull request yet, by the owner's instruction)                              |
| `main`             | Phase 1, MariaDB everywhere, and one round of dependency upgrades; CI green                                    |
| Open pull requests | None                                                                                                           |
| Next gate          | Owner accepts Phase 2, then one pull request for the phase                                                     |
| Blocked on         | Owner review; see [Pending owner decisions](#pending-owner-decisions)                                          |

Do not merge, open the Phase 2 pull request or start Phase 3 until the
owner says so.

## Phase progress

| Phase                 | State                                                      |
| --------------------- | ---------------------------------------------------------- |
| 1. Foundation         | Done and merged                                            |
| 2. Design system      | Built; verified in a headless browser; awaiting acceptance |
| 3. Studio and catalog | Not started. Unreviewed drafts exist, see below            |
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

| Check                                                                          | Result                                                                                                                                                                                 |
| ------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `make ci`: production build, Pint, `vp check`, PHPStan level 7, `tsc`, PHPUnit | Pass. 108 PHP tests, 350 assertions                                                                                                                                                    |
| `make e2e`: Playwright on desktop, tablet and mobile                           | Pass. 137 passed, 37 skipped by design (behaviour tests that do not depend on viewport run on desktop only)                                                                            |
| Stability                                                                      | The site specs passed 3 repeats on all viewports; the editor specs passed 5 repeats                                                                                                    |
| GitHub CI                                                                      | Has not run on this branch: CI runs on `main` and on pull requests, and no pull request is open. It will run when the Phase 2 pull request is opened. Browser tests are not in CI yet. |

### Browser test coverage

| File                           | Covers                                                                                                                                                                                                                                                                                                                    |
| ------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `smoke.spec.ts`                | Both styleguide pages in every theme and viewport: correct theme, no console errors, no failed requests, no horizontal overflow                                                                                                                                                                                           |
| `site-home.spec.ts`            | One h1 and landmarks; theme and colour scheme; decorative scenery; artwork never cropped, distorted or clipped; no sideways scroll at 360px; visible focus on every focusable element; skip link; the sign-in page carries no theme; system dark mode does not alter a light theme; nothing animates under reduced motion |
| `site-navigation.spec.ts`      | Desktop navigation and current page; phone menu by keyboard (open, focus kept inside, Escape, focus return); a menu link closes the menu and reaches its target; close button                                                                                                                                             |
| `site-controls.spec.ts`        | Filter pills as a radio group (arrow keys, Home, End, one tab stop) and as links; "Turn it over" side by side when wide and switchable on phones                                                                                                                                                                          |
| `rich-text-formatting.spec.ts` | Each formatting command produces the expected markup; pressed and disabled states; shortcuts; undo and redo                                                                                                                                                                                                               |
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

- **Round trip.** Content made with every editor feature passed through the
  server sanitizer and loaded back into the editor unchanged.
- **Fourth theme.** A throwaway theme was added with only a registry entry,
  a CSS file and a scenery folder, worked end to end, and was removed.
- **Steward's own check.** After integrating both reviews, the steward
  viewed fresh screenshots of the phone hero and open menu in Alpine dusk,
  the editor section, and a 1920-wide hero.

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
- Hover states, beyond their presence in code.
- Real artwork: only grey placeholders exist.
- Production build behaviour: font fallbacks, typing speed in the editor.
- Winter birches toolbar contrast was not measured; the other two themes
  were, and its screenshots look right.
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
  phone width. The optional `fontaine` package would remove it; see pending
  decisions.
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
browser review are `D-048` to `D-054`.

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
2. **Greyed-out editor buttons.** Formatting that cannot apply (for
   example a list while in a heading) is disabled rather than hidden. Is
   that clear enough for Cornelia, or should it behave differently?
3. **Editor text size.** Editor and published text is now the body size
   (18px) to match the site, up from 16px.
4. **`fontaine`.** May this small build dependency be added to remove
   font-swap layout shifts?
5. **Repository visibility.** It is public. Is that intended?
6. **Doppler workplace.** Is the workplace the CLI is logged into the right
   home for this project?
7. **Branch protection** for `main`: turn it on?
8. **Dependabot:** push the quieter configuration to `main` now rather than
   with the Phase 2 merge?
9. **Hostinger facts:** the table above, MariaDB version first.
10. **Launch date:** is there a target?
11. **Backups:** where should off-host backups go?
12. **Before Phase 5:** re-confirm pay in full for made-to-order (`D-010`),
    flat US shipping (`D-011`) and our own payment interface rather than an
    open-source one (`D-004`).

## Next steps

1. Independent review of the branch, and the owner's visual acceptance.
2. Fix whatever those find, on the same branch.
3. On the owner's word, open one pull request for Phase 2.
4. After it merges and the owner approves, start Phase 3 on a new branch. A
   sensible split into bounded pieces:
    - Data model: migrations, models, enums, factories, seeders. Start from
      `wip/domain-drafts` without the 3D parts.
    - Roles and permissions; turn off public registration; an owner seeder.
    - Settings store and site settings screen; move the active theme from
      configuration to settings (`Themes::active()` is the one method to
      change).
    - Photo pipeline with source preservation (`D-039`): upload, three
      sizes, reorder, labels, alt text.
    - Artwork list, edit form and wizard sharing field components.
    - Prints; made-to-order themes and options.
    - Pages with the rich text editor, sanitized on save.
    - People and roles screen.
    - Trusted devices on top of the two-factor flow. Security sensitive:
      give it the most careful review.
    - Activity log.
    - Studio dashboard and navigation.
    - A plain-language studio guide for Cornelia.
5. Early in Phase 3, verify the Hostinger capabilities above.
