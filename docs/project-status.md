# Project status

The current operational state. Update it whenever work is finished,
started or blocked, something is verified, or a defect is found.

- What the project is and how we work: [project-brief.md](project-brief.md)
- Why things are the way they are: [decisions.md](decisions.md)

**Last updated:** 15 December 2026

## Summary

|                    |                                                                                                                                                                                                                                                 |
| ------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Current phase      | Deployment engineering (`D-281`), now with the hosting findings taken in: the host is suitable for private staging. The engineering and design refinement milestone accepted on 11 December (`D-280`); Phases 3 to 5 built, awaiting acceptance |
| Working branch     | `collection-curation`, from `main`: the collection curation and interaction refinements (`D-305`, `D-306`), built and verified locally, not yet pushed                                                                                          |
| `main`             | Everything through `D-304`; CI green; staging runs it (release `20261216T000430Z-4541ced3ef43`)                                                                                                                                                 |
| Open pull requests | None                                                                                                                                                                                                                                            |
| Next gate          | Cornelia's usability exercise on staging (`D-079`) and the acceptance of Phases 3 to 5. The owner tried the `D-300` refinements on staging himself and reported them working (13 December)                                                      |
| Blocked on         | Nothing local is blocked                                                                                                                                                                                                                        |

Do not merge Phase 3 without the owner's say. The hosting checks no
longer block local work (`D-123`): they gate staging, production and any
claim about the host. Phase 4's public pages may be built locally on a
branch of their own (`D-124`).

## Phase progress

| Phase                 | State                                                                                                                                                                                                                                                                                                                                                                                     |
| --------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1. Foundation         | Done and merged                                                                                                                                                                                                                                                                                                                                                                           |
| 2. Design system      | Accepted (`D-059`) and merged on 5 December (`D-080`)                                                                                                                                                                                                                                                                                                                                     |
| 3. Studio and catalog | In progress; see below                                                                                                                                                                                                                                                                                                                                                                    |
| 4. Public site        | In progress; see below                                                                                                                                                                                                                                                                                                                                                                    |
| 5. Shop               | Approved as amended for local work on the fake gateway ([plan](plans/phase-5-shop.md), `D-164`); in progress on `phase-5-shop`                                                                                                                                                                                                                                                            |
| Design refinement     | Themes, navigation and signature approved by eye; the next pass built (`D-214` to `D-232`) and verified on 10 December; **the final refinement accepted as the candidate and closed out on 11 December** (`D-237` to `D-268`; see below): independent review done, final verification on the closing tree; the engineering acceptance assessed on 11 December (below). Accepted (`D-280`) |
| 6. Launch             | Deployment plan approved (`D-281`); the release archive's `build` and `inspect` built and verified on `deployment-engineering`; the host-dependent work waits for the Hostinger investigation                                                                                                                                                                                             |
| After launch          | Not started                                                                                                                                                                                                                                                                                                                                                                               |

## What stands in the way (7 December)

Asked for by the owner (`D-159`): the defects and gaps that genuinely
block an acceptance or the next phase. Everything else recorded in this
document is known and does not block.

**No known defect in the application blocks Phase 3, Phase 4 or the
start of Phase 5.** What stands in the way is verification and decisions:

| What                                                                                                                                                                                                                                                                | Blocks                                       | Whose                                  |
| ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------- | -------------------------------------- |
| The hosting checks ([hosting-verification.md](hosting-verification.md))                                                                                                                                                                                             | Staging; anything "verified on the host"     | Owner                                  |
| Approval of the [staging plan](staging-plan.md), once the checks let it be finished                                                                                                                                                                                 | Staging, and so the exercise                 | Owner                                  |
| Cornelia's usability exercise                                                                                                                                                                                                                                       | Phase 3 acceptance (`D-079`)                 | Owner, on staging                      |
| Phase 4's criterion "the gallery stays smooth with 142 pieces": **measured on 7 December** with the whole archive (below). Collection size is not a cost. Scrolling under the glass panel's blur, and page weight on a slow phone, are to be judged on real devices | Phase 4 acceptance, by the owner's judgement | Owner                                  |
| Phase 4's criterion "accessibility pass": the automated check now runs and finds no violation (below). A person has still to use the keyboard and a screen reader, and to judge contrast over the scenery, which the checker could not                              | Phase 4 acceptance                           | Owner or steward with him              |
| Firefox and WebKit were run in the container (below); real Safari and real Firefox have not been used. Required before launch                                                                                                                                       | Launch                                       | Owner                                  |
| The business matters of `D-168` (Stripe account, tax, printing, retention, policy text)                                                                                                                                                                             | Live commerce, not local work                | Owner                                  |
| A boundary and a presentation for an error in the current page (`D-163`)                                                                                                                                                                                            | Launch                                       | Steward, with the refinement milestone |

The owner's visual and interaction feedback is held for the design
refinement milestone after Phase 5 and blocks nothing (`D-158`).

## Design refinement — the next implementation pass (`D-214` to `D-224`)

On `design-refinement-themes`, after the signature logo (`a79b562`). The
owner's brief of 9 December asked for four work packages. All four are
built and committed; **none is merged, pushed or deployed, and `make ci`
and a whole `make e2e` have not been run since** (the owner asked for the
full verification after his visual review).

| Commit    | Package                                                                           |
| --------- | --------------------------------------------------------------------------------- |
| `627a230` | 1. Public: cart link, subtitle, gallery filter menus, commerce flags, print panel |
| `00dd95d` | 2. Studio: collections, one selling question, View on site, list filters          |
| `0c93e37` | 3. Photographs cycled inside a gallery tile                                       |
| `c8501ca` | 4. Authored thumbnails ([design and as built](plans/thumbnail-authoring.md))      |

Two migrations were added and run on the development database, both only
adding: `categories.deleted_at` and the table `artwork_thumbnails`. No
stored piece was changed. No thumbnail has been authored on a real piece.

- **Verified by the steward (10 December):** Pint, Larastan, `vp check`
  and `tsc` over the whole tree. One run of the PHP groups Shop, Site,
  Studio, Photos, Saving, Catalog, Console, Settings, Testing and Unit:
  1,646 passed. One browser run of the theme picker, shop-studio,
  public-home, public-artwork, public-shop-off, shop-buy, site-navigation,
  tile photographs and list filters with the projects they depend on: 669
  passed, 425 skipped by design, 1 failed (below). The development site
  answers on ports 8000 and 5173 and has no pending migration.
  Screenshots made by each package's builder were looked at: gallery,
  artwork page and print panel (morning-mist and blue-hour, 1440 and 390
  pixels); the studio's selling section, list filters and collections;
  cycled tiles on real photographs; the thumbnail editor, field and a
  masked tile on the browser-testing instance.
- **Verified by each package's builder, not repeated:** the targeted PHP
  and browser tests of each package, the automated accessibility check on
  the changed pages in all five themes, and for package 3 that loading the
  gallery requests no photograph but each tile's first.
- **Fails:** `public-theme-picker.spec.ts:17` when it runs after the
  studio's page tests in one run. Those publish a dozen pages, the footer's
  links wrap, and the test expects the theme dots to the right of the
  links. On a fresh instance and on the development site the dots are
  where it expects. The test's assumption is the fault, not the footer;
  it is not yet corrected.
- **Not verified:** `make ci`; a whole `make e2e`; `make e2e-gate`;
  Firefox and WebKit; real Safari, real Firefox, phones, a screen reader;
  birch-shore, rose-dawn and meadow-stone by eye for the new parts;
  `guide-screenshots.spec.ts` (selectors updated, not run); the row of
  dots for a piece with more than five photographs; the thumbnail job's
  second run when a definition changes during a render.
