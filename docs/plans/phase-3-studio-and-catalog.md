# Phase 3 plan: studio and catalog

> **Status: PROPOSED. Awaiting the owner's approval.** Nothing in this
> document is authorised for implementation. Phase 3 does not start until
> the owner accepts Phase 2 and approves this plan, with whatever changes
> he makes to it.

Prepared 5 December 2026 by the steward. Background is in the
[project brief](../project-brief.md); identifiers such as `D-039` refer to
the [decision register](../decisions.md).

## 1. Goal

Give Cornelia a private studio in which she can add a piece with photos,
edit it later and edit her pages, on her own. Build the catalog those
listings live in, so that Phase 4 can build the public gallery against real
content.

The phase is accepted when (from the brief):

- Cornelia adds a piece with photos through the wizard and edits her bio
  without help.
- An editor role cannot reach settings or people.

Section 11 turns these into checkable criteria.

### Sizing

This is a website for one artist with about 142 pieces and one or two
people signing in. The plan deliberately avoids: revision history, approval
workflows, a general-purpose page builder, a media library separate from
listings, configurable roles, multiple languages, and bulk editing. Where a
simpler design is safe, it is the one proposed.

## 2. Scope

### In

Data model for the catalog; roles and permissions; studio layout and
navigation; photo pipeline with source preservation; artwork list, edit
form and wizard; prints; pages with rich text; site settings including the
theme picker; people and roles; trusted devices; activity log; a browser
test gate in CI; a short plain-language guide for Cornelia.

### Out

- Anything a visitor sees: home, gallery, artwork page, About, Contact
  (Phase 4). The `/` welcome page stays as it is.
- Orders, cart, payments, holds, inquiries and their tables (Phases 4
  and 5).
- 3D viewers and everything named `Spin` (`D-014`): no table, model, enum,
  column or interface.
- Deployment, backups, production configuration (Phase 6). This plan does
  state what Phase 6 must back up.
- Importing the existing catalogue (see question Q1).

### Proposed to move out: made-to-order themes

The brief lists made-to-order themes among the studio's screens, but its
Phase 3 delivery list does not name them, and nothing can exercise them
until the order builder exists in Phase 5. **Recommendation:** build their
tables and screens in Phase 5 with the builder. See Q2.

## 3. What the drafts branch is worth

The local branch `wip/domain-drafts` was reviewed as source material. It
was never run. Findings that shape this plan:

| Finding                                                                                                  | Consequence                                                                 |
| -------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------- |
| The three models with photos cannot load: two traits define the same method                              | Conversions are registered by a helper, not a competing trait               |
| A hard delete of a listing, or any delete of a page, destroys the original photographs                   | Section 5: nothing in the studio hard-deletes; photographs are soft-deleted |
| Original photographs would sit in a public folder, and are served when a size is missing                 | Originals go on a private disk                                              |
| Three sizes are generated inside the upload request, with a 10 MB limit                                  | Section 5: queued generation; limit set from the verified host limit        |
| The admin role lacks settings and people, against `D-037`                                                | Section 8                                                                   |
| A second, different rich text sanitizer                                                                  | Discard; the Phase 2 `RichText` is the only one                             |
| "Theme" means both a visual theme and a made-to-order listing                                            | Rename when those are built (Phase 5): `MadeToOrderTheme` or similar        |
| No holds, no activity log, no disabled flag for users                                                    | Added here where Phase 3 needs them                                         |
| Money is whole cents throughout; images are fitted, never cropped; slugs are stable when a title changes | Keep                                                                        |

Reusable with corrections: the catalog migration (without `spins` and the
made-to-order tables), the enums for status and availability, the slug
trait, the settings store, the trusted devices table. Everything else is
rewritten or deferred. The drafts' deploy workflow is Phase 6 material.

## 4. Data model

Tables created in this phase. Money is whole cents in unsigned integers.

```mermaid
erDiagram
    categories ||--o{ artworks : "has"
    artworks }o--o{ subjects : "tagged (artwork_subject)"
    artworks ||--o{ print_options : "offers"
    artworks ||--o{ media : "photos"
    pages ||--o{ media : "pictures"
    users ||--o{ trusted_devices : "trusts"
    users ||--o{ activity_log : "did"
    users }o--o{ roles : "has"
    roles }o--o{ permissions : "grants"
```

| Table                 | Columns                                                                                                                                                                                                            | Notes                                                                 |
| --------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | --------------------------------------------------------------------- |
| `categories`          | name, singular, slug (unique), description, sort_order                                                                                                                                                             | Seeded: Stones, Painted objects, Paintings and drawings               |
| `subjects`            | name, slug (unique), sort_order                                                                                                                                                                                    | Seeded: Landscapes, Wildlife, Animals and Pets, Whimsy                |
| `artwork_subject`     | artwork_id, subject_id (joint primary key)                                                                                                                                                                         |                                                                       |
| `artworks`            | category_id (nullable), title, slug (unique), summary, description (rich text), status, availability, year, medium, support, dimensions, price_cents (nullable), is_featured, published_at, timestamps, deleted_at | See below                                                             |
| `print_options`       | artwork_id, label, price_cents, stock (nullable = unlimited), is_active, sort_order                                                                                                                                | Unique on (artwork_id, label)                                         |
| `pages`               | title, slug (unique), intro, body (rich text), meta_description, status, is_system, timestamps, deleted_at                                                                                                         | Seeded: About, Contact, as system pages                               |
| `settings`            | key (primary), value (JSON)                                                                                                                                                                                        | Theme, headline, home text, contact email, flat shipping, shop on/off |
| `media`               | The media library's table, plus deleted_at                                                                                                                                                                         | One row per photograph; see section 5                                 |
| `trusted_devices`     | user_id, token_hash (unique), label, ip_address, last_used_at, expires_at                                                                                                                                          | Section 8                                                             |
| `activity_log`        | user_id (nullable), action, subject_type, subject_id, summary, created_at                                                                                                                                          | Our own small table, not another package                              |
| `users` (change)      | add disabled_at                                                                                                                                                                                                    |                                                                       |
| Roles and permissions | The permission library's five tables, unchanged                                                                                                                                                                    |                                                                       |
| `invitations`         | email, role, token_hash, invited_by, expires_at, accepted_at                                                                                                                                                       | Section 8                                                             |

Not created in this phase: `orders`, `order_items`, `inquiries`,
`artwork_holds`, made-to-order tables, `spins`.

Details that differ from the drafts or the brief's sketch:

- **Status** is draft, published or archived. **Availability** is not for
  sale, available, on hold or sold. In this phase Cornelia sets the first,
  second and fourth by hand (most historical pieces are sold or not for
  sale). "On hold" is set only by the shop in Phase 5.
- **`published_at`** is set the first time a piece is published and orders
  "newest first". The drafts had the column but never used it.
- **No manual ordering of pieces.** The drafts gave every listing a
  `sort_order`. Dragging 142 pieces into order is a chore with little
  value; the gallery can order by featured, then newest. See Q9.
- **`kind`** (free text such as "Painted stone") is dropped in favour of
  the category's singular name. See Q8.
- **Deleting is always recoverable.** Listings, pages and photographs are
  soft-deleted. Foreign keys from `print_options` and `artwork_subject` to
  `artworks` use _restrict_, so the database itself refuses a hard delete
  of a listing that has anything attached.
- **Slugs** are generated once from the title and do not change when the
  title does. Editing a slug by hand is not offered in this phase, so no
  public address ever breaks.
- **Rich text** columns are cleaned by `RichText::clean()` in one place, a
  model cast, so no controller can forget. Length limits are validated on
  the server.

## 5. Photographs: preservation and derivatives

The rule (`D-039`): no operation in the application may destroy the only
original photograph of a piece.

### Storage

| What                                 | Where                                                | Reachable from the web                                                |
| ------------------------------------ | ---------------------------------------------------- | --------------------------------------------------------------------- |
| Original upload, byte for byte       | Private disk `originals` under `storage/app/private` | No. Staff can download it from the studio through an authorised route |
| Three WebP sizes (480, 1200, 2400px) | Public disk, as today's convention                   | Yes                                                                   |

The media library supports a separate disk for conversions, so this needs
no custom storage code. The original is never rewritten: optimisation
applies only to the generated sizes.

At upload the application records, for each photograph: SHA-256 checksum,
original file name, byte size, pixel width and height. A command,
`photos:verify`, re-checks every original against its checksum and reports
anything missing or altered. Phase 6 schedules it and backs up the
`originals` disk off-host; until then it is run by hand.

### What each action does