- **Out of date:** the guide's pictures of the selling screen, the
  Artwork list and the Trash; `guide/usability-exercise.md` where it names
  the two old selling questions and the Trash link; the places that still
  say the three collections are fixed (`development.md`,
  `catalog-assessment.md`, the brief's data model, two doc comments).
- **For the owner to decide:** the steward's choices listed in `D-217`,
  `D-221` and `D-224`, chiefly: all 142 imported pieces now read "Shown
  only / Not for sale" (stored as before); a sold piece changed to shown
  only no longer says "Sold"; a left-out source photograph labelled
  Reverse takes its piece out of "Turn it over"; an oval mask clips a
  tile's other photographs too; whether the studio's filter buttons need
  visible labels for Cornelia.

## Final design refinement (10 and 11 December)

The owner accepted `fa80ccb` as the baseline (`D-237`), reviewed the
[design audit](design-audit.md) with the steward and approved a register
of refinements (`D-238` to `D-243`). The plan, the disposition of every
recommendation and the record of each package are in
[plans/final-refinement.md](plans/final-refinement.md); the steward's
decisions on the way are `D-245` to `D-257` (`D-244`, the catalog
direction, is the owner's). **Built and verified on
`design-refinement-themes`; waiting for the owner's review. Nothing is
pushed, merged or deployed.**

**What became of the register.** Every approved item is done, except:

- **AU-32 dropped:** a hero preload was built, measured on the compiled
  site and removed: the painting came a second sooner and the page's first
  words a second later (`D-248`).
- **AU-42:** the owner adopted alternative B at the closeout (`D-259`);
  the comparison page is gone.
- **AU-41 kept,** because it came out simple: one data attribute, one CSS
  variant, no measuring. The owner set the threshold at six and seven at
  the closeout (`D-258`).
- **AU-29 partly:** no link back to the quote from a paid order, because
  the site keeps a quote's address only as a hash (`D-254`).
- **AU-39 partly:** four wording questions are the owner's.
- **AU-15** stays deferred, a prelaunch requirement. AU-47 is content.
  AU-62 to AU-69 were not built.

**Choices to look at** (all recorded as the steward's): two gallery
columns on phones from 358 px, so at 360 too (`D-247`); the menu, not the
row, wherever the row does not fit, tablets included (`D-249`); made to
order switched off works as if every series were taken off the site, so a
line already in a cart becomes unavailable (`D-253`).

**Schema and data.** One additive migration, `photographs.caption`,
applied to the development database; no label was copied into it (labels
and alternative text unchanged, by checksum). One new setting,
`made_to_order_enabled`, in the existing table. No dependency and no
polyfill added.

**Verified on 11 December (the final tree):** `make ci` passed (2,228 PHP
tests); a whole `make e2e` 1,097 passed and 1 failed, a picture cancelled
by the test leaving a page, allowed by the shop's existing rule
(`b21da72`), after which the whole run passed (1,098, none failed); `make
e2e-browsers`: Firefox 291 passed, WebKit 448 passed and 1 failed (the
documented held upload). Earlier whole runs, what each found and what was
changed are in the plan's C3 record. Forty-five guide pictures retaken.

**Not verified:** real Safari, iOS and Firefox; real phones and touch; a
screen reader; contrast of words over scenery; Windows High Contrast;
browsers at the support floor; real mail programs; the payment provider.
See [browser-support.md](browser-support.md).

**Before staging or launch:** AU-15 with the payment provider;
`MAIL_FROM_ADDRESS` (its default is an example address, and buyers' replies
go there when the site has no contact email); the Studio over HTTPS
(uploads use `crypto.randomUUID()`); the held upload tried in real Safari;
the browser support policy confirmed.

**Decided by the owner at the closeout** (11 December, `D-258` to
`D-265`): every point that was listed here. See below.

## Collection curation and interaction refinements (15 December, `D-305`, `D-306`)

Built on `collection-curation`; the record is in
[plans/collection-curation.md](plans/collection-curation.md), the steward's
choices in `D-307`. Not deployed anywhere.

- For each collection: "Show on home page" and a cover, in Site settings; the
  cover also from the piece's editor; the flag "Collection cover".
- The home page's collections in any number, and none.
- A cover moved to another collection is replaced by the first piece by ID.
- Words in a photograph's tile can be selected; each photograph of "Turn it
  over" opens the piece at that photograph.
- One migration, two added columns on `categories`, reviewed as compatible
  with the release before it. It has run on the development database.

**Verified**

- `make ci` in full on the finished tree.
- The whole browser suite in Chromium at three sizes: 1,218 passed, none
  failed. The rows of 0 to 8 collections, the choices and their question, a
  cover changed in another window, the fields and buttons of a photograph's
  tile, and both links of "Turn it over" with reload, Back and a bad key
  are among them.
- The Firefox and WebKit selection: 331 passed in Firefox and 513 in WebKit.
  One Firefox test fails because Playwright's Firefox crashes in the
  accessibility checker; it does so on the former `main` as well. One WebKit
  test of the zoom needed a second try, and then passed 15 times in 15.
- By eye: 0, 1, 2, 3, 4, 5 and 7 collections, between them in all five
  looks and at three widths; the list, the question and the flag on a
  desktop and a phone.

**Not verified**

- Nothing has been tried on staging, on a real phone or by touch: choosing a
  cover and selecting words with a finger were not tested. The order of
  photographs by touch goes by the buttons, which were not changed.
- The home page's speed on the host with the new reads; the number of reads
  was counted, not their time there.

## Theme compatibility and exhibition refinements (15 December, `D-303`)

On `exhibition-refinements`, from `main` at `ea55e14`. What was found,
built and why: [the plan](plans/exhibition-refinements.md).

- **Washed-out hero text.** Two causes reproduced and corrected: a browser
  that darkens light pages by itself (headline contrast 1.3), and a theme
  whose stylesheet failed or was slow (2.6). The owner's screenshot (an
  iPhone) points to a third, of the first kind: a dark mode that rewrites
  colours, very likely Dark Reader or a browser built on it, which the
  first correction did not stop. The public pages now carry its opt-out
  tag. That it works is from Dark Reader's source, not from a trial: to be
  confirmed on the reporter's iPhone.
- **Verified:** `make ci`; the whole browser suite in Chromium with one
  retry (1,176 passed, 550 skipped, none failed, the shop projects
  included), run by hand because `make e2e` could not start (below); the
  Firefox and WebKit selection, now with the theme and arrival tests (315
  and 487 passed; the exceptions are below). The hero's contrast read from
  rendered pixels in all five themes at three sizes: 4.6 or more for the
  headline, 7.0 or more for the button, and the same figures with
  Chromium's own darkening on.
- **Loading, against `main`, throttled:** first paint about twice as early,
  largest paint the same within noise, no layout shift. The headline is
  seen about half a second later on fast 4G and about a second later on
  slow 4G, while the arrival waits for the typefaces and the painting.
- **Known, not from this work:** Firefox's test build crashes under the
  accessibility checker on the studio's artwork editor ("Featured only");
  it does the same on `main`. The zoom view's swipe cannot be tested in
  WebKit, which lets no script make a `Touch`.
- **Merged and deployed (15 December, at the owner's word).** Pull request
  #19, all five GitHub jobs green, merged as `4541ced`; release
  `20261216T000430Z-4541ced3ef43` deployed to staging over
  `20261213T192238Z-f76b8a70937c`, no migrations. Tried there in headless
  WebKit as an iPhone, light and dark, and Chromium: the right look for
  each, no choice stored, labels and placard work, no page errors. The
  people who reported the washed-out words have yet to look again.
- **GitHub's browser gate had no photographs** until this work: the job
  never linked the public storage. It does now.
- **Not verified:** real Safari, iOS, Firefox and phones; browser-enforced
  dark pages anywhere but Chromium (Samsung Internet and others); a real
  screen reader.
- **The machine:** Podman has no free locks (2,048, nearly all leaked by
  containers long gone), so nothing new can be started and `make e2e`
  fails. `podman system renumber` repairs it; it needs every container on
  the machine stopped, so it is the owner's to allow.

## Refinements after staging went up (13 December, `D-300`)

The owner's list after looking at staging, built on
`public-and-studio-refinements` from `main` (`D-300`; the steward's
choices are `D-301` and are his to overrule). Built and tried on
development; merged into `main` and deployed to staging at his word once
the browser suite was green, ahead of his own look (`D-302`).

- **The sentence, "Featured only".** A tick beside the label of "A
  sentence about it" keeps the sentence for the home page and leaves it
  off the piece's own page. One migration
  (`add_summary_featured_only_to_artworks`, reviewed for deployment)
  adds the column; every existing piece is as it was.
- **Examples in the boxes.** The examples of the piece's fields are now
  placeholder text beginning "e.g."; the lines above the boxes are
  shorter for it.
- **The piece's page.** A drag or swipe across the main picture brings
  the next or previous view in with the gallery tile's sweep, from the
  same code; every view stays whole and the frame eases to its shape. A
  press on the picture opens the zoom view. There, Left and Right go to
  the other views, and so does a swipe from the picture's edge.
- **The "Enter the gallery" button. Not confirmed fixed.** The fault
  (its words gone after a look is chosen from the footer) could not be
  made to happen: headless Chromium (both modes, and with GPU drawing
  on), Firefox and WebKit, on the local test site and on staging, at
  390, 820, 1280, 1440 and 1920 pixels wide, to light and dark looks.
  The button is now made afresh for each look. **The owner needs to try
  it in the browser where he saw it, and say which browser that was.**
- **Merged and deployed (13 December, `D-302`).** Pull request #17,
  GitHub CI green on all five jobs, merged into `main` as `f76b8a7`.
  Release `20261213T192238Z-f76b8a70937c` built from it and deployed to
  staging over `20261213T153528Z-8d1ef4032af8`: planned first (rollback
  class compatible, one migration added), a backup taken, the migration
  run, the checks passed. Then tried on staging itself in headless
  Chromium, on "Stream below the Red Peak": a drag across the picture
  went from view 1 to view 2 and opened nothing; a press on the picture
  opened the zoom view; Right there went to the other view; no page
  errors. The studio on staging was not signed in to.
- **The owner's own look (13 December).** He tried the refinements on
  staging and wrote: "everything has been tested in staging and is
  working great". He asked for everything to be merged into `main`; the
  one commit still outside it was this record (pull request #18). He did
  not say which browser had lost the button's words, so what caused that
  is still not known.
- **Verified:** `make ci` in full (2,361 PHP tests passed, 6 skipped; lint, types, PHPStan, the build, the release tool's own tests). The whole browser suite with one retry: 1,116 passed, 546 skipped, none failed, the shop projects included. New tests: the sentence left off the piece's page and kept for the home page; the tick saved; the tick's place, tooltip, words and placeholders in the studio, desktop and phone, with the accessibility check; the drag across the picture, a drag that is not a press, a press that opens the zoom view; the arrow keys and the edge swipe in the zoom view. One older test was brought up to date: the piece page's main picture is no longer the browser's to drag.
- **Looked at in the headless browser:** the piece's page mid-drag and
  after it (an upright view to one on its side), and the sentence's field
  with the tick, on desktop and phone.
- **Not verified:** real Safari, iOS and Firefox; real phones and touch;
  what had made the hero's button lose its words on the owner's browser.

## Merged into `main`, deployed to staging, and the catalog brought in as drafts (13 December)

The owner asked for everything since Phase 2 to be merged into `main` and
deployed to staging (`D-299`): pull request #14 pointed at `main` and
merged with a merge commit; #10 to #13 are included in it. This is not
the acceptance of Phases 3 to 5, which still waits for the exercise on
staging.

**Before the merge**, on `b05eaab`: GitHub CI green on all five jobs; the
whole PHP suite locally (2,359 passed, 6 skipped); a dry run of the real
Atelier Catalog package on development.

**The deploy.** The plan refused the first release built from `main`: the
migration that adds `photographs.face` had no review in
`database/migration-reviews.json`. The review was added (the release
before it works with the database as before), merged as pull request #15
after green CI, and the release built again from `main` at `8d1ef40`.
Staging runs `20261213T153528Z-8d1ef4032af8`: the deploy took its verified
backup, ran the one migration (33 run) and reopened; `status` is clean and
the home page and gallery answer.

**The catalog on staging**, by the
[steps](plans/atelier-catalog-sync.md#bringing-a-package-into-staging),
with the owner's SSH agent at his word:

- The starting data run again: Florals and People are there (`D-296`).
- A backup set made after that, `20261213T154909Z-821345`, kept on the
  host. **Not pulled** to the owner's machine: the folder for it
  (`~/cornelia-backups/staging`) does not exist and is outside the
  project.
- The package (`6d51f09d…`) copied to a private folder on the host; its
  `catalog.json` had the same fingerprint there, and all 253 files.
- Dry run: accepted, 130 would be made as drafts.
- Import: **130 made as drafts, complete; none incomplete, none left
  alone**, in just under seven minutes. Checked afterwards in the
  database: every piece a draft, none published, none with a web address,
  255 photographs; no photograph in the public folder; a second dry run
  says all 130 would be matched and none made.
- The copied package removed from the host; the site keeps
  `catalog.json` and `result.json` under its private storage.

**Published on staging** the same day, at the owner's word after he had
looked ("everything looks great… let's go ahead and publish"):
`atelier:publish --site=staging` published all 130 in eight seconds.
Checked: 130 published with 130 different web addresses, the one earlier
draft still a draft; `photos:reconcile` finds 255 public photographs in
place and nothing to restore or remove; the home page, the gallery and a
piece's page answer, and the gallery's photographs load. Staging has no
host password (`D-290`), so these pages can be opened by anyone with the
address; they carry `noindex` and `robots.txt` turns crawlers away. The
owner has not said the titles are final: **production is not to be
published until he does**, since a piece's web address comes from its
title there and does not change.

**Not verified:** the drafts as they look in staging's studio (it needs
the owner's sign-in). **The full local browser suite has not passed in
one run**: on the first, 963 passed, 10 only on a retry, 2 timing tests on
the public site failed (both passed when run alone), and the 172 shop
tests did not run because they wait for the other groups; a second run
for the shop group was stopped the same way by two other timing tests,
while a release was being built on the same machine. GitHub's browser
gate, a smaller set, passed on every commit.

## Turn it over chosen in the studio, and the studio's wording (12 December, night)

The owner's request of 12 December
([plans/turn-it-over-and-studio-wording.md](plans/turn-it-over-and-studio-wording.md),
`D-297`; the steward's build choices are `D-298` and are his to overrule).
**Built on `deployment-engineering` and tried on development. Not on
staging.**

- **Built:** each photo of a piece has a "Turn it over" button beside
  "Use as thumbnail". The first press marks the front, the second the
  reverse; the two are kept only as a pair, and a lone side is never
  saved. The home page shows one such piece, chosen at random at each
  view, from the pieces on the site whose front and reverse are both
  public. A photo's private label no longer has any effect on the site.
  One migration (`add_face_to_photographs`) adds the column and carries
  over pieces whose photo was labelled "Reverse".
- **Also built:** "Featured on the home page" sits directly under the
  title; a piece's page and the artwork list show a flag for Featured
  and one for Turn it over; the helper text of the piece screens was
  shortened as the plan's Part B sets out.
- **The imported catalog has no pairs.** The Atelier package sends no
  sides, so on development (and on staging after the import) the home
  page shows no Turn it over until pairs are chosen by hand in the
  studio.
- **Verified:** `make ci` passed on the finished tree (2,359 PHP tests, 6
  skipped; formatting, lint, types, PHPStan and the build). The three
  new browser tests passed in each of three runs (the buttons, keyboard
  and accessibility check on a draft; a piece on the site changing only
  at Save and then appearing on the home page; phone width). The guide's
  pictures were retaken (13 tests passed).
- **Looked at in the headless browser:** the retaken guide pictures of
  the piece's page, its photos, the Turn it over panel and the artwork
  list, and a picture of the pressed buttons from the browser test.
- **Not verified:** a complete pass of the whole browser suite. Three
  runs were made on a machine under heavy load (load average 20 to 30,
  swap full): the studio projects ran in full each time, but
  timing-sensitive public gallery tests failed, different ones in each
  run (7, then 8), and the last run was stopped by the session's memory
  guard. The seven of the first run passed when run alone; in the run
  with one retry all but one passed on the retry
  (`public-exhibition-footer.spec.ts:381` on the phone project failed
  twice there, having passed in the two runs before). **The shop
  projects (172 tests) ran in none of the three**, because they wait on
  the public ones; their specs use none of the changed wording. The
  whole suite should be run once more on a quiet machine
  (`make e2e ARGS="--retries=1"`). Nothing on staging. The studio was
  not opened with the imported pieces (it needs the owner's second
  factor).

## Atelier Catalog: the first package brought into development (12 December, night)

The owner's request of 12 December: build `atelier:import` and
`atelier:publish` as the catalog implementer's handover describes, and
load the first real package into the development site
([plans/atelier-catalog-sync.md](plans/atelier-catalog-sync.md), `D-294`,
`D-295`). **Built and tried on development. Nothing was done on staging,
and nothing is to be published on staging or production until the owner
says the titles are final** (121 of 130 are still marked proposed, and a
piece's address is made from its title when it is published).

- **Built:** both commands, with no migration; 72 tests, among them every
  one of the 37 shared example packages with the answer it expects.
- **On development:** the real package (`6d51f09d…`, 130 pieces, 255
  photos, 253 files, 211 MB) passed every check and was brought in in
  about five minutes: 130 drafts, all complete, nothing public. A second
  run would change nothing (dry run). `atelier:publish` then published
  all 130 in fifteen seconds, with 765 public photo files;
  `photos:reconcile` found nothing to put right. Florals and People were
  added as subjects first.
- **Looked at in the headless browser:** the home page, the gallery and
  one piece, at 1440 and 390 pixels: 130 pieces, no failed request, no
  console error, no broken picture.
- **Verified:** `make ci` passed on the finished tree (2,349 PHP tests,
  6 skipped; formatting, lint, types, PHPStan and the build).
- **Not verified:** anything on a host. The steps for staging are
  written ([plans/atelier-catalog-sync.md](plans/atelier-catalog-sync.md),
  Part A) and have not been run. The studio was not opened with the imported pieces (it needs
  the owner's second factor). No real save in the studio was made during
  an import; the tests imitate one.
- **For the owner:** the choices of `D-295`; Florals and People are now in the
  starting data (`D-296`, his decision; staging gets them when the
  seeders are run again after the next deploy); the catalog
  sends `support` and `medium` in lower case ("stone", "charcoal") and
  the site shows them as sent; the gallery shows the highest piece
  number first, because the pieces are published in number order.
- **A mix-up in the shared checkout:** this work was begun on a branch of
  its own, and another session's commit (`8004a57`) took its unfinished
  files and pushed them to `deployment-engineering`. Nothing private was
  among them. The work was finished on `deployment-engineering`.

## Private staging: installed (12 December, night)

The owner installed staging with the release tool (`c9786db`, release
`20261212T130419Z-c9786db985dd`), working through the runbook with the
steward. The server's key matched the one pinned on 11 December; the
preflight first refused because `DB_HOST` named the server instead of
`localhost` (the database user may sign in from `localhost` only), then
passed. `status`: 32 migrations, the database marked as staging, recovery
clean, no backups yet, the dump client present. Checked from outside:
HTTPS with `http://` redirected, `/up` 200, `robots.txt` disallows all,
pages carry `noindex`, `/studio` sends to the sign-in, the session and
XSRF cookies are `secure`.

**The site's starting words** (`D-292`, owner's request): a seeder fills
the home page's words, About, Contact, Commissions and first drafts of
the Shipping, Returns and Privacy pages where nothing is written, for
Cornelia and the owner to correct on staging; production is later seeded
from staging's edited database.

**The words as a seed package, on staging** (`D-293`, owner's request,
12 December, late): the words now live in `database/seeders/site-content`
and were given a final pass for warmth (privacy unchanged; nothing built
into the site's templates was changed). Release `74b8aa7` was deployed to
staging after a backup set (`20261213T040608Z-f60444`, on the host), and
`SiteContentReplaceSeeder` put the package over the earlier words; the
owner's account, his test piece and his other settings were kept. Checked
from outside: the pages answer 200 and show the new words.
**Found:** the deploy's check closed staging because commission requests
were on with no contact email in Site settings; with the owner's answer,
commissions were switched off there and the site reopened
(`recover --apply`). He then gave the contact email
(studio@corneliahull.com); it was set in Site settings, commissions were
switched back on, and `site:check-target` passes.

**Development reset for the catalog import test** (the owner's request,
13 December): the database was dumped and the photographs moved, not
deleted, to `backups/dev/20261213T001644Z/` (git-ignored; 144 pieces,
274 photographs, 1 person, 4 orders before), then `migrate:fresh --seed`
and `SiteContentSeeder`. Restoring is in that folder's `RESTORE.md`. The
pages were looked at in the headless browser (desktop and phone); the
home headline and welcome were shortened to fit the opening picture.

**Found:** the installation runs no seeders, so the roles, categories,
subjects and system pages were missing (`/about` 404), and the runbook did
not say how the first owner is made. Both are now in the runbook
(section 5, step 8), run over SSH. **Next on staging:** the cron entry,
the day-one data and the owner's account, then the acceptance of
section 7. **Then** the owner prepares the catalog's content in dev and a
seed of the site's own words (bio, home, contact, commissions, policies);
both are proven in dev before they go to staging.

## Private staging: installation prepared (12 December, evening)

The owner accepted the checkpoint (`D-288`, `D-289`, the race fix, the
host-matched results), kept the private pictures' caching as it is, and
authorised preparing staging. **Nothing contacted or changed the host,
Doppler or hPanel; nothing installed or merged.**

- **The runbook**, [staging-install.md](staging-install.md): how each of
  the owner's requirements is held in place, every setting for Doppler
  `stg`, what he does in hPanel, the operator's machine (his SSH agent,
  pinning the host's key, the private target file, the recovery key), the
  installation's commands, the hosted acceptance sequence (A to J), manual
  pruning, retention and restore drill, and what is still needed.
- **A blocker found and fixed in the application:** `site:check-target`
  refused any hosted target without a payment gateway, so staging with
  the shop off and no Stripe keys could not have been installed. It now
  accepts exactly that state (`15eba40`, `D-290`).
- **A focused review of the release tool** (target validation,
  extraction, secrets, installation, recovery) found one blocker: an
  installation was served before its checks ran. That and the other
  findings are fixed (`3cd203d`): settings checked before migrating and
  the full checks before serving; a failed first installation
  retryable; nesting and wrong website folders refused; lines below the
  `.htaccess` marker stop a deploy; `recover --resolve` for the owner's
  decision; interrupted unpacks and stray settings copies cleaned up;
  truncated dumps caught.
- **Staging open, for now.** The owner then chose to go without the
  host's password so Cornelia can review easily, and to reconsider it
  before real catalog content is loaded (`D-290`). The tool now reports a
  missing password instead of refusing; search engines are still turned
  away and the Studio keeps its own sign-in.
- **The owner's next step afterwards:** prepare the catalog's content
  load and prove it in dev, then move it to the installed staging.
- **New:** `install --check` (preflight, changes nothing), `settings`
  (for Stripe's test keys later), and `make release-remote`, which runs
  the tool with the owner's own SSH agent and reads Doppler into a
  private temporary folder (`254878e`, `D-291`).

**Verified** (12 December): the release tool's 179 tests and PHPStan; the
rehearsal with staging's own settings (shop off, no Stripe), 31 cases
passed, including the new preflight, the refused faulty install then
retried, a killed unpack, settings changes, an owner's password-protected
`.htaccess` kept and the deploy refused over lines below the marker, and
the owner's resolution; the deployment target tests; CI green at
`254878e`. **Not verified:** anything on the host, hPanel's exact
password lines, the host's dump client, the real Doppler `stg` download,
and the owner's own agent through the container.

## Private pictures, caching and the deployment capability (12 December, later)

The owner accepted the connection improvements and the deployment
checkpoint, and authorised the next steps. **Nothing merged, deployed or
changed on a host.**

- **The quote-send race fix** is now on `design-refinement-themes` too
  (`06f95da`), with its test; `deployment-engineering` took it by merging
  that branch, which brought no new change. CI passed on #13 and #14.
- **Private pictures only read the session** (`D-288`, [plans/database-connections.md §4.1](plans/database-connections.md#41-private-pictures-without-the-sessions-turn-built-d-288)):
  no turn, no write, no cookie; every access check still reads the
  database. Measured on a running instance: 7 queries a picture, all
  reads (was 12, 3 of them writes), and no cookies; connections
  unchanged. The permission cache is now read once per studio request,
  not twice. Ten tests cover sign-out, expiry, replacement, disabling,
  revocation, form tokens and remember-me.
- **Browser caching of private pictures** is documented with its
  alternatives and left at 10 minutes (§4.2). **The existing cache** is
  documented (§6): coordination and security, not content; it never
  opens a connection and cannot save one. No content caching proposed.
- **The deployment capability** (`D-289`, [tools/release README](../tools/release/README.md)):
  the self-checking helper, SSH and local transports, `status`, `plan
  --from-target`, `install`, `deploy`, `rollback`, `recover --apply`,
  `backup` with `--pull`, and a disposable rehearsal (`make
  release-rehearsal`): a target shaped like the account, MariaDB 12.3,
  cron and Apache. All 18 rehearsal cases passed: install, deploy with
  backup and migration, wrong target and stale plan refused, two
  operations at once, rollback and forward, a killed helper recovered, a
  failed backup, a set restored elsewhere byte for byte, a failed
  migration held paused. The rehearsal found two staging settings that
  `site:check-target` requires: `SESSION_SECURE_COOKIE=true`, and Stripe
  test keys or the shop off.

**Verified** (12 December): the whole PHP suite on the host-matched
MariaDB 12.3 at `197d20a`, 2,275 passed, none skipped (the 20-second idle
reconnections and the photo job outlasting the timeout included); the
release tool's 165 tests and PHPStan; GitHub CI green at `2f771f9`.
**Not verified:** anything on the host: its SSH quoting, its dump
client, LiteSpeed's handling of the `.htaccess` rules, its real
connection limit. Those, a fast scroll of the artwork list and several
people at once are staging acceptance checks.

**Not built yet:** the staging host key (to be checked with the owner),
running the tool with the owner's SSH agent (the dev image has no SSH
client), pruning old releases and backup sets, cleaning a crashed
unpack's partial folder, a `restore-drill` command (the drill exists as
rehearsal steps).

## Database connections and the host side of deployment (12 December)

The owner's assignment of 12 December: the hosting findings taken in,
the database connection limit (about 20 new a second for the account)
investigated and met, and deployment engineering continued toward
private staging. **Nothing merged, deployed or changed on a host.**

**Database connections** ([plans/database-connections.md](plans/database-connections.md)):
measured first, on the browser-testing instance. A cold view of the
Studio's artwork list was 31 requests and connections, up to 24 in one
second. Built: covers asked for only near the screen (now 7 on a desktop,
3 on a phone; scrolling peaks at 14–16 a second), versioned private
picture addresses, the home page reading its featured pieces once, and a
bounded, jittered retry of the host's refusal on connecting (`D-286`,
`D-287`). For the owner (§4 there): reading private pictures without the
session's turn, longer private caching, signed picture addresses and
persistent connections, each classified. The host's limit could not be
reproduced locally; the tests inject its exact refusal.

**Deployment** (`tools/release`, [README](../tools/release/README.md#the-host-side)):
the fixed front controller reading the private pointer, the gate (the
site's own 503, draining requests and cron runs in flight), activation
(settings copied in, caches, assets added and never removed, the
target's own `.htaccess` lines kept) and the cron wrapper, tested against
a fake target behind PHP's built-in server. Not yet built: the helper that
carries them to the host, `install` and `deploy` over SSH, and a rehearsal.

**A shop race, found by CI and fixed:** two presses of a quote's send
could interleave so that the later one withdrew the quote just sent to
the buyer, as replaced, with nothing in its place; the intermittent
`QuotesAtOnceTest` failure was this. Reproduced deterministically and
fixed by reading the quotes before the request (`QuoteSendingRecoversTest`).

**Verified** (dev stack, 12 December): `make ci` passes (2,256 PHP tests,
the six host-matched ones skipped; the release tool's 145). The whole PHP
suite passed on the host-matched MariaDB 12.3 (2,260) apart from two tests
that pinned picture addresses without the new version, since corrected and
passing there. The list's covers were checked in a headless browser at
two sizes. **Not verified:** anything on the host itself.

## Deployment engineering: checkpoint continuation (11 and 12 December)

The owner's checkpoint continuation of 11 December: draft pull requests
for the stacked branches, the hosting investigation's findings taken in,
server rendering off on hosted targets, and the remaining
host-independent work. **Nothing merged, deployed or changed on a host.**

**Pull requests.** #13 (`design-refinement-themes` into `phase-5-shop`)
and #14 (`deployment-engineering` into `design-refinement-themes`), both
drafts. CI's first runs: every job passed except Tests, which failed the
same two tests on both. `ProblemPagesTest` looked for `/build/assets/app-`
to show the error page asks for no script, but the built stylesheet is
also `app-<hash>.css`; it passed locally only because the dev server's
`public/hot` made the page ask the dev server. Fixed, and the PHP tests
now use the build whenever there is one, as CI does (`f0901bf`, on the
refinement branch). `QuotesAtOnceTest` counted one sent quote where CI
saw none, once; it passes locally and now prints the six results when it
fails. The release tool's new CI job passed on GitHub.

**Hosting.** The investigation's report (kept outside the repository) is
in [hosting verification](hosting-verification.md#observed-on-the-account-11-december-2026):
what was seen at first, what the owner changed that evening (staging its
own website, PHP 8.4, `sodium`, `proc_open`), and the web, database and
cron experiments he authorised. Decisions: `D-282` (no server rendering
on hosted targets at first), `D-283` (the shared account for private
staging only, provisionally), `D-284` (the target identity as built),
`D-285` (the activation candidate, proposed).

**Built** (details in [plan §10](plans/deployment-engineering.md#10-progress-and-the-hosting-checkpoint)):
encrypted, streamed backup sets; `plan` with migration reviews and
rollback classes; the lock, the journal and the recovery assessment;
`SITE_TARGET` with `site:check-target` and `site:mark-target`; a
disposable host-matched MariaDB ([host-matched-database.md](host-matched-database.md)).

**Findings for the owner.**

- **About 20 new database connections a second for the whole account.**
  The Studio's artwork list can ask for 30 thumbnails through PHP at once.
  The hosting report suggests a brief retry on that one connection error
  and lazy thumbnails; neither is built.
- **One Unix user for both sites** (`D-283`): staging code could read
  production's files.
- An unexplained token file in the account's home folder, readable by any
  PHP there; not opened.
- A backup set's plain description is not signed: without the private
  key, an edit to it is not caught (with the key it is).
- A CDN in front of production, untested; nothing on the account
  supervises a process, so the queue runs from cron.

**Verified** (dev stack, 12 December): `make ci` passes (2,247 tests, the
five host-matched ones skipped; the release tool's 134). The whole PHP
suite passes on the host-matched MariaDB 12.3 (2,252 tests). **Not
verified:** anything on the host itself beyond the hosting session's
experiments.

## Deployment engineering: the host-independent foundation (11 December)

The owner accepted the milestone (`D-280`), approved the Atelier
documentation with his clarification that even the first bundle needs a
receiving mechanism on the website (`D-277`, `9c5e39c`), and approved the
deployment plan (`D-281`). `design-refinement-themes` was pushed;
GitHub's CI runs only on pull requests and pushes to `main`, so it has
not run on that branch yet. `deployment-engineering` was made from it.

**Built:** the release tool in `tools/release/`, isolated from the
application: `build` and `inspect`, with 88 tests and PHPStan level 8, in
`make ci` and a new CI job. **Verified in the dev stack:** the archive of
`1bc7047` (10,410 files, 47.0 MiB unpacked, 12.4 MiB compressed, 32
migrations) passed inspection and the smoke check; a second build was
identical byte for byte; a copy with one changed byte was refused.
**Not verified:** the new CI job has not run on GitHub; nothing has
touched a host. Details and the checkpoint where the Hostinger findings
come in: [plan §10](plans/deployment-engineering.md#10-progress-and-the-hosting-checkpoint).

## Final engineering acceptance and deployment preparation (11 December)

The owner's assignment of 11 December: consolidate the closeout, conclude
the refinement milestone, and prepare the deployment work, without
starting it. **Nothing pushed, merged or deployed.**

**Repository.** `design-refinement-themes`, not pushed, on `phase-5-shop`
(draft #12), which stacks on #11 and #10; `origin/main` has Phases 1 and 2. The deployment strategy session's uncommitted proposal was committed
as it was, formatted only, on its own (`1ca193a`). The owner's direction
on it is in `D-270` to `D-273`, the plan in
[plans/deployment-engineering.md](plans/deployment-engineering.md).

**The verification record, reconciled.**

- **Four or five failures.** The closeout's final run had five failures;
  its record in [plans/final-refinement.md §8](plans/final-refinement.md#final-verification)
  lists all five. The handback's opening sentence counted four because it
  left out the tile drag, which failed once in a test unchanged by the
  closeout and passed six times when run again.
- **Fewer tests passed than before, without less coverage.** The whole
  run at `5e08e20` passed 1,098 of 1,623 tests; the run at `8be9f6d`
  passed 970 of 1,641. The suite grew by 18 tests (the review's three
  Studio tests on three viewports, six for the footer and nine for the
  home page, less the six of the removed comparison page). The
  difference in passes is the **172 tests that did not run**: the shop's
  three projects and its set-up depend on the public projects, and the
  footer test's failure on the tablet stopped them. The closeout's
  record of that run left this out. The gate below runs the whole suite
  again.
- **The timing corrections still catch what they are for.** With the
  narrow panel's height made to jump instead of easing, the home test
  fails; with the removal question's words made faint (3.11:1), the
  Studio's accessibility check fails, after waiting for the fade. The
  footer correction only lets go of pages still loading after a test has
  ended; none of its assertions changed.
- **WebKit's held upload** stays a requirement for real Safari before
  launch (checklist below).

**Final verification gate**, on the integration candidate (the code of
`4ab243e`, with the "Turn it over" squares; `efd2402` after it changes
one test), without repeating what was already established: Firefox and
WebKit were run whole at `8be9f6d`, so only the specs changed since were
run in them.

- `make ci` on `4ab243e`: passed; 2,239 PHP tests (51,286 assertions),
  formatting, lint, types and the build.
- A whole `make e2e` on `4ab243e`: **1,107 passed, 534 skipped, none
  failed and none left unrun**, the 1,641 tests with the shop's 172. The
  first attempt, on the code of `774bdfa`, failed two tests that judged
  by a fixed time on a loaded machine, which again stopped the shop;
  both were corrected (`fc5919d`): the narrow home page's recording
  waits for the change to begin, and the tile drag's photographs are held
  until the test lets them through, not for 1.2 seconds.
- Firefox, on the changed specs (the home page, the tile photographs, the
  styleguide's home components): 82 passed, none failed.
- WebKit, on the same specs: at `4ab243e` one failure, the narrow
  featured section's ease. Its recorded timings showed headless WebKit in
  the test container drawing one frame in 300 to 700 milliseconds while
  the section eases, so a single frame could span the whole
  420-millisecond ease; and the ease's slow start and end put a frame
  between within a pixel of either end, which the test's rounding hid.
  The test now counts a frame strictly between the two heights, and does
  not judge a change during which the browser drew no frame (`efd2402`):
  a narrower check, stated plainly. With the ease made instant it still
  fails in Chromium. WebKit then passed 123, none failed, and the ease
  test eight times of eight.
- The styleguide's "Turn it over" check counted three faces, as on a
  laptop; a phone shows two, and every face shown is still checked
  (`4ab243e`).
- The squares seen in pictures at 390, 834, 1,100, 1,280 and 1,536
  pixels (synthetic pieces, not committed): square, of one size, the
  photograph covering, the file chosen as tall as the square.

**Engineering acceptance assessment.** The refinement milestone is
ready for the owner's engineering acceptance on `efd2402`: every test in
the suite runs and passes in Chromium, the changed specs pass in Firefox
and WebKit, and the corrections made to tests are each stated with what
they changed and shown still to catch the fault they are for. What
remains is not a defect found but what this verification cannot reach:

- Real Safari, iOS, Firefox and Android, a screen reader and the other
  launch checks below. Real Safari should include the held upload and the
  featured section's ease, since headless WebKit here draws slowly while
  it eases (likely the container, not established).
- Six tests have needed timing corrections in two rounds; others like
  them may show only on a loaded machine. A whole run is a gate only
  when it reports **nothing left unrun**, since one public failure hides
  the shop's 172.
- Phase acceptance (Phases 3 to 5, `D-079`) still waits on staging and
  Cornelia's exercise; this is the branch's engineering acceptance, and
  the owner's to give.

**The owner's addendum (11 December).** After reviewing the website he
accepted the visual direction (`D-275`), with one last adjustment: the
two faces of "Turn it over" in squares of one size, each covered by its
photograph (`D-274`), built with the existing thumbnail frame and checked
by tests that the squares are square, equal, covered and never
stretched, while every other picture on the home page is still checked
whole. He asked that the deployment tool serve this site first (`D-270`),
and that server rendering be decided from what Hostinger's Node.js
support can actually do: its documentation is read, the account is not
([deployment plan §9](plans/deployment-engineering.md#9-server-side-rendering-on-hostinger),
`D-272`). He accepted the steward's other recommendations (`D-275`).

**Atelier Catalog** (`D-276` to `D-279`): the owner's catalog tool, renamed,
owns archive organisation, export preparation, destination mapping,
synchronisation and publication review; its first goal is a reviewed
export bundle applied to each target on its own. The website keeps its
authority over validation, photographs, identifiers, publication, slugs
and Studio edits. A bundle can be applied only through a bounded
receiving and application mechanism on the website, which comes first;
the authenticated synchronisation API follows. Neither is designed until
the Atelier integration proposal; a general importer on the website is
deferred. The workstream runs apart from the deployment work
([plan §7](plans/deployment-engineering.md#7-the-atelier-catalog-workstream)).

The featured panel's cross-fade on a quick second choice was not raised
in his review; nothing in the code shows a defect, so nothing was
changed.

### Readiness checklist for staging and production

| Before  | What                                                                                                                                                                                                      | State                                                                                                                                                                                     |
| ------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Staging | The read-only discovery of the host ([deployment-engineering.md §5.1](plans/deployment-engineering.md#51-read-only-discovery))                                                                            | Authorised 11 December; under way in a separate session                                                                                                                                   |
| Staging | The activation experiment, separately authorised (§5.2 there)                                                                                                                                             | Not done; owner's authorisation                                                                                                                                                           |
| Staging | The deployment tool built and rehearsed locally (workstreams 2, 4 to 8)                                                                                                                                   | Approved (`D-281`); `build` and `inspect` built and verified ([plan §10](plans/deployment-engineering.md#10-progress-and-the-hosting-checkpoint)); the rest waits for the host's findings |
| Staging | Target identity apart from `APP_ENV`, with the mail and Stripe rules for each target (`D-271`)                                                                                                            | Not built                                                                                                                                                                                 |
| Staging | The [staging plan](staging-plan.md) approved                                                                                                                                                              | Draft                                                                                                                                                                                     |
| Staging | HTTPS for the whole site (uploads and the Series list need a secure context)                                                                                                                              | Planned                                                                                                                                                                                   |
| Staging | Mail: a real sender on the site's domain and its name, a sending mailer, `MAIL_ONLY_TO` set; `site:check-mail` passes                                                                                     | Check built; mail not configured (as instructed)                                                                                                                                          |
| Staging | A rollback and a restore rehearsed on the host, with a backup copied off it                                                                                                                               | Not done                                                                                                                                                                                  |
| Staging | Stripe in test mode end to end (payment, webhook, refund)                                                                                                                                                 | Not done; only the fake gateway locally                                                                                                                                                   |
| Staging | Link previews with WebP pictures checked (`D-265`)                                                                                                                                                        | Not done                                                                                                                                                                                  |
| Staging | Cornelia's usability exercise (Phase 3 acceptance, `D-079`)                                                                                                                                               | Waits on staging                                                                                                                                                                          |
| Staging | Server rendering in production: kept, adapted or off, once the account has been read (`D-272`; recommended: off at first)                                                                                 | Documentation read; the account not yet                                                                                                                                                   |
| Launch  | AU-15 with the payment provider, and Stripe's test mode verified (`D-273`)                                                                                                                                | **Mandatory, not done**                                                                                                                                                                   |
| Launch  | Real Safari, including the held upload; real Firefox; iOS and Android phones; a screen reader (including notices after dialogs); contrast over the scenery; Windows High Contrast; a browser at the floor | Not done                                                                                                                                                                                  |
| Launch  | Email in real mail programs, and delivery (SPF, DKIM, DMARC)                                                                                                                                              | Not done                                                                                                                                                                                  |
| Launch  | `MAIL_ONLY_TO` unset on the production target; `site:check-mail` passes there and fails while it is set (`D-271`)                                                                                         | At launch                                                                                                                                                                                 |
| Launch  | Archive-generated alternative text with internal labels revised through Atelier's content preparation; descriptions written on purpose kept (`D-279`)                                                     | Atelier workstream                                                                                                                                                                        |
| Launch  | Live Stripe keys, tax, printing, retention and policy text (`D-168`)                                                                                                                                      | Owner                                                                                                                                                                                     |
| Launch  | Backups off the host, their destination, retention and recovery targets (`D-077`)                                                                                                                         | Owner                                                                                                                                                                                     |

**Readiness assessment.** Not ready for staging, and not expected to
be: of the staging rows only the documentation reading is done. In
order: the read-only discovery (the owner, changing nothing); approval
of the deployment plan (`D-270`), whose local work needs no host (the
artifact, the tool, a rehearsal on a disposable stack); the activation
experiment, separately authorised; then the staging install. Production
further waits on AU-15 and Stripe's test mode (`D-273`), the real-device
checks, mail delivery, and the owner's launch decisions.

## Final refinement: acceptance and engineering closeout (11 December)

The owner accepted the final refinement as the candidate for final
acceptance and asked for the last adjustments, an independent review and
a final verification. The record, the review's findings and what became
of each, and the verification are in
[plans/final-refinement.md §8](plans/final-refinement.md#8-acceptance-and-engineering-closeout-11-december).
**Nothing pushed, merged or deployed.**

- **Built:** AU-41 at six and seven; AU-42 alternative B; the wording
  decisions; the cart's made-to-order explanation proven; the email
  readiness check (`php artisan site:check-mail`); the two Radix
  packages removed; the browser support policy documented with sources;
  the importer's alternative text from the title.
- **Independent review:** nothing critical; one high (a trash
  confirmation that could not be closed while an upload was running) and
  four medium findings fixed, each with a test that failed on the old
  code; the rest recorded with their dispositions.
- **Verified (on `8be9f6d`):** `make ci` passed (2,239 PHP tests); a
  whole `make e2e` 970 passed and 2 failed, **and 172 did not run**: the
  shop's tests depend on the public projects, and the failure on the
  tablet stopped them (corrected on 11 December, below; the first record
  of this run left them out). Firefox 293 passed, none failed; WebKit
  453 passed and 3 failed. Of the five failures, three were tests that
  judged too early or too late, corrected in `774bdfa` and run again
  without a failure (Chromium 160, WebKit 75); one was the documented
  WebKit upload limitation; one, a tile drag, did not happen again in six
  runs. The guide's pictures were retaken (`1a9a4ae`).
- **Development data preserved:** 274 photographs, 142 pieces and 2 in
  the trash, alternative text and labels as they were, no pending
  migration.

**Left to the owner at the closeout**, and settled on 11 December (see the
section above): `MAIL_ONLY_TO` fails the production target (`D-271`); the
server-rendering check is deferred (`D-272`). Still open: rewriting the
imported alternative text that ends with labels before archive data is
published, now Atelier's content preparation (`D-279`); the featured
panel's cross-fade on a quick second choice (seen in code, not judged by
eye).

## Baseline verification of `design-refinement-themes` (10 December)

Authorised by the owner on 10 December, lifting the ban on automated
checks for this purpose: establish a verified baseline of the branch as it
stands (everything up to the audit's commit `789fb74`) before any audit
recommendation is chosen. Verification and regression repair only: **no
recommendation of the audit was built**, and nothing was pushed.

### Result

| Check                                                            | Result on the finished tree                                                                                                                                                                                                                                                             |
| ---------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `make ci`: build, `vp check`, `tsc`, Pint, PHPStan, PHP tests    | Pass. Build; 344 files formatted, 293 lint-clean; `tsc`; Pint; PHPStan no errors; 2177 PHP tests passed (50,353 assertions)                                                                                                                                                             |
| `make e2e`: the whole browser suite in Chromium, 1270 tests      | Pass on `d7a9f9f`: 810 passed, 460 skipped by design, none failed (27 minutes on a busy machine). Also all green earlier in the day on `9e2dc54` (17 minutes)                                                                                                                           |
| `make e2e-gate`                                                  | Not run on its own: its tests are part of the whole suite                                                                                                                                                                                                                               |
| `make e2e-browsers`: the focused selection in Firefox and WebKit | On `c746807`. Firefox: 183 passed, 60 skipped, none failed. WebKit: 301 passed, 62 skipped, 1 failed (the held upload, below). After the last changes to shared test code, the specs touched and the sample set-up again on `d7a9f9f`: Firefox 38 passed, WebKit 53 passed, none failed |
| `make guide-screenshots`, `make screenshots`                     | Not run: the first rewrites the committed pictures of the guide. Its spec's selectors were changed with package 5 and have never been run                                                                                                                                               |

Eight whole runs of the Chromium suite were needed. Two were green; in
the other six, between one and four tests failed, different ones each
time. Every failure was traced to a cause before anything was changed.

### What failed, and what was done

| Failure                                                                                                                                        | What it was                                                                                                                                                                                                                                                                                                                                 | Commit                                     |
| ---------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------ |
| `vp check`: 11 files not formatted                                                                                                             | Formatting. The refinement commits and the audit documents were written by hand under the ban. The formatter changed wrapping, class order and table padding only                                                                                                                                                                           | `2679d89`                                  |
| PHPStan: `PublicPage.php:89` calls `featured(1)`                                                                                               | **Implementation defect**, harmless in use: `D-228` took the parameter away and one caller kept its argument, which PHP ignores                                                                                                                                                                                                             | `be63f95`                                  |
| `StudioRouteAccessTest`, three tests                                                                                                           | Test definition: the two thumbnail routes of `D-216` were missing from the test's table of route parameters                                                                                                                                                                                                                                 | `be63f95`                                  |
| `PublicSiteTest`: featured picture 3000 wide expected, 2400 given                                                                              | Outdated expectation: the featured stage is given the largest public size, never the photograph as uploaded                                                                                                                                                                                                                                 | `be63f95`                                  |
| `artwork-thumbnail.spec.ts:436`: no authored thumbnail in Home's featured section                                                              | Outdated expectation: since `D-228` the authored thumbnail is in the picker's chips only, and the stage shows the whole photograph. The test now checks exactly that                                                                                                                                                                        | `6ecc1d0`                                  |
| `shop-studio.spec.ts:28`, phone: the artwork editor scrolls sideways by 118 pixels                                                             | **Implementation defect**, a real one. On a 412 pixel screen a published piece with unsaved changes shows the "View on site" note of `D-222`, and the page header's action could not shrink below the note's width. The action is now held to the header's width; seen afterwards at 412 pixels, the note wraps                             | `f566b82`                                  |
| `shop-made-to-order.spec.ts:538`, `shop-motion.spec.ts:157` (twice), phone                                                                     | Test targeting: the test clicked the middle of a series tile's link, which on a two-column phone tile is the row of photograph dots (the design of `D-223`). It now clicks the title                                                                                                                                                        | `f566b82`                                  |
| `artwork-filters.spec.ts:35`: two cancelled thumbnail requests; `artwork-thumbnail.spec.ts:436`: a 403 for another piece's photograph          | Test isolation. The first: the test's own next page load cancelled thumbnails still arriving, and the watcher forgave only fonts. The second: a photograph of another test's piece, withdrawn by that test between this page's render and the picture's request. This piece's own photographs are still required to arrive                  | `9e2dc54`                                  |
| Firefox `public-gallery.spec.ts:25` and `public-home.spec.ts:247`; WebKit `public-home.spec.ts:247` and `public-tile-photos.spec.ts:753`       | Test definitions that read differently in another engine: 44 pixels reported as 43.99998; a whole computed style compared where two properties were meant; `user-select` under its prefixed name; a sweep timed from before the press instead of from its first frame. The limits themselves are unchanged                                  | `c746807`                                  |
| `account-security.spec.ts:376`, phone, twice: one page load took the whole 30 seconds                                                          | Test infrastructure (`D-236`). PHP's built-in server ties a connection to one of four workers; the request that made all sixty samples kept a worker for 80 to 110 seconds, and a browser connection opened to it beforehand waited. Shown on the instance with idle connections: 4 of 16 waited. The samples are now made four per request | `445675d`                                  |
| `public-tile-photos.spec.ts:420`, `pages.spec.ts:185`, `public-motion.spec.ts:598`, `autosave.spec.ts:1109`, `public-theme-picker.spec.ts:389` | Time, not behaviour: long tests that take 20 to 28 of Playwright's 30 seconds with eight workers and ran past it with no assertion failing. A probe of the drag found no long script task: the time is painting in a browser with no graphics card. A test now has 60 seconds (`D-236`); three have 90                                      | `6ecc1d0`, `32a6600`, `445675d`, `d7a9f9f` |
| `artwork-filters.spec.ts:35`: "Drafts" chosen by keyboard, "All" applied                                                                       | Test race: arrow keys pressed before the opened menu had taken the focus; one was lost. The test now waits for the menu's focus. Nobody presses an arrow within a frame of opening a menu                                                                                                                                                   | `d7a9f9f`                                  |

No assertion was removed or loosened to get a pass. Where an expectation
changed it was replaced by what the approved design now does (`D-228`),
and the two forgiven request failures are named exactly: resources of the
test's own page left behind by its own next page load, and photographs
that are not this test's.

### The footer theme picker

The failure reported before this work was `public-theme-picker.spec.ts`
expecting the old row of five dots to the right of a single line of footer
links. That was **an invalid test assumption, not a layout defect**: the
test was rewritten with `D-225`'s single dot ("level with the last line of
links, however many lines they take") and passes in every whole run. The
footer was also measured on the test instance with sixteen links: at 1440,
1024 and 768 pixels the dot is level with the last line of links (3, 4 and
6 lines) and to the right of them; at 412 and 360 it is centred below
them; the open pill stays inside the window and nothing scrolls sideways
at any of the five widths.

### Development data

- **Not touched by the checks.** The development database and storage
  were fingerprinted before the first run and after the last (row count
  and checksum of every table but sessions, cache and jobs; file count
  and bytes of the public and private storage). Storage is identical (826
  public files). Of 44 tables, 31 are identical, among them photographs,
  series, pages, settings and people.
- **Thirteen tables changed, and not by a test.** Orders, shipments,
  payments, reservations, the activity log and three rows of artworks
  changed. The Studio's own activity log accounts for every change: in a
  signed-in Studio session from desktop Chrome on Windows, at 17:10 to
  17:23 and at 19:52 local time, order 2 was marked sent, two orders were
  placed (one cancelled by its buyer, one sent), and two untitled pieces
  were moved to the trash. The tests cannot sign in to the development
  Studio (it needs the second factor) and never address the development
  site. This is taken to be the owner's own use of the site that
  afternoon; that is an inference, for him to confirm.
- **Isolation, read in the code and configuration:** the PHP tests use
  the database `cornelia_test` and `tests/TestCase.php` refuses any
  database whose name does not end in `_test`; the browser instance reads
  `.env.e2e` (database `cornelia_e2e_test`, a database user with rights on
  that database only, its own storage volume) and
  `BrowserTestingInstance` refuses the same way.

### What remains

- **WebKit, `artwork.spec.ts:333` (the wizard's held upload):** failed
  once in two WebKit runs: the photograph released after a refused leave
  never arrived. It is the case
  [browser-testing.md](browser-testing.md#firefox-and-webkit) already
  records as unexplained in Playwright's WebKit, in a second test. Not
  changed. To be tried in real Safari.
- **WebKit, `public-theme-picker.spec.ts:389`:** the logo button was
  still disabled after 3 seconds once; passed three times of three when
  repeated. Counted as a slow run of a GPU-less engine, on that evidence
  only.
- **The machine.** The same suite took 16 to 17 minutes in the first five
  runs and 27 in the last, with tasks waiting for a processor a third of
  the time (pressure sampled during the run; memory was not short). Why
  the machine was slower is not known. The 60 second budget is what makes
  the suite indifferent to it; on a still slower machine use
  `ARGS="--workers=4"`.
- **Other keyboard steps like the one corrected:** `public-gallery.spec.ts:74`
  and `shop-buy.spec.ts:622` press an arrow soon after a menu opens and
  check the focus afterwards. Neither has failed. Left alone.
- **Not verified:** real Safari, real Firefox, a real phone or tablet, a
  screen reader, the real payment page, the guide's screenshots. The
  React hydration warning about ids under reduced motion, seen before
  this work, was not looked into and no test reports it.

### Where this meets the audit

- `AU-16` (check the unverified commits): done; its suggested guard was
  not added.
- `AU-44` (the phone caption of a made-to-order tile is as tall as its
  picture) is why the centre of that tile is a dot. Only the test was
  changed.
- `AU-66` (the cost of blur): the slow painting of drags and sweeps in a
  browser without a graphics card is consistent with it and proves
  nothing about real devices.
- The sideways scroll in the artwork editor is not in the audit. It was a
  regression against the Studio's own rule and was repaired.

## Design refinement — featured picker, exhibition components, made to order (`D-229` to `D-232`)

On `design-refinement-themes`, after `c5b5f43`. The owner's brief of 10
December. Built while every test, lint, format, static-analysis and
type-check command was forbidden; **checked since, in the
[baseline verification](#baseline-verification-of-design-refinement-themes-10-december)
above.** The notes below are as they stood when the work was handed
over.

| Commit    | What                                                          |
| --------- | ------------------------------------------------------------- |
| `6a8905e` | The featured picker at the section's lower left (`D-229`)     |
| `aaa570b` | Shared exhibition components; the gallery unchanged (`D-231`) |
| `c265e5c` | Made to order laid out as the gallery's companion (`D-232`)   |

- **Development data changed, as asked:** a sample short description on
  each of the three featured pieces (`D-230`). Provisional; not hers.
- **Seen in a headless Chromium by the builders:** the featured panel on
  the real Home at 1440, 1024, 3440, 768, 390 and 360 pixels; the gallery,
  a filtered gallery and an artwork page before and after the extraction,
  sixteen screenshots identical; made to order with its one real series at
  1440, 3440, 1024, 768 and 390, and with none, two and six series
  emulated in the page's data. The steward looked at five screenshots.
- **Not seen:** birch-shore, rose-dawn and meadow-stone for the new
  parts; the shop off; Firefox and Safari; a real phone.
- **Test definitions changed and not run then:** `site-home`,
  `public-home`, `shop-made-to-order` specs; `MadeToOrderTest`. All run
  in the baseline verification.
- **The design skill:** Anthropic's `frontend-design` skill was read from
  its public repository and followed for this work, within the approved
  design; it is not installed anywhere.

### The whole-site design audit: delivered, nothing implemented

Asked for by the owner on 10 December 2026 and delivered the same day:
[design-audit.md](design-audit.md) (`D-235`). It rates each area, lists
what should be kept as it is, and proposes 69 recommendations (`AU-01` to
`AU-69`) in six groups with a sequence of batches. It includes the
owner's adaptive footer scenery requirement (`D-233`, `AU-41`) and his
direction for made to order with nothing public (`D-234`, `AU-43`),
both evaluated and neither built.

- **Nothing in the audit has been implemented.** No source file changed.
  The next step is the owner's review; he chooses what is adopted.
- **How it was made:** eight auditors read the source and looked at the
  running site in a headless Chromium with their own scripts; the steward
  read all eight reports and re-checked the most consequential findings
  against screenshots or source. The public site was seen read-only on
  the development site; the Studio and the flows that write on the
  browser-testing instance, whose compiled scripts predate `a094f40`.
- **Not run for the audit:** any test, the linter, the formatter, the
  type-checker, a build, CI, or an accessibility scanner. Contrast figures
  are spot calculations. The ratings are judgements, not measurements.
- **Not seen:** a real phone or tablet, Safari, Firefox, a screen
  reader's speech, the development Studio (it needs the owner's second
  factor), the real payment page. The audit's section 9 has the full list.
- **Findings worth knowing before the review**, all unfixed: a quantity or
  note typed in the cart but not saved is left out of the order
  (`AU-01`); failures other than not-found have no presentation, wider
  than `D-163` (`AU-02`); the gallery's loader and the Studio's save queue
  can each retry without pause on a failure (`AU-03`); the answer to an
  action on an order or request can appear off-screen (`AU-04`); the
  header navigation wraps at 768 pixels (`AU-12`).
- **`AU-16` is done as far as the checks go:** the owner gave his word
  on 10 December and commits `a094f40` to `959d413` have been through the
  project's checks (the baseline verification above). The guard on
  `slides[shown]` that `AU-16` also suggests was not added: no check
  showed the fault, and it stays a proposal.
- **Revised by the owner on 10 December:** adaptive footer scenery
  (`AU-41`, `D-233`) is to be explored as an optional capability of the
  shared exhibition composition, from displayed item counts, thresholds
  and responsive CSS, not from measured page heights; he will drop it if
  it proves disproportionate. Not designed, not built.
- **Evidence:** the eight reports, their scripts and screenshots are in
  the owner's checkout only, under `storage/app/design-audit/2026-12/`
  (git-ignored, about 890 MB). They show artwork and must not be
  committed.
- **Left on the browser-testing instance:** fixtures named "Audit …"
  (pieces, a series, orders, requests, messages, people). Throw-away; the
  next `make e2e` removes them. Its shop settings were put back as found.
  The development database was only read.
- **A correction to the record:** the four decisions `D-229` to `D-232`
  and this document gave the owner's brief as 11 December; the commits
  that carried it out are dated 10 December. The dates now say 10
  December.

## Design refinement — packages 5 to 7 (`D-225` to `D-228`)

On `design-refinement-themes`, after `093642a`. The owner's brief of 10
December asked for three more packages and one correction, and forbade
every test, lint, format, static-analysis and type-check command until he
says otherwise. The code was written and formatted by hand; the only
feedback was the development site in a headless browser and its console.
**Checked since, in the
[baseline verification](#baseline-verification-of-design-refinement-themes-10-december)
above.** The notes below are as they stood when the work was handed
over.

| Commit    | Package                                                                   |
| --------- | ------------------------------------------------------------------------- |
| `a094f40` | 5. The footer theme picker is one dot that opens the pill (`D-225`)       |
| `d2fe2df` | The phone menu's close button: no ring for mouse and touch (`D-226`)      |
| `a023657` | 7. The home page's featured pieces as a carousel; studio mark (`D-228`)   |
| `6d21f5a` | 6. A drag sweeps the next photograph in behind a feathered edge (`D-227`) |

No migration and no change to stored data.

- **Seen in a headless Chromium by each package's builder** (the steward
  looked at a few of their screenshots, no more): the picker closed and
  open on Home and Contact at 1440, 3440, 390 and 360 pixels in
  morning-mist and blue-hour, by keyboard, under reduced motion, and with
  twelve footer links; the phone menu opened by mouse, touch and keyboard;
  the featured carousel on the real Home at 1440, 3440 and 390 pixels in
  both themes; the tile sweep on the real gallery by mouse at 1440 and
  touch at 390, both directions, below and above the threshold, reversal,
  wraparound, cancel, a slow neighbour, dots and keys.
- **Written and not seen:** the studio's "Featured on homepage" checkbox,
  its hint and the mark on the Artwork list (the studio needs the owner's
  second factor); a home page with no featured piece; the sweep on a tile
  with a masked thumbnail; birch-shore, rose-dawn and meadow-stone;
  Firefox and Safari; a real phone.
- **Test definitions changed and not run:** `public-theme-picker`,
  `site-navigation`, `public-tile-photos`, `site-home`, `public-home` and
  `artwork` specs; `PublicSiteTest`, `PieceThumbnailTest`,
  `PublicBoundaryTest`, `ArtworkScreensTest`.
  `artwork-thumbnail.spec.ts` was left alone and its home-page check may
  need changing, since the thumbnail now appears there only as a chip.
- **Seen and not looked into:** a React hydration warning about ids under
  reduced motion on `/contact` and `/gallery`, believed older than this
  work.
- **Run on 10 December with the owner's approval:** `make ci`, then
  `make e2e`; see the baseline verification.

## Design refinement — five painterly themes (`D-208`, `D-209`)

On branch `design-refinement-themes`, branched from `phase-5-shop`. Replaced
the three legacy vector SVG themes (`misty-lake`, `alpine-dusk`,
`winter-birches`) and `cairn.svg` with five painterly themes
(`morning-mist`, `birch-shore`, `rose-dawn`, `meadow-stone`, `blue-hour`),
`2424 × 756` (`3.21:1`) WebP panoramas (`hero.webp`, `shore.webp`,
195–468 KB each, down from ~930 KB uncompressed `hero.svg`), `SceneryStage`
Extended + Mist ultrawide dissolution via `@container scenery-stage`, the
quieter content-page shoreline footer (`scenery="quiet"`), Studio Site
settings support for five or more themes, and a reversible migration
remapping stored retired theme slugs.

- **Verified (automated):** `make ci` passes cleanly with only the five new
  themes (`2,058` PHP tests, `45,834` assertions; production build + WOFF2
  Bunny fonts, Pint, Larastan, `vp check`, `tsc`). `make e2e-gate` passes
  (`82` passed, `17` skipped by design, `0` failed, including smoke checks
  across all five themes and three viewports plus `pages.spec.ts:185 @gate`).
  `tests/Browser/shop-a11y.spec.ts` passes (`12` passed, `8` skipped by
  design, `0` failed; zero axe-core WCAG 2.1 A/AA findings across all five
  themes). An earlier full `make e2e` run passed `611` tests across all five
  themes (including `fonts.spec.ts`, `site-settings.spec.ts`,
  `site-home.spec.ts`, `public-empty.spec.ts`, `public-gallery.spec.ts`, and
  `public-a11y.spec.ts` with zero WCAG violations); its single failure was a
  transient 30s timeout in `pages.spec.ts:185` under 8-worker concurrency
  (subsequently green in `make e2e-gate`).
- **Verified visually (headless Chromium on `http://corneliahull.localhost:8000`):**
  Home in all five themes at `1440×900` (and `morning-mist` and `blue-hour`
  at `3440×1100` ultrawide), Gallery in `morning-mist` (`1440×900`,
  `3440×1100`) and `blue-hour` (`1440×900`), Contact content page with solid
  header and `quiet` shoreline footer (`1440×900`), and `/styleguide`. Two
  visual defects spotted during live inspection — Birch Shore's rectangular
  header blur edge and a 1px bottom-edge hairline on Gallery's scaled
  `<PageScenery>` wrapper — were fixed and confirmed gone in follow-up
  screenshots.
- **Not verified:** real Safari, real Firefox, physical mobile devices,
  screen-reader speech, and a full `make e2e` re-run after the two final
  visual polish lines (`birch-shore.css` header fade and `gallery.tsx`
  bottom-edge blend, both covered by `make ci` and live screenshot re-check).

### Public theme picker & home-logo cycling (`D-210`)

Added on branch `design-refinement-themes` (following commit `4da22d4`).
Studio -> Site settings now configures the **default theme** that new
visitors see first, while visitors can choose any theme from a compact
horizontal pill of coloured dots (`SiteThemePicker`) at the right end of
the footer links (`site_theme` unencrypted same-site cookie, validated
against registered slugs; `?theme=` still overrides outside production).
Clicking the Cornelia Hull wordmark navigates to `/` from other pages and
cycles through themes when already on `/`, throttled to at most once per
second via `sessionStorage` + an in-memory guard. `app.blade.php` now reads
`$siteTheme` from the current request (`ApplySiteTheme::themeOf(request())`)
instead of sticky `View::share`, closing a cross-request leak caught by the
new cookie test.

- **Verified (automated):** `make ci` ran all `2,060` PHP tests (`2,058`
  passed alongside clean `vp build`, Pint, Larastan, `vp check`, and `tsc`;
  the two failures were `ShopOffTest` expecting the earlier shared prop list
  without `siteThemes`, now updated, and a transient concurrency flake in
  `QuotesAtOnceTest` — both `ShopOffTest` and `QuotesAtOnceTest` then passed
  together: `11` passed, `443` assertions). In Playwright:
  `public-theme-picker.spec.ts` (`16` passed including `public-empty` and
  `public-samples`), `site-settings.spec.ts` (`9/9` passed), `site-home.spec.ts`
  and `site-navigation.spec.ts` across desktop/tablet/mobile (`125` passed
  including Tab focus indicators across the new footer dot buttons and 360px
  phone width), and `public-a11y.spec.ts` (zero axe-core WCAG 2.1 A/AA
  findings across all five themes and mobile).
- **Verified visually (headless Chromium on `http://corneliahull.localhost:8000`):**
  Inspected screenshots of the full shoreline footer pill picker on
  `morning-mist` (`1440×900`) and `blue-hour` (`1440×900`), the quiet
  content-page shoreline footer on `/contact` (`1440×900`), mobile footer
  wrapping at `390×844` (`final_step_106.png`, zero overflow), cookie
  persistence across `/contact`, and logo navigation (`/gallery` → `/`)
  followed by home-logo cycling (`morning-mist` → `birch-shore` →
  `rose-dawn`).
- **Not verified:** real Safari, real Firefox, physical phones, and
  screen-reader speech.

### Hero fade, Gallery → Home scenery transition, and logo cooldown UX (`D-211`)

Committed on branch `design-refinement-themes` (following commit `e9803e4`):

- **Gradual Home hero bottom fade & Gallery seam fix:** `SceneryHero`
  (`bleedBottom`) and `SceneryStage` (`extendedFade`) keep every `hero.webp`
  untouched and uncropped at its exact height while extending a `10rem`
  pixel-aligned mirrored reflection tail plus a `1rem` transparent safety pad
  below the hero (`container-type: size` / `100cqh - 11rem`) and dissolving the
  entire stage to true `transparent` via a multi-stop alpha `mask-image`
  (`--scenery-fade-h: 25rem`, starting at the same vertical position and
  extending softly behind `Featured`). Ending at `alpha = 0` `1rem` before the
  box edge eliminates the 1px GPU subpixel hairline that appeared at the bottom
  of Gallery's `scale(1.035)` backdrop.
- **Gallery → Home scenery transition fix:** Aligned Gallery's backdrop height
  and framing (`clamp(34rem, 54vw, 56rem)`, `SceneryStage variant="hero"
  extendedFade`) with Home, removed the outer un-faded gradient div, and hid
  leaving `PageScenery` immediately whenever both pages share scenery
  (`buildSceneryVariants` instant exit + synchronous `hidden` in `PageScenery`)
  so two hero backdrops never appear simultaneously.
- **Disabled home-logo cooldown with pre-paint cursor feedback:** Off the home
  page, the Cornelia Hull wordmark is always an enabled `SiteLink`
  (`cursor-pointer`). On the home page, it renders as a
  `<button data-brand-switcher>` backed by `useHomeLogoCooldown()`
  (`useSyncExternalStore` + one-shot `sessionStorage` marker) and a tiny
  pre-paint inline `<style>`/`<script>` in `app.blade.php` that sets
  `html[data-theme-cooldown]` before first paint, keeping the cursor a steady
  arrow (`cursor-default`) across SSR reloads without flashing `pointer` before
  hydration, then re-enabling with `cursor-pointer` once the cooldown expires.

- **Verified (automated):** `make ci` passes in a single run (`2,060` PHP tests,
  `47,215` assertions; production `vp build` + WOFF2 fonts, Pint, Larastan,
  `vp check`, `tsc`). Playwright (`make e2e` on `public-theme-picker.spec.ts`,
  `public-motion.spec.ts`, `public-home.spec.ts`, `site-home.spec.ts`, and
  `public-a11y.spec.ts`, plus `public-empty` setup project): `211` passed, `91`
  skipped by project filter, `0` failed — including `domcontentloaded`
  pre-paint checks on `html[data-theme-cooldown]`, `disabled` +
  `cursor: default` → enabled + `cursor: pointer`, always-enabled
  `cursor: pointer` link on `/gallery`, and frame-by-frame overlap checks
  confirming Gallery ↔ Home never draws two visible `.scenery-stage` layers.
- **Verified visually (headless Chromium on `http://corneliahull.localhost:8000`):**
  Directly inspected screenshots of `/gallery` scrolled to the backdrop bottom
  edge beside row 2 (`morning-mist` at `1440×900` and `1920×1080`, `blue-hour`
  at `1440×900`) confirming zero horizontal hairline, plus Home alpha-masked
  fade behind `Featured` (`morning-mist` at `1440×900` and `3440×1100`
  ultrawide, and earlier `birch-shore`, `blue-hour`, and `390×844` mobile),
  live single-scenery Gallery → Home handoff, and `data-theme-cooldown` /
  `disabled` lifecycle across reload.
- **Not verified:** visual screenshots of `rose-dawn` and `meadow-stone` after
  the extended fade edit (they share the identical token-driven `SceneryStage`
  component and passed `public-home.spec.ts`, `site-home.spec.ts`, and
  `public-a11y.spec.ts`), `make e2e-gate` / studio specs unrelated to these
  edits, real Safari, real Firefox, physical mobile devices, and screen-reader
  speech.

### Zero-reload smooth theme switching & refined desktop nav (`D-212`)

Committed on branch `design-refinement-themes` (alongside `D-211`, following
commit `e9803e4`):

- **Zero-reload, scroll-preserving theme switching:** Added
  `GET /themes/{slug}/manifest` (`ThemeManifestController`), returning the
  target theme's stylesheet URL, per-alias WOFF2 font CSS, scenery base,
  background colour, and resolved Home headline. `selectSiteTheme` in
  `resources/js/lib/site-theme.ts` preloads CSS, fonts, and visible WebP
  scenery before committing `site_theme` and swapping `<html>` + React state
  (`useActiveSiteTheme`, `useActiveSiteHeadline`) inside a `320ms`
  `document.startViewTransition` cross-fade (skipped under
  `prefers-reduced-motion`, with automatic reload fallback on network failure).
  `HandleInertiaRequests::version()` shares `|site` across public visitor
  themes so subsequent Inertia navigations keep smooth transitions while
  Studio ↔ Site and `?theme=` dev previews still force full loads. Removing the
  reload also removes the need for any `<head>` cooldown script and keeps the
  Home logo `disabled` (`cursor-default`) cleanly with zero cursor flicker.
- **Refined desktop navigation (`SiteNav`):** Replaced the static active
  underline in `SiteHeader` with a feathered radial glow behind the active page
  that fades from the old link, glides to the newly selected link, and blooms
  briefly on arrival (`@keyframes site-nav-bloom`), paired with a slightly
  thicker, fuzzy charcoal-textured SVG underline rail driven by a
  velocity-preserving spring (`requestAnimationFrame`) that glides fluidly to
  whichever nav item is hovered or keyboard-focused (and serves as the keyboard
  focus indicator on desktop nav links with no rectangular focus box). Pure
  theme tokens; respects `prefers-reduced-motion`.

- **Verified (automated):** Full `make ci` passes in a single run (`2,062` PHP
  tests, `47,241` assertions; production `vp build` + WOFF2 fonts, Pint `691`
  files, `vp check` `272` files with `0` warnings, Larastan `496` files, and
  `tsc --noEmit`). Playwright (`make e2e` on `public-theme-picker.spec.ts`,
  `site-home.spec.ts`, and `public-a11y.spec.ts`, plus `public-empty` and
  `public-samples` setup): `154` passed, `67` skipped by project filter, `0`
  failed (zero axe-core WCAG findings across all five themes, charcoal nav
  underline verified as the desktop Tab focus indicator with `outline-style:
  none`, zero-reload footer switching and scroll anchoring verified, and
  single-scenery Gallery ↔ Home handoff verified). Earlier Playwright runs on
  the same branch also passed `fonts.spec.ts`, `public-motion.spec.ts`,
  `public-home.spec.ts`, and `site-navigation.spec.ts`.
- **Verified visually (headless Chromium on `http://corneliahull.localhost:8000`):**
  Inspected live `1440×900` screenshots of the feathered active nav glow,
  charcoal-textured hover/focus underline (including keyboard `Tab` focus on
  `Commissions` with no focus box), `morning-mist` overlay and solid `/contact`
  headers, `blue-hour` dark Home, and `rose-dawn` `/gallery`; verified
  zero-reload footer theme switching preserves scroll position at the footer
  (`0–1px` delta) and Home logo cooldown stays `disabled` (`cursor-default`)
  without flashing pointer.
- **Not verified:** real Safari, real Firefox, physical mobile devices, and
  screen-reader speech.

### Artist signature header logo (`D-213`)

Added on branch `design-refinement-themes` (following commit `a357722`):

- Replaced the text wordmark in `SiteHeader` with Cornelia Hull's actual
  brushstroke signature (`resources/images/cornelia-signature.webp`, `1024 × 465`
  lossless WebP alpha mask, `24.6 kB`, bundled and content-hashed by Vite)
  using CSS `mask-image` filled with `var(--foreground)` and `sr-only`
  `siteName` text for screen readers and accessible link/button names.
- Added `--scenery-logo-shadow` to all five theme stylesheets (`morning-mist`,
  `birch-shore`, `rose-dawn`, `meadow-stone`, `blue-hour`), `:root` fallback
  and `.site-brand-signature*` component classes in `resources/css/app.css`
  (with `forced-colors: active` support), styleguide token readout in
  `colour-swatches.tsx`, and documentation in [theming.md](theming.md). Overlay
  headers apply the contour-hugging `drop-shadow(...)` halo matching each
  theme's `--scenery-text-shadow`; solid content-page headers render cleanly
  with no glow.

- **Verified (automated):** `make fix && make types && make build` (Pint `691`
  files, `vp check` `272` files with 0 warnings, Larastan `496` files,
  `tsc --noEmit`, Vite build bundling `cornelia-signature-*.webp` at
  `24.63 kB`), PHP tests (`ThemeTest`, `ReservedPathsTest`: `26` passed, `253`
  assertions), and Playwright (`public-theme-picker.spec.ts`, `site-home.spec.ts`,
  `site-navigation.spec.ts`, `public-home.spec.ts`, `public-a11y.spec.ts`: `189`
  passed, `71` skipped by project filter, `0` failed — including theme ink
  recolouring, overlay `drop-shadow` vs solid `filter: none`, Tab focus
  indicators, 360px overflow, and zero axe-core WCAG 2.1 A/AA findings across
  all five themes).
- **Verified visually (headless Chromium on `http://corneliahull.localhost:8000`):**
  Inspected live screenshots of Home (`morning-mist`, `birch-shore`, `blue-hour`
  dark at `1440×900`), Contact solid header (`blue-hour` at `1440×900`), and
  Home mobile (`rose-dawn` at `390×844`) with zero console or page errors.
- **Not verified:** full `make ci` (intentionally skipped at owner's request
  before handing off remaining edits), real Safari, real Firefox, physical
  mobile devices, and screen-reader speech.

## Phase 5 progress

On branch `phase-5-shop`, made from the Phase 4 branch
([plan](plans/phase-5-shop.md), `D-164`). Local only, on the fake
gateway. **The Stripe implementation is written and nothing has been
tried against Stripe** ([stripe.md](stripe.md)).

| #   | Package                                                                                                    | State                                                                                                                                                                                                                                                      |
| --- | ---------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Data model, states, gateway interface, fake gateway                                                        | Built (`D-181`); 105 new PHP tests; applied to the local database without changing a piece                                                                                                                                                                 |
| 2   | Checkout lifecycle, webhook, reconciliation                                                                | Built as services and one webhook address (`D-182`); every integrity case of the plan's section 7 has a named test except quotes (package 7)                                                                                                               |
| 3   | Independent security review of 1 and 2                                                                     | Done; every finding fixed and re-tested (`D-183`)                                                                                                                                                                                                          |
| 4   | Cart, artwork page, checkout, the buyer's page, shop settings, pages added in code                         | Built (`D-184`); bought end to end in the browser against the test payment page, on three window sizes                                                                                                                                                     |
| 5   | Orders in the studio, parcels, a buyer cancelling her own unpaid order, emails about orders                | Built (`D-185` to `D-188`); the journey from purchase to "Sent" run in the browser                                                                                                                                                                         |
| 6   | Made-to-order series with styles and photographs, the buyer's note, buying directly                        | Built (`D-189` to `D-193`); a series made in the studio and bought from in the browser. Series approved first hand off to Contact until package 7                                                                                                          |
| 7   | Requests for a series piece and for a commission, quotes with an invitation to pay, Requests in the studio | Built (`D-194` to `D-198`); request to quote to payment to order run in the browser                                                                                                                                                                        |
| 8   | The Stripe implementation of the payment interface, an operator's check command, [stripe.md](stripe.md)    | Written from Stripe's documentation (`D-199` to `D-203`). **Unverified against Stripe: no account, key or call exists**                                                                                                                                    |
| 9   | Guide, usability exercise and final review                                                                 | Guide chapters 13 to 17 with pictures and the exercise's shop tasks written (tasks proposed, for the owner to confirm; not run). Second independent review done and its findings fixed (`D-204` to `D-207`). **The fixes were not independently reviewed** |

- **Verified for package 1:** `make ci` (1,476 PHP tests); two database
  connections trying to hold one original: the second waits, then is
  refused by the database's own rule; the migrations go down and up; the
  142 local pieces and 267 photographs are identical before and after;
  the photo browser specs still pass.
- **Verified for package 2:** `make ci` (1,549 PHP tests). No call to
  the gateway happens with a database transaction open: the fake gateway
  refuses one, in every shop test. Two buyers of one original, and of
  the last print, are taken one at a time. A webhook and a
  reconciliation run for the same checkout, and two runs at once, change
  the order once. Eight kinds of forged message are refused before any
  shop table is read.
- **Known limits of package 2:** the concurrency tests run in one
  process (the first request is real code stopped mid-transaction on a
  second connection; a true wait-then-go-on was not exercised). An order
  that needs attention has no closing action until the studio screens
  exist (package 5). A piece sold through the shop cannot be put back on
  sale by hand until then. The "paid" notice to other code is not
  durable if the process dies at that instant; emails must be derived
  from the order's state (package 5).
- **Independent review of the payment core (7 – 8 December).** A
  reviewer who wrote none of it, and was not shown its author's own
  doubts, tried to break it with two to nine truly separate processes
  per case and 49 deliberate breakages. **Found no way** to sell an
  original twice, to mark an order paid on facts that are not its own,
  or to release a hold while its page could still be paid. **Found and
  now fixed,** each with a test that failed first: print stock could
  oversell where the database's isolation level cannot be set (High);
  paying an order could deadlock with others starting checkouts on the
  same piece and size; the "paid" notice was lost if the process stopped
  at that instant; a checkout the gateway never answered could hold a
  piece for ever; reconciliation stopped for good after one message
  failed 65,535 times; anyone could hold any original for free again
  and again (all Medium); seven lesser matters. Of the 49 breakages 34
  were caught by the tests as they stood; five real gaps are now
  pinned. The process-against-process tests are kept in `make ci` (13
  tests, about a minute).
- **After the fixes:** `make ci` passes (1,593 PHP tests); the parallel
  tests passed three times running.
- **Not re-reviewed:** the fixes themselves were checked by the tests
  and by the steward, not by a second independent reader; the whole is
  reviewed again in package 9.
- **Package 4 verified:** `make ci` (1,677 PHP tests); the full browser
  suite once green (553 passed). In the browser, on a laptop, tablet and
  phone window: an original bought through to Sold on its page and in
  the gallery; prints bought until the size sold out; a payment page
  abandoned and returned to; a second visitor told someone is paying,
  then buying when the first let it lapse; a lost payment message found
  by the order page itself; a price changed between cart and checkout.
  With the shop off the site is as before (no price in any response, the
  shop's addresses "not found"). The automated accessibility check on
  the new pages in three themes: no finding left. Screens looked at by
  the builder at three widths.
- **After the second review, verified:** `make ci` (2,052 PHP tests);
  the full browser suite green on its fourth run (618 passed). The
  three earlier runs failed on an assertion of changed wording, on the
  new address-based limits stopping tests that share one address (now
  off on the test instance, proven in PHP), and once on a test that
  pressed two "Add to cart" buttons without waiting (the test now
  waits; the builder believes two posts raced in one session and did
  not prove it).
- **The two browser-test timeouts.** `public-gallery.spec.ts:185`:
  **cause proven and fixed.** The helper that loads the whole gallery
  scrolled back before the next batch arrived, so pictures below were
  never fetched; reproduced five times in five with that ordering,
  fixed in the helper, with a test. `account-security.spec.ts:376`:
  **explained, not removed.** A probe showed the test server strands
  connections behind the 70-second request that loads the sample
  artwork; the real fix is to load the samples off a web worker, and it
  is not made. It can recur.
- **Open after the second review:** (1) the new "Send the invitation
  again" notice was not looked at in a browser. (2) Playwright still
  writes an `error-context.md` for a failed account-security test;
  nothing uploads it (CI keeps no artifacts), but it should be checked
  against the no-secrets rule. (3) How the mail ceilings add up against
  the host mailbox's daily allowance is not worked out. (4) Left for
  the owner's judgment: the studio's Home lists only draft pieces under
  "Needs your attention", not orders or requests; "To refund" names the
  item's price and says nothing about shipping; the artist's first name
  is written into public pages and emails.
- **Package 8 verified:** `make ci` (1,997 PHP tests) against a
  hand-built stand-in for Stripe made from its reference, **not a
  recording**: every mapping rule of `D-200`, every signature case, a
  replayed opening request identical byte for byte, no call inside a
  database transaction, the key rules, and no secret in any log or
  error. Eight contract tests run against both the test gateway and the
  Stripe implementation. The browser suite was not rerun for this
  package.
- **Package 8, not verified, and it cannot be without a Stripe test
  account:** everything about Stripe's real behaviour. In particular
  whether a repeated request is checked before its remembered answer is
  returned; what closing a page that is not open answers; whether a
  page just made is at once in the list; the names of several request
  fields that Stripe has changed (the list of payment methods, where
  the shipping address is found); whether Stripe's wait of ten seconds
  for the site's answer to a message is met, since the site asks Stripe
  back while answering; and Stripe Tax end to end. The checklist and an
  empty results table are in [stripe.md](stripe.md).
- **Package 7 verified:** `make ci` (1,892 PHP tests), including real
  processes at once: six presses of "Send" write one quote and one
  email; several presses of "Pay" make one order; a withdrawal against a
  payment never leaves a withdrawn quote with a live order. The full
  browser suite green on its sixth run (615 passed). In the browser: a
  request for a series piece, a quote written and sent, the invitation
  read from the test mail catcher, paid on the test payment page, the
  order linked to its request; a commission declined with a message;
  replaced and withdrawn quotes. Twelve of the new screens were looked
  at by the builder at three widths.
- **Open after package 7:** (1) **Two unexplained timeouts recurred
  under the full suite and are not resolved:**
  `account-security.spec.ts:376` (phone window, dark; seen twice now;
  that spec keeps no trace) and `public-gallery.spec.ts:185` (phone
  window). Each was the only failure of its run and passed in the runs
  around it. (2) The first four other runs failed for known reasons:
  changed facts in older specs, and the 1020 fault of `D-198`, found
  and fixed. (3) How a "too many tries" refusal looks to a buyer or in
  the studio has not been looked at. (4) The Commissions page of her
  words is made when the site is deployed; on the owner's dev site it
  does not exist yet, and `/commissions` works without it. (5) The
  page shown after a request is sent links to the requester's own page
  and is not marked "do not store". (6) Studio routes with an unnamed
  rate limit share one counter per person. (7) The email texts were
  read as plain text, not in a real mail program.
- **Package 6 verified:** `make ci` (1,821 PHP tests); the full browser
  suite green on its third run (597 passed). In the browser, at three
  widths: the studio makes a series with two styles and photographs and
  puts it on the site; a visitor chooses a style (the main picture
  changes, the address carries it, a reload keeps it), writes a note,
  edits it in the cart, has a refused note answered, and buys; the
  studio's order shows the style, the note and "to make". Six of the
  new screens were looked at by the builder; the rest only by the
  automated checks.
- **Open after package 6:** (1) one test in `account-security.spec.ts`
  (phone window, dark) timed out once at 30 seconds while other work ran
  beside it; no trace was kept and the cause is **not known**. (2) A
  package 5 test failed once on a cancelled request: the buyer's order
  page asks by itself, and the test left it by a whole page load; that
  one test now ignores exactly that request. (3) The cart fix of `D-193`
  was tested after the fix only; the old behaviour is known from reading
  the code. (4) A paid order whose cart had changed leaves the paid
  original in the cart, shown as Sold. (5) The note's character count is
  announced to screen readers as it changes and may be too talkative;
  not tried with one. (6) The owner's dev site has no series: samples
  are added only by `make demo-series`, which he runs if he wishes (it
  adds "Made to order" to the site's menu; `--remove` takes them away).
- **Package 5 verified:** `make ci` (1,758 PHP tests), including six
  actions each run by six processes at once and done once; the full
  browser suite green on its second run (573 passed). In the browser: a
  purchase appears first in the studio's list as "To send", is marked
  sent with a tracking number, and the buyer's page says Sent; a wrong
  amount is explained and settled with a note; an unpaid order is
  cancelled from the studio, from the buyer's page and from the cart; an
  editor cannot reach orders. The confirmation and sent emails were read
  in the test mail catcher.
- **Package 5, not looked at by a person or the builder:** the other
  four emails outside the test mailer; the artwork editor's shop lines
  and print counts in a browser; the cancel dialog and buyer's cancel
  screens beyond the automated checks; the copy buttons; the email
  listener on the real queue with retries.
- **Open after package 5:** (1) an order whose buyer finished the
  payment page but whose payment failed with no money taken has no way
  to end with the test gateway; to be settled when Stripe's behaviour is
  known (package 8). (2) A lost dispute, and a refund later undone at
  the provider, do not change the order's status on the site.
  (3) Whether an order paid as its quote was withdrawn is honoured or
  refunded is a business choice. (4) The first full browser run failed
  one shop test on two window sizes: a picture and a script still being
  fetched were cancelled by leaving the page. The traces show that; the
  shop tests' watcher now excuses pictures and scripts cancelled by a
  page load begun after them, as it already did fonts. That widens what
  those tests tolerate. (5) After a wrong-amount order the buyer's cart
  still shows the piece, and in one scripted run her "Check out" was
  disabled for the next piece; **not investigated yet**. (6) An editor
  can tell whether an order number exists (refused, against not found).
- **Open after package 4:** (1) two existing gallery tests failed once
  in five full runs, while studio tests were changing published pieces
  as the gallery was measured; the cause is inferred, not proven, and
  nothing was changed for it. **Not resolved.** (2) The browser's
  console shows a 409 on each move to the payment page; harmless, the
  framework's way of leaving for another site. (3) After her payment
  page lapses a buyer waits about ten minutes before checking out with
  the same original (`D-183`), and a buyer who changes her cart after
  starting to pay waits for her own unpaid order to lapse; a "cancel my
  unpaid order" action would remove both waits and is not built.
  (4) In production the shop cannot be turned on until the Stripe
  implementation exists (package 8).
- **Not verified:** any database but MariaDB 11.8; Stripe's shortest
  page life (30 minutes) and how long its idempotency keys last (about a
  day), both to be read from its documentation in package 8.

## Phase 4 progress

On branch `phase-4-public-site`, made from the Phase 3 branch
([plan](plans/phase-4-public-site.md), `D-124`). Built: home, gallery with
collection and subject filters, artwork pages with view selector and
zoom, her pages, themed "not found", sample artwork command (`D-130` to
`D-132`). On 6 December the owner authorised the rest (`D-136`): contact and
inquiries, the motion system and page transitions (`D-137`), share
images, the sitemap, and development data drawn from the real archive
(`D-138`). The work is planned in sections 10 to 12 of the plan.
Built since: `demo:catalog` (`D-139`), run for real on the owner's
machine with 36 pieces and 78 photographs; a repeat run changed nothing.
Its `--all`, `--remove` and `--restore` are tested on a made-up archive
only.

- **Verified:** a marker planted in every private field appears in no
  public response; each state of piece and photograph is shown or "not
  found" as the rule says; the browser suite on three viewports, home in
  all three themes. The steward looked at the home page screenshots.
- **Independent review of the boundary:** nine deliberate breakages of
  the boundary were all caught. Two Low findings (a photograph's record
  number on public pages; the subject filter confirming a hidden
  subject) and two test gaps were fixed. Not reviewed: the public
  JavaScript bundle's contents; the web server's caching of photo files.
- **Without JavaScript** the public pages show nothing but a plain
  notice that the site needs it, on the test instance and on the host:
  neither renders pages on the server (the host has no Node). Title,
  description and share tags are in the first response. Checked in the
  browser with scripts off (`D-151`). Whether to add server rendering or
  prerendering is a pending owner decision.
- **Not verified:** the host serving `public/storage`.
- **Known:** on a phone a very wide piece is drawn whole but small on
  the home page.

### Phase 4 measurements (7 December, `D-162`, `D-179`)

- **Whole archive imported locally.** 142 pieces and 267 photographs
  (106 and 189 new) in 4.5 minutes, about 0.9 GB under `storage/`, none
  of it in git. A second run changed nothing. The archive's 1,121 files
  were listed before and after and are unchanged; it is mounted
  read-only. The 36 earlier pieces are byte-identical. No piece made by
  hand existed, so that protection rests on the made-up-archive test.
  **Inferred details:** no piece was given a year, dimensions, price or
  description; all are "not for sale". What was inferred is marked in
  each piece's private note under its own heading. The studio's list and
  the public pages carry no marker: acceptable only because this data
  never leaves the owner's machine (`D-139`).
- **Gallery with 142 pieces**, against a production build, on a laptop
  window, a phone, and a phone slowed four times on a slow network.
  Further batches (0.1 – 0.2 s), filtering, layout (about 1 ms), memory
  and Back with the scroll position restored do not get worse from 24
  pieces to 142; the server makes the same 17 – 19 queries whatever the
  page. **One defect fixed:** phones were downloading pictures about
  three times too wide (3.41 MB to 455 KB of artwork on first load).
  **Open, not changed:** the scenery's weight (`hero.svg`, 930 KB before
  compression; whether the host compresses is unknown); scrolling at
  13 – 20 frames a second on the laptop window under the glass panel's
  blur, in software rendering only, the same with 24 pieces as with 142
  and unverified on real hardware; on a slow network the footer shows
  before the next pieces arrive; after choosing a filter by keyboard,
  focus goes to the top of the page.
- **Automated accessibility check** (axe-core): every kind of public
  page in three themes, and ten studio screens, in every `make e2e`.
  Public pages: no violation. Studio: one rule failed on two screens and
  was fixed by rewording eight spoken labels. Nothing is excluded. The
  checker could not judge contrast on 4 to 31 elements per public page
  (words over the scenery and the glass panels); a person must.
- **Firefox and WebKit** (`make e2e-browsers`, by choice only): Firefox
  142 passed, WebKit 215 passed; no defect of the application was
  confirmed. **Two things are unexplained and skipped, not resolved:**
  the checker crashes pages in Playwright's Firefox; and in Playwright's
  WebKit a photograph being sent arrives empty about twice in five when
  a link is pressed and refused meanwhile. If the second is WebKit's
  doing, a Safari user would have to choose that photograph again.
- **Still for a person, before launch:** keyboard and screen reader;
  contrast over the scenery; real Safari on HTTPS (trusted device, an
  interrupted upload, dragging a photograph); real Firefox; scrolling on
  a real phone and laptop.

### Review of the motion architecture (7 December, `D-160`)

A reviewer who wrote none of it read the motion system against the
owner's requirements, one by one. **No redesign is needed; nothing about
how it looks was changed.** Every requirement is met, apart from the
items already recorded (`D-145`, the right-hand turn waiting for its
page, Firefox, Safari and screen readers).

- **Two gaps that Phase 5's pages would have met, closed:** a page that
  read the next page's details while leaving could empty the whole site
  (reproduced, then fixed with `useOwnPage()`, a lint rule and a boundary
  round the leaving page); a change of address always rebuilt the page,
  which a form with one address per step could not survive (reproduced,
  then fixed with a transition `group`). Described in
  [motion.md](motion.md).
- **Verified:** both failed in browser tests before the fix and pass
  after; `make ci` (1,334 PHP tests); the full browser suite once (452
  passed, none failed).
- **Left open:** an error in the _current_ page still empties the site,
  as before; a boundary there needs an error page, which is a design
  matter. A timer or a repeated check on a leaving page must still ask
  `useIsLeavingPage()`; Phase 5's order page must.
- **For the refinement milestone (`D-158`):** the values themselves;
  theme overrides do not reach the styleguide's reference; the scenery's
  timing sits outside the override order; expanding a piece from its
  gallery tile needs a carrier that does not exist yet.

### Motion and page transitions (`D-137`)

Built on 6 December, not yet reviewed by the owner; reviewed
independently the same day (see the review below): motion tokens, named presets and page transitions between the public
pages, a motion section with a playground in the styleguide, and the
shared components' timing moved to the tokens. Described in
[motion.md](motion.md); the steward's choices are `D-140` to `D-145`.
The gallery's grid no longer leaves a hole where one batch of pieces
meets the next (`D-144`).

- **Verified in the browser suite** (`public-motion.spec.ts`, desktop,
  tablet and phone, repeated five times): after home, gallery, a piece,
  Back, Back and Forward exactly one page is shown, whole and usable, in
  the same header and footer; quick successive visits end on the last
  page only; an address opened directly is visible with no entrance; a
  filter and "More pieces" play no page transition; while a slow answer
  is on its way the page stays in use; scroll goes to the top of a new
  page and back to the visitor's place on Back; focus leaves the page
  that went; views and zoom work by keyboard after arriving from the
  gallery; under reduced motion no frame shows a page dimmed, moved or
  kept; every preset and the playground in the styleguide.
- **Automated, 6 December:** `make ci` passes (1217 PHP tests, 16057
  assertions); `make e2e` passes (405 passed, 243 skipped by design).
  The first `make ci` failed one boundary test: the page's address had
  been written into the server-rendered markup, so a hidden piece's "not
  found" differed from an unknown address. The address was removed.
- **Looked at:** frame sequences of home to gallery, gallery to a piece,
  Back, and gallery to home on desktop and phone, and the two turning
  presets in the styleguide, on the local site with the archive's pieces.
- **Not verified:** the About page's turn on a real About page (none is
  published locally, and the test instance's is a draft other tests rely
  on); Firefox and Safari; a screen reader; a slow device.
- **Known:** Inertia notes the scroll position a tenth of a second after
  scrolling stops, so a visitor who scrolls, follows a link and gets the
  answer all within that tenth comes Back to the top of the page. This
  is Inertia's behaviour, not the transition's; it was found because a
  test did exactly that.
- **Known:** Motion adds 60.0 kB (22.2 kB gzipped) to what a public
  page needs before it shows, and 52.8 kB (20.8 kB gzipped) of animation
  code loaded afterwards (`D-151`; it was one chunk of 112.0 kB, 41.5 kB
  gzipped, in front of every page). The studio loads neither.

### Independent review of motion, contact and the head (6 December)

A second reviewer examined commits `30652c1` and `5327a8e` and left
failing tests. No High finding; three Medium; the rest Low or notes.
The fixes are in the working tree, not committed; the reviewer's tests
are now part of the ordinary suites.

- **Medium, fixed: the address and the page shown could disagree for
  good** after quick links with Back and Forward. Cause found: it was
  our layer, not Inertia's router. A gallery still on the screen for its
  exit loaded its next batch, and Inertia applied that batch to the page
  that had replaced it. With transitions bypassed, and under reduced
  motion, the same storm never failed (0 of 8 runs, against 4 of 4). A
  page being left now starts no visit (`D-152`,
  [motion.md](motion.md#how-pages-change)).
- **Medium, fixed: Back from a piece lost the batches loaded and her
  place.** Each batch is now written into the browser's history entry
  (`D-152`). Found with it and fixed: a batch on its way cancelled the
  visit to a piece chosen meanwhile, so the click was lost (a new test
  failed 8 of 8 before the change).
- **Medium, partly fixed: resilience.** The animation code (52.8 kB)
  is loaded after the page and pages no longer depend on it; with it
  refused or held back, pages show and change at once (`D-151`). **Not
  removed:** Motion's components (in a shared chunk of 60.0 kB with
  other code of the public pages) are still needed before a page
  shows, as React and the layout are; the reviewer's test as written
  (refusing that whole chunk) would still leave a blank page, and was
  re-aimed at the animation code. Without scripts there is now a plain
  notice; the false claim in `D-144` and the plan is corrected.
- **Low, fixed:** a form posted to `/contact` while Contact is off the
  site is "not found" whatever it holds (`D-154`); email addresses with
  a quoted part, a comma, a second "@", brackets or no dot in the host
  are refused (`D-153`).
- **Notes, done:** 30 posts of the form an hour per network address,
  refused ones included (`D-154`); marking a message is one conditional
  update; the grid adds up heights with their fractions, so places stay
  within a pixel after the screen is turned.
- **Not fixed, recorded:** every public page preloads the studio's
  route lists (five chunks, 34 kB before compression) and carries the
  studio's layouts in the 121.6 kB entry, because the one entry file
  imports every layout and Laravel preloads everything an entry imports.
  It is not a configuration switch: it needs a separate entry for the
  public site, or layouts loaded on demand. A performance item for
  Phase 6; nothing private is in those files (addresses of studio
  routes only).
- **For the host:** the form's limits are per network address as the
  application sees it; behind a shared proxy every visitor would share
  them ([hosting-verification.md](hosting-verification.md), row 23).
- **Automated, after the review (6 December):** `make ci` passes
  (1323 PHP tests, 19628 assertions). `make e2e` passes (438 passed, 271 skipped by design). The specs that
  received the reviewer's tests, and the new ones, passed five repeats
  (355 passed, 150 skipped by design); the storm passed 8 of 8 on four
  workers, as the reviewer ran it. On the way: one storm run of five
  failed because the test fixed the page it expected before the last
  visit had landed, while the page and the address agreed; the check now
  compares the two at the same moment. The test tool's Chromium does not
  draw `<noscript>` with scripts switched off, so that test reads the
  notice from the response and draws it to look at it.
- **Believed, not measured:** that adding heights with their fractions
  is what keeps the grid's places within a pixel. The one to two pixels
  the reviewer saw came, when measured, from pictures further down
  arriving with proportions a pixel off the stated ones; with every
  picture loaded first the places are within one pixel.
- **Not verified:** Firefox and Safari; a real browser with scripts
  turned off by its user; the form's numbers behind the host's network.

### Contact, messages, share previews and the sitemap (`D-146` to `D-150`)

Built on 6 December (commit `5327a8e`), not yet reviewed by the owner;
reviewed independently the same day (see the review above). Every choice
here is the steward's.

- **Contact.** `/contact` shows the Contact page's words and a form
  (name, email address, message) while that page is on the site;
  artwork pages then offer "Ask about this piece", which leads to the
  same form with the piece shown. Messages are stored as plain text.
  A piece that is not on the site cannot be attached and answers
  exactly as no piece.
- **Protection** (`D-147`): a hidden field, a signed time (3 seconds to
  24 hours), 5 messages an hour per network address and 100 a day in
  all, length limits, at most 2 web addresses. One queued email per
  message to the contact address, at most 20 a day inside the 40-a-day
  ceiling; past that the message is kept and the email is not sent.
- **Studio.** A Messages screen for owners and administrators: list,
  number waiting, one message, "Mark as answered" and back, a link to
  the piece, and the number waiting on the studio's home (`D-150`).
- **Search engines and link previews** (`D-148`, `D-149`): title,
  description, canonical address and share tags in the first response
  of every public page; the share picture is a published size of the
  piece's first photograph; `/sitemap.xml` and `/robots.txt` from the
  application; `SITE_ALLOW_INDEXING`, off outside production.

- **Verified by automated tests:** validation and what is stored; the
  hidden field, the time and both limits; the email ceilings with the
  message still kept; a hidden, draft, trashed or photo-less piece
  answering exactly as an unknown one; markup in a message escaped in
  the studio and in the email; each role's access to Messages; the
  activity log; the head of each kind of page, "not found" and the
  indexing switch; the sitemap by state of piece and page; the planted
  private markers absent from every head, the sitemap and robots.txt.
- **Verified in the browser** (`public-contact.spec.ts`,
  `public-contact-mail.spec.ts`; desktop, tablet and phone; repeated
  five times): a message sent with the keyboard alone; a refused form
  keeps what was typed and moves to the field at fault; the thank-you
  is announced, takes focus and plays no page transition; asking about
  a piece from its page; the studio's list, one message and marking it
  answered and not answered; an editor is refused; the email arrives in
  the test mail catcher with Reply-To set to the visitor.
- **Automated, 6 December:** `make ci` passes (1302 PHP tests, 19303
  assertions). `make e2e` passes (425 passed, 245 skipped by design) on
  its second run: the first failed five tests of the studio menu, whose
  exact list of items did not yet have "Messages"; the list was
  corrected. The two new specs passed five repeats (105 passed, 10
  skipped) after the email numbers of the test instance were raised.
- **Looked at** by the steward in screenshots, in all three themes on
  desktop and phone: the Contact page, its errors, asking about a
  piece, the thank-you, the artwork page's button; and the studio's
  home, list and message.
- **Found by the browser tests and fixed:** the thank-you was shown for
  a form that had been refused as too quick (it was flashed before the
  message was taken); the thank-you lost the piece, so "Back to" the
  piece was missing; with a theme being previewed a refusal reloaded
  the page and lost what was typed. In the tests themselves: on the
  test instance other tests' messages were emailed to the address one
  test had set, which used up the 20 emails a day in a repeated run, so
  the instance's numbers are raised (`.env.e2e`).
- **Not verified:** the queue on the host (the email is as late as cron
  is); whether the services people share links on show a WebP picture;
  how search engines treat the pages; Firefox and Safari; a screen
  reader's speech; a real spam run against the form.
- **Not built:** structured data (JSON-LD); a JPEG share size; deleting
  or expiring messages (see the pending decisions).

## Phase 3 progress

Work packages are defined in the
[plan](plans/phase-3-studio-and-catalog.md#12-work-packages). Checkpoint 1
(catalog assessment, hosting verification, refined plan) is complete
except for the owner's observations of the host.

| #   | Package                             | State                                                                                                                                                                            |
| --- | ----------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| —   | Plan amended and decisions recorded | Done: `D-060` to `D-085`                                                                                                                                                         |
| —   | Catalog assessment                  | Done, read-only: [catalog-assessment.md](catalog-assessment.md)                                                                                                                  |
| 0   | Verify the host                     | Checklist written from public documentation; **nothing observed on the account yet**                                                                                             |
| 1   | Data model                          | Done, reviewed. `media`, invitations and trusted devices come with their own packages                                                                                            |
| 2   | Access                              | Done, reviewed. Two-factor is not yet required; that is package 12                                                                                                               |
| 3   | Studio shell                        | Done, reviewed; screens looked at by the steward at laptop, tablet and phone widths                                                                                              |
| 4   | Isolated browser tests, CI gate     | Instance, lock and gate done and reviewed. **The CI job has not run on GitHub yet**: CI runs only on pull requests and `main`                                                    |
| 5   | Save mechanism                      | Done, reviewed. Proven on a page's title and intro before any large form uses it                                                                                                 |
| 6   | Photo pipeline                      | Built locally and independently reviewed; findings fixed (`D-125` to `D-128`). Nothing verified on the host                                                                      |
| 7   | Artwork                             | Built: list, editor, wizard, drafts, staged edits, trash (`D-129`). Browser-tested; independently reviewed, findings fixed (`D-134`)                                             |
| 8   | Prints                              | Built inside Selling, with package 7                                                                                                                                             |
| 9   | Pages                               | Done, including pictures in the text (`D-133`). Independently reviewed with package 7 (`D-134`)                                                                                  |
| 10  | Site settings                       | Done, reviewed                                                                                                                                                                   |
| 11  | People                              | Built, independently reviewed, findings fixed (D-102 to D-104)                                                                                                                   |
| 12  | Account security                    | Built, independently reviewed, findings fixed (D-095 to D-101)                                                                                                                   |
| 13  | Activity screen                     | Done, reviewed. Artwork entries link to their screen once package 7 exists                                                                                                       |
| 14  | Private staging                     | [Plan drafted](staging-plan.md), not approved; nothing deployed. The list of addresses staging may write to is built (`D-161`). Waits on package 0 and the owner's approval      |
| 15  | Guide and usability exercise        | Guide written with pictures of made-up pieces ([docs/guide](guide/README.md), `D-156`); facilitator's sheet prepared. **The exercise itself has not been run**: it needs staging |

### Intermittent failures of the merged browser suite (7 December, `D-157`)

After this branch was merged into the Phase 4 branch, the full browser suite
failed now and then, on different tests each time; each passed alone.
Three causes were found, one in the application and two in the tests.
None is classed as resolved because a repeat passed.

1. **A save could fail while the queue finished a photograph (application
   defect, fixed).** A save of a piece or page reads its photographs and
   then changes them. If the queue worker wrote one of those photographs
   in between (the sizes it had just made), MariaDB 11.8 refused the
   save's next lock on that row: error 1020, “Record has changed since
   last read in table 'photographs'”, answered as 500 with nothing saved.
   This is the failure of `D-118` in another place. Captured from the
   instance's log in a run on the unfixed code
   (`PageForm::applyDescriptions`, `DescribePhoto::apply`), and
   reproduced exactly by
   `tests/Feature/Saving/SaveWhilePhotoSizesAreMadeTest.php`: its three
   tests (a piece's save, a page's save, Discard changes) fail with error
   1020 without the fix and pass with it. Fixed by running every save and
   change of state at READ COMMITTED through the helper of `D-118`
   (`RecordSaver`, `PhotoOwnerChange`). The two earlier failures in full
   runs (500 on a piece's save in `artwork-states.spec.ts` and
   `artwork.spec.ts`) were not captured in a log; they fit this cause
   (each saves a change to a photograph seconds after adding it) but
   that is an inference.
2. **A picture measured, or its page reloaded, before its file had
   arrived (test defect, fixed).** In `pages-pictures.spec.ts` the trace
   of the failed run shows the picture's request still open when it was
   measured (no shape yet, so “shown at its own proportions” was false);
   in another run a reload cancelled the same request, which
   `watchForProblems` reported. The file was served correctly both times.
   The spec's `waitUntilPrepared` now waits until every picture in the
   text is drawn from its file.
3. **`dragPhoto()` held the photo at the wrong edge (test defect,
   fixed).** When only the top 24 pixels of the target tile had come into
   reach, the helper held the photo at the top of the window instead of
   the bottom; the page scrolled back and the photo was dropped on the
   wrong tile. Seen once, with 14 workers; read from the trace's pointer
   moves. The helper now chooses the edge by where the tile's usable part
   lies and never drops at a remembered position.

- **Verified:** the PHP test fails without the fix (3 of 3) and passes
  with it. The three photo specs repeated six times with 14 workers:
  one run before the fixes, 3 failed of 224 (one of each cause above);
  two runs after, 224 passed each, no error in the instance's log.
  The full suite three times in a row after the fixes: 449 passed each
  time, none failed, no error in the instance's log. `make ci` passes.
- **Not verified:** how often the application defect would have happened
  in use. It needs a save that changes a photograph to land in the
  moment the queue finishes that photograph, typically in the first
  seconds after it was added, while it says “Preparing…”. The editor's
  save queue sends a save the server failed again after a pause
  (`save-queue.ts`), and in the failed browser tests everything after
  the 500 went on as expected, so nothing she typed would have been
  lost; Discard changes, which is not sent again, would have shown its
  refusal. On the unfixed code it showed in two browser runs (twice in
  one full run, by its symptom; once in a repeated run, by its log) and
  not in the others. `D-157`'s fallback under a
  statement-format binary log rests on the reasoning of `D-118`
  ([hosting check D1](hosting-verification.md)).
- **Left as it is:** the artwork specs reload or leave a page soon after
  “Preparing…” goes, while a thumbnail may still be loading; a cancelled
  thumbnail would be reported as a problem. Not observed in any run.

### Defects found in earlier work during Phase 3

1. **The rich text sanitizer cut long text without a word.** The library
   truncates input over 20,000 bytes by default, so the end of a long text
   was lost on save and the length rule never saw it. Cleaning no longer
   shortens anything, and size is refused by validation first. Found in
   package 9; this was a Phase 2 defect.
2. **Pages took their permanent address when created**, so a page added
   untitled would have been `page` for ever. A page now gets its address
   when first put on the site, as a piece does.
3. **The starter kit let a person delete their own account**, including
   the last owner. Removed (`D-086`).

### Known limits of Phase 3 work so far

- Two first publications of the same title at the very same moment can
  collide on the unique address and fail; the save is retried. Not fixed.
- The editor and the sanitizer write a few characters differently (`<br>`
  and `<br />`, for example), so typing a letter and deleting it on a
  published page marks it unsaved although nothing visible changed.
- Signing in again after a session expires opens the sign-in form in a
  new tab (`D-091`); a blocked pop-up is not handled.
- Site settings have no version check: if two people save them at the same
  moment, the later save wins.
- After a restart of the machine the compose provider could not inspect a
  stale test-instance container; removing the four disposable `e2e-*`
  containers by hand cleared it. Noted in case it recurs.
- **Account security (package 12) and its review.** A separate reviewer,
  not given the author's assessment, found one High and five Medium
  issues and proved six with failing tests; all but the set-up link
  (package 11) are fixed, and those tests now pass. The reviewer broke 27
  protections in turn: 24 were caught by tests, and the three that were
  not are now pinned separately. Steward re-ran: 502 PHP tests, lint,
  types and the browser gate. The author ran the full browser suite,
  including a passkey journey on Chromium's virtual authenticator.
- **Not verified in account security:** a real fingerprint or Windows
  Hello passkey; Safari and Firefox; scanning the QR code with a real
  phone; real mail delivery; the production session lifetime; whether a
  proxy sits in front of the host (it changes what "per address" means
  for the sign-in limits; no trusted proxies are configured).
- Anyone who knows a person's email address can keep password sign-in
  paused for her by sending 20 wrong passwords an hour. Her passkey and
  her trusted devices still work, and she is emailed.
- The address-taken message on the email-change form tells a signed-in
  studio user that an address is registered. Accepted.
- **People (package 11) and its review.** A second independent review
  found no way for an administrator to become, create or take over an
  owner, one Medium issue (a planted session could accept an invitation)
  and five Low ones; seven were proven with failing tests, all now
  passing. Six processes accepting one invitation at the same moment
  made exactly one account. 24 protections were broken in turn: 21 were
  caught, and the other three now have tests. Steward re-ran: 593 PHP
  tests, lint, types and the browser gate. The author's last full browser
  run passed (246); the one before had two failures the author believes
  are flakes (a cancelled font request; two tests touching shared site
  settings), not proven.
- **Not verified in People:** real mail delivery; the production
  `APP_URL`, which every emailed link now depends on; the reset form's
  wrong-input path in a browser; truly simultaneous address collisions.
- Invitation and set-up tokens appear once in the web server's access
  log. The development mail driver writes emails, links included, to
  `storage/logs`.
- CI uploads browser traces from a public repository; they hold
  throw-away test tokens and fixture passwords only.
- The plain-words wording of the emails and security screens has not been
  reviewed by the owner.
- **Browser suite reliability (5 December).** Three failures were traced
  to causes and reproduced on purpose before being fixed: parallel tests
  sharing one server session (lost validation errors); a font request
  cancelled by the test's own navigation (ordinary browser behaviour);
  parallel sign-ins as one fixture account (each code works once). A
  fourth, an offline autosave test, was the test giving up after five
  seconds while the queue's second save was still on its way; no text was
  lost. The GitHub browser job passed on the draft pull request (#10).
- **Not established:** why the test instance's server stalled for about
  four seconds once; two earlier autosave failures on the signed-out
  paths, whose run folders were pruned before they could be examined.
  Neither has recurred. By the owner's direction they are not
  pursued further unless they recur or new evidence appears.
- **Two application defects found by the reliability work, fixed**
  (`D-111`, `D-112`): a refused save could be shown as "Saved"; every font
  was downloaded twice. Each has tests that fail on the old code.
- **Not verified for `D-111`:** the production cache store's locks; real
  use in several tabs by a person; Firefox and Safari. The sign-in,
  reset and profile screens have no positive confirmation: a lost message
  there shows nothing rather than a false success. A page opened in
  another tab at the exact moment between a refused save and its answer
  can still use the message up; the form then says it may not have been
  saved.
- **Security remediation and its verification (checkpoint 4 closeout).**
  A fresh People review, a verification of the fixes and a review of
  session turns were each done by a reviewer who wrote none of the code,
  with deliberate breakages and real parallel processes. Findings
  corrected: a copied device cookie reopening password guessing
  (`D-114`); limits that parallel requests could exceed (`D-115`);
  no test on the passkey path of the first-factor rule; an enrolment
  outliving a reset; the last second step removable by a race; mail an
  outsider could exhaust (`D-116`); settings that failed open (`D-117`);
  an owner's reset or turn-off made to fail by the session it ends
  (`D-118`, found by the verifier); line breaks in names (`D-119`);
  false confirmation of a cancelled invitation (`D-120`); a request able
  to outlast its session turn; three subject actions shown as done
  without confirmation. The owner-only rule (`D-105`) held on 210
  combinations of actor, target and action through the real routes.
- **Not verified, or accepted, after the remediation:**
    - The last pass of small corrections (mail time limit, lock length,
      the extra tests) was checked by the steward's test runs, not by a
      further independent reviewer.
    - `D-118` on MySQL 8 or older MariaDB, and its fallback under a
      statement-format binary log, rest on reasoning.
    - A request longer than its turn was derived from the code, never
      reproduced. The mail limit bounds each step, not a whole send.
    - An outsider who knows her address can use up her five reset links
      for a day; an administrator re-sending invitations can fill the
      site's daily count and hold back reset links. Not corrected.
    - Sign-in answers faster for an unknown address than a known one.
      Older than this work; not corrected.
    - Wrong passwords at "Confirm it's you" and "Change password" do not
      count toward the account's limit.
    - `cache:clear` on a serving site wipes the limits and the
      replaced-session markers; the deploy must not use it.
- **Required of the photograph upload when it is built:** it must not
  hold the session turn while a file is sent or processed (a session-less
  route with a short-lived signed token, or a route that never writes
  the session); work inside the request limited to storing the file,
  all conversion queued; sent in pieces that can each be retried;
  authorisation that survives a new session id; "uploaded" shown only
  when the server confirms that file; limits checked against the web
  server's own time limit.
- **Photo pipeline (package 6) and its review.** A separate reviewer
  found no way to forge or misuse an upload ticket, and two Medium and
  six Low defects elsewhere, all fixed with tests that fail without the
  fix (`D-128`). **Not verified:** anything on the host (image library,
  upload size, memory, cron, queue, the web server's own body limit on
  the upload address, folder listings off); the browser side of the
  upload until the artwork editor uses it; colour accuracy beyond the
  tests; a progressive 60-megapixel JPEG's memory use inside the upload
  request. Behind a proxy all uploads would share one rate limit until
  trusted proxies are configured.
- **Artwork and prints (packages 7 and 8).** The wizard was run in the
  browser from two photographs to a published piece whose public
  address answers; a staged photograph on a published piece was shown to
  stay private until Save. On 7 December the states that had only been
  tested on Pages were exercised on a piece, a draft and one on the site
  (`artwork-states.spec.ts`, 11 tests, repeated five times): a save
  refused because the piece was changed in another tab, with both
  answers; the connection cut; changes offered back after a reload,
  photo order included, and on a piece on the site reaching the site
  only at Save; the notice after five failed saves; reordering by
  dragging with the mouse and by keyboard, kept after a reload, and on a
  piece on the site only after Save; Replace on a piece on the site (the
  old public file answers unchanged, byte for byte, until Save; the new
  one has no public address until then; label, description and place
  kept); the duplicate question for one piece and not across pieces.
  **Not verified for artwork:** dragging by touch, which was not
  attempted (photos are moved by the browser's own drag and drop, and
  the test browser is not a phone; the Move buttons are tested by touch
  on the phone viewport instead); dragging in Firefox or Safari;
  whether "Discard" on leaving always reaches the server (if not, the
  photographs show next time as added but not saved). Browser tests add
  pieces to the shared instance, so specs find seeded pieces by name.
- **Defect found by that work, fixed.** After Save changes on a piece on
  the site, a photo that had replaced another went on saying "Not on the
  site until you save" until the page was reloaded, although it was on
  the site. The editor kept the note of which photo it replaced after
  the save had carried the swap out. It now forgets it once the stored
  piece lists the new photo and not the old
  (`use-artwork-editor.ts`, `settleReplacements`). The Replace test
  failed on the old code and passes on the new.
- **A PHP test that depended on the machine, corrected.**
  `TrustedDevicesTest` ("the raw token never reaches the database…")
  listed the tables of every database the account can see and then read
  each from the test database. It failed on 7 December once the
  development database held a table the test database does not
  (`inquiries`, from the other branch's migrations). It now lists only
  the test database's own tables. No application code was involved.
- **Found, not changed** (for the owner; see also package 15 below):
    - Each photo's box is about 550 pixels tall, so on a laptop only one
      fits in the window. Dragging one photo onto another works only by
      holding it at the window's edge while the page scrolls, and it
      cannot be dropped on the part the bar at the bottom covers. Move
      up and Move down are the practical way.
    - An upload refused for coming too fast (the per-minute limit) says
      "the studio could not be reached". Try again works.
    - The photo box says "up to 26 MB"; the limit is 25 MB by the
      computer's count (26.2 million bytes), and `D-127` says 25.
    - The duplicate question counts removed photos too (read in the
      code), and is also asked when a photo is replaced by the very same
      file (seen), where "Keep both?" does not fit.
    - The browser tests had been running into the upload limit when a
      spec was repeated; the test instance now raises it (`D-155`).
- **Pictures in pages.** In the browser: a picture added to a draft
  survives a reload; on a page on the site its public address answers
  only after Save. **Not verified:** dragging a picture within the text;
  Replace in the browser; a screen reader on the picture. **Known:**
  leaving while a picture is still sending leaves it on the page but not
  in the text, listed as such; a page picture added twice is not
  questioned as a duplicate.
- **Guide and usability exercise (package 15).** The guide
  ([docs/guide/README.md](guide/README.md)) uses the words on the
  screens, read from the components, and 26 pictures retaken by
  `make guide-screenshots` from the browser-testing instance (made-up
  pieces, drawn photographs, the fixture administrator; 1.8 MB in all,
  none over 170 kB). The agent looked at every picture: none shows a
  code, token, sign-in link, real address or real photograph. The
  facilitator's sheet is
  [docs/guide/usability-exercise.md](guide/usability-exercise.md).
  **Not done:** the exercise (needs staging); a reading of the guide by
  the owner or by Cornelia; the guide's sign-in section against a real
  passkey window.
- **Wording and behaviour the guide-writing showed up**, not changed:
    - After a passkey fails, the message says "use your password"; with
      only a passkey the password is answered "This account signs in
      with a passkey". For her that is a circle with no way out but the
      owner.
    - A draft opened from Home or the list is one long page; the steps
      she added it in are gone. The guide says so; the plan's task 3
      will show whether it matters.
    - iPhones save HEIC by default, which the studio refuses with
      advice. Likely to be her first obstacle when adding from a phone.
    - The message after "Put on the site" is squeezed to five short
      lines beside its button on a laptop.
    - The looks in Site settings are described with the names of their
      lettering ("Lora and Mulish"), which mean nothing to her.
    - "What the photo shows" is two lines tall; a sentence on a phone
      does not fit without scrolling inside the box.
    - "Hide it" and "Take off the site" sit side by side and differ
      only in the status that results (Hidden, Draft).
    - The bar at the bottom of a piece on the site grows to two rows
      (130 pixels) when it says "Not saved yet. Your changes aren't on
      the site until you save them." Whether a field reached with the
      Tab key can end up behind it was not checked.
- Two preloaded font weights are unused on some pages (Instrument Sans
  600 on sign-in, Cormorant 600 on the Alpine dusk home).
- **Plain-language review (`D-113`).** Every sign-in, security, People
  and email text she can see was reworded; the agent looked at 112
  screenshots and read each email whole. The steward looked at the set-up
  choice and the code screen. Not seen: the wording beside a real Windows
  Hello window; the production password hint.
- Session expiry was simulated by clearing the cookie, not by waiting out
  a real session. Firefox and Safari are untested.
- On a phone the page editor's toolbar is four rows (231px). Options are
  listed under pending decisions; nothing was changed.

### Verified in Phase 3 so far

- **The archive was read, not changed.** Its ledgers were parsed and image
  headers scanned in place; nothing was written there or copied into the
  project.
- **The data model fits the catalog.** Counts, fill rates, formats and
  sizes in the assessment are observed values. The category mapping is an
  inference (`D-085`).
- **Data model** (package 1). `make test` passes: 270 PHP tests on
  MariaDB at the last run, covering first-publication slugs, the
  `published` scope, the default order including unset positions last,
  the version check inside the UPDATE, rich text cleaning and the length
  rule, the ban on permanent deletion, and idempotent seeding.
- **Access** (package 2). 68 tests, including one per ownership rule and a
  test that walks every `/studio` route as each role, as a disabled person
  and signed out, and fails if a route names no permission. The steward
  re-ran the suite and read the policy, the actions and the middleware.
- **Isolated browser tests** (package 4). The steward ran `make e2e-gate`:
  19 passed. The building agent ran the full suite twice (141 passed, 45
  skipped by design), showed that a second simultaneous run is refused,
  that the instance refuses a database not ending in `_test`, and that the
  development database and storage were unchanged by a run.
- **Studio shell** (package 3). The steward viewed Home, Artwork, My
  account and the parts reference at laptop, tablet and phone widths in
  light and dark. The browser gate now covers owner sign-in and the
  editor's boundary.
- **Save mechanism** (package 5). Each row of the plan's autosave table
  has a named browser or PHP test: out-of-order answers, two tabs,
  publishing with a save pending, offline, signed out, validation, reload
  recovery, stale recovery data, another user's data, seven-day expiry.
  Discarding an edit of a published page leaves the stored row identical
  in every column, checked against the database.
- **Pages** (package 9). The persistence round trip runs in the browser
  gate: every kind of formatting written in the editor, the stored row
  read back from the database, the editor and the preview compared after
  a reload, and an unchanged re-save leaving the bytes and the version
  alone. Hostile and over-long content sent straight to the server is
  cleaned or refused. `make test`: 346 passed at the last run by the
  steward; the full browser suite passed twice for the building agent
  (200 passed, 133 skipped by design).
- **Site settings and Activity** (packages 10 and 13). The saved look
  drives the public pages (asserted on the rendered page), production
  ignores the `?theme=` preview, and settings entries in the activity log
  name what changed without the words themselves. `make test`: 391 passed
  and the browser gate passed when the steward re-ran them; the building
  agent ran the full browser suite twice (225 passed, 159 skipped by
  design). The steward viewed the Site settings screen on a laptop.
- **`make down` and `make up` with the test-instance services** were run
  for real on 5 December after a restart of the machine, and work.
- **Not verified:** two requests at truly the same moment against the
  people lock (the lock's presence and the re-check are tested, not two
  live connections). A real passkey sign-in (the cryptographic check is
  faked in tests). The CI browser job on GitHub.
- **Not verified:** anything about the host. The "Documented" column of
  the hosting checklist is Hostinger's public documentation, read on 5
  December, not this account.

## What exists

### On `main`

Everything below, from Phases 1 and 2.

- Laravel 13 + Inertia React starter kit: sign-in, TOTP, passkeys, settings
  pages, shadcn components.
- Rootless Podman dev stack: app, Vite with hot reload, queue worker,
  scheduler, MariaDB, Mailpit. See [development.md](development.md).
- Doppler wiring; CI (lint and static analysis, tests on MariaDB,
  production build); issue and pull request templates; CODEOWNERS.
- Dependencies for later phases installed but not wired:
  permissions, Stripe, HTML sanitizer, Tiptap.

### Added in Phase 2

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
- **Quieter Dependabot** configuration (`D-026`).
- **Project documentation:** brief, this status document, decision
  register, agent instructions.

### Still the starter kit's

`/` is the kit's welcome page and the sign-in pages are the kit's. The
signed-in area now lives under `/studio`. Public registration is off
(`D-006`).

### Local-only material

These exist only in the owner's checkout, not in the repository:

- `.design-reference/`: the design boards (git-ignored).
- `.git-sha1-backup/`: the pre-conversion history (`D-027`). The owner may
  delete it.

A stray private repository, `tennysonhull/cornelia-hull-art`, was created by
mistake before the correct one was known. It is the owner's to delete.

## Verification

Results for Phase 2 at its acceptance. "Verified" means observed in
headless Chromium or produced by an automated run, not inferred.

### Automated

| Check                                                                             | Result                                                                                                                                                                                   |
| --------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `make ci`: production build, Pint, `vp check`, PHPStan level 7, `tsc`, PHPUnit    | Pass. 108 PHP tests, 350 assertions                                                                                                                                                      |
| `make e2e`: Playwright on desktop, tablet and mobile, against the Vite dev server | Pass. 140 passed, 43 skipped by design (behaviour tests that do not depend on viewport run on desktop only)                                                                              |
| The same full suite against compiled production assets (Vite stopped)             | Pass. 140 passed, 43 skipped. `make e2e-build` runs the smoke subset this way: 18 passed                                                                                                 |
| Stability                                                                         | The site specs passed 3 repeats on all viewports; the editor specs passed 5 repeats                                                                                                      |
| GitHub CI on the Phase 2 pull request                                             | Pass: lint and static analysis, tests, production build. The first run failed two tests, which had only ever passed with the Vite dev server running; they were corrected on the branch. |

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

Accepted by the owner as they are (`D-059`).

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

- The CI browser gate exists but has not yet run on GitHub.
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
- Branch protection for `main` is described in `CONTRIBUTING.md` but not
  configured on GitHub; not to be changed without the owner (`D-078`).
- On a phone the default editor toolbar is four to five rows tall.

## Assumptions introduced in Phase 2

Steward choices made in Phase 2 are `D-041` to `D-055` in the
[decision register](decisions.md). The owner accepted them, together with
the documented differences from the boards, when he accepted the phase
(`D-059`).

## Hosting capabilities

The [deployment tool proposal](plans/deployment-tool.md) is ready for review
(`D-269`). It draws on Flow Life Commons' immutable release and rollback
procedure and Intechral Client Portal's paired backup and restore drills.
Repository behaviour and public provider documentation were reviewed.
Implementation and account checks are pending. The review also found that
`APP_ENV=production` allows a matched Stripe live key and mode on staging,
so target-specific deployment validation is part of the proposal.

Tracked in [hosting-verification.md](hosting-verification.md): what the
site needs, what Hostinger documents, and what has been observed on the
owner's account. **Nothing has been observed yet.**

One assumption in the brief is already contradicted by the documentation:
on shared hosting the document root of a main domain is fixed and cannot
be pointed at `public/`. The deploy layout must be settled on the account
before staging is planned.

## Pending owner decisions

Decisions the steward made that the owner may wish to overrule are
`D-086` to `D-104` in the register. The owner accepted checkpoint 4 and
approved `D-114` to `D-120` on 5 December 2026 (`D-122`). The residual
limits listed under "Not verified, or accepted, after the remediation"
are to be revisited on staging and in the Phase 6 deployment review.

1. **Hosting checks.** The minimal read-only discovery in
   [deployment-engineering.md §5.1](plans/deployment-engineering.md#51-read-only-discovery),
   which draws on [hosting-verification.md](hosting-verification.md#2-how-to-check);
   pass back the output. Gates staging.
2. **Staging plan.** To be written once the host is known, then approved
   by the owner before anything external is created (`D-071`). Includes
   whether `staging.corneliahull.com` is the address.
3. **Repository visibility.** Undecided; treated as public (`D-078`).
4. **Doppler workplace.** Is the workplace the CLI is logged into the right
   home for this project? Not to be changed without approval (`D-078`).
5. **Branch protection** for `main`: described in `CONTRIBUTING.md` but
   not configured. Not to be changed without approval (`D-078`).
6. **Category mapping for the import:** no longer the website's to
   confirm; it is Atelier Catalog's mapping (`D-278`).
7. **Launch date:** is there a target?
8. **Backups:** where should off-host backups go, how long are sets kept,
   and what recovery point and time are wanted? Needed before staging
   holds real work (`D-077`, deployment plan workstream 7).
9. **Wording** of the sign-in screens and emails: being reviewed for
   plain language; what needs watching in person goes to the usability
   exercise.

10. **Messages from visitors** (`D-146` to `D-150`, all the steward's):
    how long messages are kept (nothing removes them today); the words
    "Messages", "Waiting for an answer" and "Answered", the form's
    labels, its privacy line and the thank-you; that editors cannot
    read messages; the limits (5 messages and 30 posts an hour per
    address, 100 a day, 20 emails a day: one address can use the day's
    20 emails in four hours, after which new messages appear only in
    the studio's list until the next day, `D-154`); that an email
    address in another script must be typed in its ASCII form
    (`D-153`); no automatic reply; whether link previews need a JPEG
    picture; whether structured data is wanted.
11. **Pages without JavaScript** (`D-151`): the host renders nothing on
    the server, so a browser without scripts gets a notice, not the
    page. Server rendering needs Node on the host; prerendering at
    deploy time is the alternative. Hostinger's Node.js web apps were
    read about on 11 December: separate websites, stopped when idle,
    deployed by Hostinger; production without server rendering at first
    is recommended, to be decided once the account has been read
    (`D-272`, [deployment plan §9](plans/deployment-engineering.md#9-server-side-rendering-on-hostinger)).
    Related, for Phase 6: public pages preload some studio code.

Decided by the owner on 5 December 2026 and no longer pending: "Remember
me" and the two-hour session (`D-098`), signing in again in a new tab
(`D-091`), the page text limit (`D-092`), administrators and
administrators (`D-105`), a passkey for Cornelia (`D-106`), CI traces
(`D-107`), the phone toolbar (`D-108`) and the draft pull request
(`D-109`).

12. **Phase 5:** the fourteen decisions in the
    [plan](plans/phase-5-shop.md#3-decisions-for-the-owner), which include
    re-confirming `D-004`, `D-010` and `D-011`; the first four are needed
    before work can start. Then the plan's approval.
13. **The draft [staging plan](staging-plan.md#9-for-the-owner-to-approve-or-decide):**
    six points, once the hosting checks are in.
14. **The final refinement:** the visual direction is accepted
    (`D-275`); its engineering acceptance, on the assessment in "Final
    engineering acceptance and deployment preparation" above.
15. **The [deployment engineering plan](plans/deployment-engineering.md#8-for-the-owner-to-decide):**
    the plan and PHP for its CLI; the read-only discovery; later, the
    activation experiment; backups (item 8); server rendering in
    production (§9 there).
16. **Branch integration** ([plan §6](plans/deployment-engineering.md#6-branch-integration)):
    pushing `design-refinement-themes`, then how Phases 3 to 5 reach
    `main`.

## Next steps

1. The owner runs the read-only discovery of the host
   ([deployment plan §5.1](plans/deployment-engineering.md#51-read-only-discovery)).
2. The [staging plan](staging-plan.md) is drafted; it is finished from
   the discovery's answers, then private staging once the owner
   approves.
3. Cornelia's usability exercise on staging, from the prepared
   [sheet](guide/usability-exercise.md); then the fixes it calls for.
   Phase 3 is not accepted before it (`D-079`).

4. The owner's decisions on the [Phase 5 plan](plans/phase-5-shop.md);
   Phase 5 starts only on his word (`D-159`).
5. The owner reviews the engineering acceptance and the
   [deployment engineering plan](plans/deployment-engineering.md), and
   says what to push. On his approval the deployment work starts on its
   own branch: the read-only discovery of the host first, the artifact
   and the CLI locally meanwhile; private staging when they and the
   staging plan are ready.

Requirements the owner has set for later phases are listed in the
[brief](project-brief.md#requirements-set-during-review).