| Action in the studio         | Effect on the original                                                           |
| ---------------------------- | -------------------------------------------------------------------------------- |
| Upload                       | Stored once; never modified                                                      |
| Generate or regenerate sizes | Reads the original; writes only derived files                                    |
| Remove a photo from a piece  | Soft delete. File stays. Shown under "Removed photos" on that piece with Restore |
| Replace a photo              | Adds the new one and removes the old one as above. Never overwrites              |
| Move a piece to the trash    | Soft delete of the listing. Photos untouched                                     |
| Restore a piece              | Everything returns                                                               |
| Permanently delete           | **Not available in the studio.** See Q4                                          |

Tests assert each row by comparing the stored file's checksum before and
after, and assert that no studio route can hard-delete a listing, page or
photograph.

### Derivatives

- Sizes as in `D-029`, fitted within the bound, never cropped, never
  enlarged. Camera orientation is applied. Location and other camera
  metadata is **not** carried into the public files; a test checks this.
- Generated on the queue rather than inside the upload request, so a large
  photograph cannot time the request out. The photo tile shows the
  browser's own preview at once, then "Preparing…" until the sizes exist.
  If generation fails, the tile says so with "Try again"; the original is
  safe either way, and sizes can be regenerated at any time.
- Each photo has a label (Front, Reverse, Detail, or her own words), alt
  text, and its stored width and height, so pages can reserve the right
  shape before the image loads. The first photo is the cover; order is
  changed by dragging or with Move up / Move down buttons.

### Uploads

One file per request, with progress, cancel and retry per file; a failed
file never blocks the others or the text fields. Accepted: JPEG, PNG and
WebP, checked by content, not by file name. The size limit is set from the
host's verified limit (target 25 MB). See Q6 for iPhone photos.

### Depends on the host

Queued generation assumes cron runs the scheduler every minute and that the
host's image library can write WebP within its memory limit. The dev
container has Imagick with WebP, a 64 MB upload limit and 512 MB of memory;
**none of this is verified on Hostinger.** Work package 0 checks it before
the pipeline is built. If the host cannot do it, the fallbacks are, in
order: smaller working memory through Imagick settings; generating sizes
one per scheduler run; chunked uploads.

## 6. Artwork form and wizard

### One set of parts

The brief requires the edit form and the wizard to share field components.

```
ArtworkSections (one definition: id, title, fields, which errors belong to it)
├─ Photos        PhotosField
├─ What it is    Title, Category, Subjects, Summary
├─ Details       Year, Medium, Support, Dimensions, Description (rich text)
├─ Selling       Availability, Price, PrintsField
└─ Review        read-only summary, with what is still missing
```

- **Edit form:** every section on one page under headings, with a sticky
  bar holding the save state and the Publish or Save button.
- **Wizard:** the same sections one at a time with Back and Next, ending
  in Review. It is a different arrangement of the same components bound to
  the same form state, not a second implementation.
- **Server:** one controller and one update endpoint serve both. One
  validation class with two levels: _draft_ (only types and lengths, so
  anything half-finished can be saved) and _publish_ (title, category, at
  least one photo with alt text, and a price when the piece is for sale).

Details appear only when known: every field in Details is optional.

### Never losing her work

| Risk                                              | Handling                                                                                                                                                     |
| ------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| She closes the browser mid-wizard                 | "Add a piece" creates a draft at once. Drafts save themselves a moment after each change and on every step. The dashboard lists drafts with "Carry on"       |
| The connection drops, or the save fails           | The form keeps what she typed and says "Not saved yet. Trying again…" with a retry. Unsaved text is also kept in the browser and offered back after a reload |
| Her session expires while she writes              | The same browser copy survives signing in again                                                                                                              |
| She edits a piece that is already on the site     | Published pieces do **not** save themselves, so half-typed text never goes live. There is a Save button, and leaving with unsaved changes asks first. See Q7 |
| She leaves the page by accident                   | Drafts are already saved; published pieces ask first                                                                                                         |
| She removes a photo or trashes a piece by mistake | "Undo" in the confirmation message; Removed photos and Trash views after that                                                                                |
| The same piece is open in two tabs                | A save carries the version it started from; if the piece changed meanwhile she is told and can reload                                                        |
| She publishes something incomplete                | Publish runs the _publish_ checks and lists what is missing in plain words, each linking to its field. The draft stays saved                                 |

Validation messages are written for her, next to the field, and never
discard input. In the wizard, a step with a problem is marked in the step
list.

## 7. Studio navigation

Addresses move under `/studio`. The starter kit's dashboard and settings
pages are restyled into this structure rather than kept beside it.

```
Home            What needs attention; three big actions; drafts
Artwork         Search and filter; Add a piece; Trash
Pages           About, Contact, others
─────────────
Site settings   Theme, home page words, contact email, shipping   (permission)
People          Invite, roles, disable, reset two-factor          (permission)
Activity        Who changed what                                  (permission)
─────────────
My account      Name and email, password, two-factor, passkeys,
                trusted devices, light or dark
View the site · Sign out
```

- Orders and Messages appear in later phases; no placeholders now.
- A person sees only what their role allows. The server enforces it; the
  menu merely reflects it.
- Home's three actions: Add a piece, Edit my About page, Find a piece.
- Plain words throughout ("Add a piece", "On the site", "Move to trash").
  Final wording is checked in the usability exercise.
- The studio keeps its neutral palette (`D-008`) and uses the shared
  components. It must be comfortable on a tablet and usable on a phone.

## 8. Permissions and security

### Roles

| Permission         | Owner | Admin | Editor |
| ------------------ | ----- | ----- | ------ |
| Use the studio     | ✓     | ✓     | ✓      |
| Artwork and prints | ✓     | ✓     | ✓      |
| Pages              | ✓     | ✓     | ✓      |
| Site settings      | ✓     | ✓     |        |
| People, activity   | ✓     | ✓     |        |

Following `D-037`, an admin can do everything. The owner differs in one
way: the owner account cannot be disabled, demoted or removed by anyone
else, and there is always at least one. Five permissions, not the drafts'
nine; more are added when orders and messages exist. See Q3.

Every studio route names the permission it needs. A test walks every
studio route as each role and as a signed-out visitor.

### Accounts

- Public registration is switched off, with a test that the address is
  gone.
- The first owner is created by a command on the server that asks for the
  password. No account or password is ever seeded.
- Others are invited by email: a single-use link that expires in 72 hours;
  only its hash is stored.
- Two-factor is required for every studio account: a new person is taken
  to set it up before they can use anything else. See Q5.
- Disabling a person ends their sessions and trusted devices at once. Not
  possible on yourself or the last owner.
- Resetting someone's two-factor is owner-only, needs the owner's password
  again, clears their codes and trusted devices, is logged, and emails
  them.

### Trusted devices

The most security-sensitive piece of the phase (`D-007`).

- After a correct two-factor code, "Trust this device for 90 days" stores
  a random 256-bit token in a cookie that scripts cannot read and that is
  sent only over HTTPS. The database keeps only its hash, with the user,
  a readable label, last use and expiry.
- At the next sign-in, a correct password plus a valid, unexpired token
  **belonging to that same user** skips the code. Anything else asks for
  the code as usual. The password is always required; a trusted device
  never signs anyone in by itself.
- 90 days from when it was trusted, not extended by use.
- Listed under My account with last use; revoke one or all. All are
  revoked on password change, on two-factor reset or removal, and when the
  account is disabled.
- Tests: another user's token, an expired one, a revoked one, a tampered
  cookie, revocation on each trigger, and that the rate limits still apply.
- This package gets a separate security review before it is accepted.

### Elsewhere

- Password re-entry before people, two-factor and device changes.
- Uploads validated by content; originals outside the web root; no SVG.
- Rich text cleaned on save in one place.
- Drafts, archived and trashed items are excluded by a single `published`
  scope, tested now, so that Phase 4 cannot leak them by omission.
- The activity log records who did what to which item: created, published,
  archived, trashed, restored, photo removed, settings changed, person
  invited or disabled, role changed, two-factor reset, device trusted or
  revoked. It never records passwords, tokens or page content.

## 9. Work packages

Each is bounded enough to delegate and review on its own. All land on one
branch, `phase-3-studio-and-catalog`, and end in one pull request.

| #   | Package                                                                                                                                        | Depends on                     | Notes                                              |
| --- | ---------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------ | -------------------------------------------------- |
| 0   | **Verify the host.** Record PHP and MariaDB versions, image library and WebP, upload, memory and time limits, cron frequency, disk limits, SSH | —                              | Needs the owner's access. No code. Gates package 4 |
| 1   | **Data model.** Migrations, models, enums, factories, seeders, the `published` scope, rich text cast, activity recorder                        | —                              | Start from the drafts as corrected in section 3    |
| 2   | **Access.** Roles and permissions, registration off, owner command, `/studio` route group, the route-by-role test                              | 1                              | Security-sensitive                                 |
| 3   | **Studio shell.** Layout, navigation, Home, shared form parts (field, save state, confirm, undo message), sign-in helper for browser tests     | 2                              |                                                    |
| 4   | **Browser tests in CI.** A second app instance on its own database serving built assets; a small, reliable gate                                | 3                              | See section 10. Early, so later packages add to it |
| 5   | **Photo pipeline.** Disks, upload, checksums, queued sizes, remove and restore, `photos:verify`, the photos field                              | 0, 1, 3                        | The preservation tests are the acceptance          |
| 6   | **Artwork.** List with search, edit form, wizard, self-saving drafts, trash                                                                    | 3, 5                           | The largest package; the heart of the phase        |
| 7   | **Prints.** The prints field inside Selling                                                                                                    | 6                              | Small                                              |
| 8   | **Pages.** List, edit with the rich text editor and pictures, system pages                                                                     | 3, 5                           | Carries the browser-to-database round-trip test    |
| 9   | **Site settings.** Settings store, screen, theme picker with previews; `Themes::active()` reads the setting                                    | 3                              |                                                    |
| 10  | **People.** Invitations, roles, disable, reset two-factor                                                                                      | 2, 3                           | Security-sensitive                                 |
| 11  | **Trusted devices** and the My account security screens                                                                                        | 2, 3                           | Most careful review                                |
| 12  | **Activity screen**                                                                                                                            | 3, and the others' log entries | Small                                              |
| 13  | **Guide and usability exercise.** A short illustrated guide; sample content; the exercise in section 12; fixes from it                         | all                            |                                                    |

Order: 0 and 1 first; then 2, 3, 4 in sequence; then 5, 8 (text part), 9,
10 and 11 can proceed side by side; 6 follows 5; 7, 12 and 13 close.

The stronger model does 2, 5, 6, 10 and 11; the others suit a lighter one.
The steward reviews each package independently and checks interface work
in the browser before accepting it.

## 10. Test strategy

| Layer                       | Covers                                                                                                                                                                                                                           |
| --------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| PHP feature tests (MariaDB) | Every route by role; draft and publish validation, including server-side length limits; soft delete and restore; the photo table in section 5 using real sample images; settings; invitations; trusted devices; activity entries |
| Static analysis             | Larastan level 7, TypeScript, as now                                                                                                                                                                                             |
| Browser tests               | The journeys below, on desktop, with the wizard and photo upload also on a phone viewport                                                                                                                                        |
| Usability exercise          | Section 12                                                                                                                                                                                                                       |

**Sample photographs** for the pipeline and for layout: portrait,
landscape, square, a long panorama, a tall narrow piece, one taken
sideways so its orientation flag matters, and one large file near the
limit. Each must come out whole, the right way up and uncropped.

**Browser journeys:**

1. Sign in; a trusted device is not asked for a code the second time.
2. Add a piece through the wizard with photos; it appears in the list.
3. Leave the wizard halfway, come back, carry on.
4. Edit a published piece; leaving with unsaved changes asks first.
5. Remove a photo and restore it; trash a piece and restore it.
6. **Persistence round trip:** write a page with every kind of formatting
   and a picture, save, reload from the database, and confirm the editor
   and the rendered page show the same content; save again unchanged and
   confirm the stored text did not change.
7. An editor does not see, and cannot open, Site settings or People.

**Where they run.** Studio tests change data, so they must not run against
the development database. Proposal: a second app instance inside the
existing Compose `browser` profile, on its own port and its own
`cornelia_e2e` database, rebuilt before each run and serving compiled
assets. Nothing is added to the host. The same arrangement is what CI
runs, which gives the CI gate required by the end of this phase: the
smoke tests plus journeys 2, 6 and 7, on Chromium, with one retry. The
full set stays a local command.

## 11. Acceptance criteria

1. Cornelia completes the exercise in section 12.
2. An editor cannot reach Site settings, People or Activity, by menu or by
   address.
3. Every row of the preservation table holds, proven by checksum tests;
   no studio route hard-deletes a listing, page or photograph.
4. Portrait, landscape, square and irregular sample photographs appear
   whole and uncropped at all three sizes.
5. Public derivatives carry no location metadata.
6. An interrupted wizard loses nothing; a failed save loses nothing.
7. Stored rich text is always sanitized; length limits hold on the
   server; the persistence round trip passes.
8. Trusted devices pass their security tests and the separate review.
9. Public registration is off; no credentials are seeded.
10. Changing the theme in Site settings restyles the public pages.
11. `make ci`, the browser tests and the CI browser gate pass.
12. No `Spin` or 3D code exists.
13. The Hostinger capability table is filled in with verified values.

## 12. Usability exercise for Cornelia

The point is to find where the studio confuses her, not to test her.

**Setting.** Her usual device and browser, her own photographs of a real
piece, the guide on the table. The owner sits beside her, says as little
as possible, and writes down every hesitation, wrong turn and question. If
she is stuck for about a minute, he helps and marks the task as helped.

**Tasks**, given as plain requests:

1. Sign in. (Later in the session: sign in again and notice no code is
   asked for.)
2. "Add this stone to your studio with these three photos."
3. Stop halfway through a second piece, close the browser, come back and
   finish it.
4. "You spelled the title wrong. Fix it, and change the price."
5. "That photo is blurry. Swap it for this one."
6. "This one has sold. Mark it."
7. "Add a paragraph and a picture to your About page."
8. "You threw one away by mistake. Get it back."

**Passing.** Tasks 2, 4, 6 and 7 done without help; nothing lost at any
point; nothing she says she would be afraid to do alone. Every hesitation
is listed with a fix or a reason for leaving it. Fixes are made, and any
task that needed help is tried again, before the pull request.

The rich text toolbar on a phone (four to five rows today) is assessed
here; if it gets in her way it is simplified for small screens.

## 13. Decisions needed before implementation

Each has the steward's recommendation. None is decided.

| #   | Question                                                                                                                                                                           | Recommendation                                                                          |
| --- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------- |
| Q1  | The brief says about 142 works are catalogued. Where does that catalogue live (spreadsheet, folders of photos, the old site)? Should it be imported by a tool, and in which phase? | Share a sample now so the fields fit; build the import in Phase 6 with the real content |
| Q2  | Made-to-order themes: Phase 3, or Phase 5 with the order builder?                                                                                                                  | Phase 5                                                                                 |
| Q3  | Roles: admin can do everything, editor cannot reach settings, people or activity, owner is protected. Agreed? Which role will Cornelia have?                                       | As stated; Cornelia as admin, you as owner                                              |
| Q4  | Removed photographs and trashed pieces are kept indefinitely, with no permanent delete in the studio. Acceptable, given it uses disk space?                                        | Yes; revisit only if the host's disk limit forces it                                    |
| Q5  | Require two-factor for every studio account?                                                                                                                                       | Yes, softened by trusted devices and passkeys                                           |
| Q6  | What does she photograph with, and on what does she use the studio? iPhones save HEIC files, which need either conversion on the phone or support on the server                    | Decide once known; test with her real photos early                                      |
| Q7  | Drafts save themselves; pieces already on the site need Save. Agreed?                                                                                                              | Yes                                                                                     |
| Q8  | Drop the free-text "kind" field and use the collection's name?                                                                                                                     | Yes                                                                                     |
| Q9  | No manual ordering of pieces; the gallery shows featured, then newest. Agreed?                                                                                                     | Yes; add ordering later if she asks                                                     |
| Q10 | May Cornelia add subjects (filter tags) herself? Collections?                                                                                                                      | Subjects yes, in Site settings; collections fixed at three                              |
| Q11 | Where does the exercise happen: on your computer, or on a private test address on Hostinger? The second needs the deploy workflow earlier than Phase 6                             | Your computer, unless she cannot come to it                                             |
| Q12 | The Hostinger facts in package 0. Can you provide access or the answers?                                                                                                           | Needed before package 5                                                                 |
| Q13 | The second app instance and `cornelia_e2e` database for browser tests (containers only, nothing on the host)                                                                       | Approve as part of this plan                                                            |
| Q14 | Wording: "Artwork" or "Pieces" in the menu; "On the site / Draft / Hidden" for status                                                                                              | Try "Artwork" and those three; settle in the exercise                                   |

## 14. Risks

| Risk                                                                             | Handling                                                                            |
| -------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------- |
| The host cannot generate large WebP files                                        | Package 0 before package 5; fallbacks listed in section 5                           |
| Self-saving and the unsaved-changes guard interact badly with Inertia navigation | Build and browser-test the save behaviour first, on one field, before the full form |
| Trusted devices weaken sign-in                                                   | Narrow design, hostile tests, separate review                                       |
| The wizard and form drift apart                                                  | One section definition; a test that both render the same field set                  |
| The phase grows                                                                  | The Out list in section 2; anything new goes to the owner first                     |
| Browser tests in CI become flaky                                                 | Small gate, one retry, built assets, own database; widen only when stable           |
