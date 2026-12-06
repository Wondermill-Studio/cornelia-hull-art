# Phase 3 plan: studio and catalog

> **Status: APPROVED AS AMENDED by the owner on 5 December 2026 (`D-060`).**
> This is the working plan for the phase. Significant architectural
> changes, unresolved decisions and anything that changes an external
> environment still go to the owner first. Phase 3 is not accepted until
> Cornelia has had the chance to complete the usability exercise remotely
> and material issues are fixed (`D-079`).

First proposed 5 December 2026 by the steward; amended after the owner's
decisions and an independent review. Background is in the
[project brief](../project-brief.md); identifiers such as `D-039` refer to
the [decision register](../decisions.md). Progress is tracked in
[project status](../project-status.md), not here.

**How to read the labels.** Where it matters, a statement is marked:

| Label        | Meaning                                                              |
| ------------ | -------------------------------------------------------------------- |
| **Owner**    | The owner decided it in so many words; the register has the entry    |
| **Approved** | A steward recommendation the owner approved with the plan            |
| **Steward**  | An implementation choice delegated to the steward; open to challenge |
| **Assumed**  | Believed but not verified                                            |
| **Open**     | Not yet decided                                                      |
| **Deferred** | Deliberately left for a later phase                                  |

## 1. Goal

Give Cornelia a private studio in which she can add a piece with photos,
edit it later and edit her pages, on her own, and feel comfortable doing
it. Build the catalog those listings live in, so that Phase 4 can build
the public gallery against real content.

The phase is accepted when (from the brief):

- Cornelia adds a piece with photos through the wizard and edits her bio
  without help.
- An editor role cannot reach settings or people.

Section 12 turns these into checkable criteria.

### Sizing

This is a website for one artist with about 142 pieces and two people
signing in. The plan deliberately avoids: a general revision history,
approval workflows, a page builder, a media library separate from
listings, configurable roles, multiple languages, bulk editing, RAW
processing and digital asset management. Where a simpler design is safe,
it is the one chosen.

## 2. Scope

### In

Data model for the catalog; roles and permissions with ownership
protection; studio layout and navigation; photo pipeline with source
preservation and a media privacy boundary; artwork list, edit form and
wizard with autosave and staged edits; prints; pages with rich text; site
settings including the theme picker and subjects; people and roles;
two-factor, passkeys and trusted devices; activity log; an isolated
browser-test application and a CI gate; verification of the host; a
private staging deployment for remote usability testing; a short
plain-language guide for Cornelia.

### Out

- Anything a visitor sees: home, gallery, artwork page, About, Contact
  (Phase 4). The `/` welcome page stays as it is.
- Orders, cart, payments, holds, inquiries and their tables (Phases 4
  and 5). **No commerce controls appear in the studio** until they work.
- **Made-to-order themes** and their tables: Phase 5, with the order
  builder (**Owner**, `D-062`).
- 3D viewers and everything named `Spin` (`D-014`).
- Production launch, automated backups, operational hardening (Phase 6).
- **Importing the existing catalog**: Phase 6 (**Owner**, `D-061`). This
  phase only shapes the model so the import is possible; see
  [catalog-assessment.md](../catalog-assessment.md).
- A manual ordering interface for pieces (**Deferred**, `D-069`).
- HEIC/HEIF support, unless her real device files require it (`D-066`).

## 3. Owner decisions on the fourteen questions

| #   | Question           | Decision (**Owner**)                                                                                                         | Register |
| --- | ------------------ | ---------------------------------------------------------------------------------------------------------------------------- | -------- |
| Q1  | Existing catalog   | In the owner's archive. Inspected read-only; full import in Phase 6                                                          | `D-061`  |
| Q2  | Made-to-order      | Phase 5                                                                                                                      | `D-062`  |
| Q3  | Roles              | The owner is owner; Cornelia is an administrator; editors have no administrative access; ownership is protected              | `D-063`  |
| Q4  | Permanent deletion | None through the studio. Removed photographs and trashed pieces stay recoverable                                             | `D-064`  |
| Q5  | Two-factor         | Required for every studio account, softened by trusted devices and passkeys                                                  | `D-065`  |
| Q6  | Devices            | She photographs with an Android phone and a digital camera; a professional camera is coming. Her studio device is her laptop | `D-066`  |
| Q7  | Saving             | Drafts save themselves; published content needs an explicit Save                                                             | `D-067`  |
| Q8  | Kind               | The free-text field is removed in favour of category, medium and support                                                     | `D-068`  |
| Q9  | Ordering           | No ordering interface now; an optional curation field stays in the model; a predictable default order                        | `D-069`  |
| Q10 | Subjects           | Managed in Site settings. The three collections are fixed for now                                                            | `D-070`  |
| Q11 | Usability testing  | Cornelia tests remotely on her own laptop through a private staging deployment                                               | `D-071`  |
| Q12 | Hosting            | Hostinger's "Unlimited web hosting" plan. Verify the account's real capabilities before relying on them                      | `D-072`  |
| Q13 | Browser testing    | The separate application and database are approved, fully isolated                                                           | `D-073`  |
| Q14 | Terminology        | Proceed with the proposed plain words; refine through usability testing                                                      | `D-074`  |

Still **Open**, and not to be changed by the steward: repository
visibility (treated as public), GitHub branch protection, the Doppler
workplace (`D-078`).

## 4. What the drafts branch is worth

The local branch `wip/domain-drafts` was reviewed as source material. It
was never run. Findings that shape this plan:

| Finding                                                                                  | Consequence                                                           |
| ---------------------------------------------------------------------------------------- | --------------------------------------------------------------------- |
| The three models with photos cannot load: two traits define the same method              | Conversions are registered by a helper, not a competing trait         |
| A hard delete of a listing, or any delete of a page, destroys the original photographs   | Section 6: nothing in the studio hard-deletes                         |
| Original photographs would sit in a public folder, and are served when a size is missing | Originals go on a private disk; nothing private is on the public disk |
| Three sizes are generated inside the upload request, with a 10 MB limit                  | Section 6: queued generation; limits set from the verified host       |
| The admin role lacks settings and people, against `D-037`                                | Section 9                                                             |
| A second, different rich text sanitizer                                                  | Discard; the Phase 2 `RichText` is the only one                       |
| No holds, no activity log, no disabled flag for users                                    | Added here where Phase 3 needs them                                   |
| Money is whole cents; images are fitted, never cropped; slugs are stable                 | Keep                                                                  |

Reusable with corrections: the catalog migration (without `spins`, `kind`
and the made-to-order tables), the enums for status and availability, the
slug trait, the settings store, the trusted devices table. Everything else
is rewritten or deferred.

## 5. Data model

Validated against the existing archive; the evidence is in
[catalog-assessment.md](../catalog-assessment.md). Money is whole cents in
unsigned integers.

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

| Table                 | Columns                                                                                                                                                                                                                                                                                                                              | Notes                                                                                    |
| --------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------- |
| `categories`          | name, singular, slug (unique), description, sort_order                                                                                                                                                                                                                                                                               | Seeded and fixed: Stones, Painted objects, Paintings and drawings                        |
| `subjects`            | name, slug (unique), sort_order, deleted_at                                                                                                                                                                                                                                                                                          | Seeded: Landscapes, Wildlife, Animals and Pets, Whimsy. Managed in Site settings         |
| `artwork_subject`     | artwork_id, subject_id (joint primary key)                                                                                                                                                                                                                                                                                           |                                                                                          |
| `artworks`            | category_id (nullable), title, slug (unique, nullable until first published), summary, description (rich text), status, availability, year, medium, support, dimensions, price_cents (nullable), is_featured, sort_order (nullable), private_note, source_ref (unique, nullable), lock_version, published_at, timestamps, deleted_at | See below                                                                                |
| `print_options`       | artwork_id, label, price_cents, stock (nullable = unlimited), is_active, sort_order                                                                                                                                                                                                                                                  | Unique on (artwork_id, label)                                                            |
| `pages`               | title, slug (unique), intro, body (rich text), meta_description, status, is_system, lock_version, timestamps, deleted_at                                                                                                                                                                                                             | Seeded: About, Contact, as system pages                                                  |
| `settings`            | key (primary), value (JSON)                                                                                                                                                                                                                                                                                                          | Theme, headline, home text, contact email. Shipping and shop switch arrive with the shop |
| `media`               | The media library's table, plus: state, checksum_sha256, source_ref (nullable), replaces_media_id (nullable), public_token, deleted_at                                                                                                                                                                                               | One row per photograph; section 6                                                        |
| `trusted_devices`     | user_id, token_hash (unique), label, ip_address, last_used_at, expires_at                                                                                                                                                                                                                                                            | Section 9                                                                                |
| `activity_log`        | user_id (nullable), action, subject_type, subject_id, summary, created_at                                                                                                                                                                                                                                                            | Our own small table, not another package                                                 |
| `users` (change)      | add disabled_at                                                                                                                                                                                                                                                                                                                      |                                                                                          |
| Roles and permissions | The permission library's five tables, unchanged                                                                                                                                                                                                                                                                                      |                                                                                          |
| `invitations`         | email, role, token_hash, invited_by, expires_at, accepted_at                                                                                                                                                                                                                                                                         | Section 9                                                                                |

Not created in this phase: `orders`, `order_items`, `inquiries`,
`artwork_holds`, made-to-order tables, `spins`.

Details:

- **Status** is draft, published or archived. **Availability** is not for
  sale (the default), available, on hold or sold. In this phase Cornelia
  sets the first, second and fourth by hand. "On hold" is set only by the
  shop in Phase 5 and is not offered in the form.
- **No `kind`** (**Owner**, `D-068`). What a piece is comes from its
  category, medium and support. The archive's ten finer categories fold
  into the three collections exactly; the finer wording belongs in medium
  and support.
- **Order** (**Owner** for the requirement, **Steward** for the rule,
  `D-069`, `D-083`). `sort_order` is an optional curation position that no
  screen edits yet. The default order everywhere is: curation position
  where set, lowest first; then most recently first-published; then most
  recently created. Featured pieces are a separate selection, not an
  ordering.
- **`published_at`** is set the first time a piece is published and never
  changes afterwards.
- **`source_ref`** (**Steward**, `D-084`) holds the stable identifier of a
  piece in an outside catalog. Blank for pieces made in the studio. With
  the checksum and source reference on each photograph it makes a future
  import repeatable. Nothing in Phase 3 writes it except tests.
- **`private_note`** (**Steward**): an optional note only studio users
  see. The archive's cataloguing notes have nowhere else to go, and an
  artist's own reminders ("frame is chipped") are useful. It sits behind
  "More" in the form.
- **Slugs** are generated from the title when a piece is first published
  and never change afterwards, so no public address ever breaks. Until
  then a piece has none: most existing titles are unconfirmed proposals,
  and a draft's title is expected to change. Studio addresses use the
  record's number. Editing a slug by hand is not offered.
  Pages follow the same rule (`D-092`); About and Contact keep their
  fixed addresses.
- **Deleting is always recoverable** (**Owner**, `D-064`). Listings,
  pages, subjects and photographs are soft-deleted. Foreign keys from
  `print_options` and `artwork_subject` to `artworks` use _restrict_, so
  the database itself refuses a hard delete of a listing with anything
  attached.
- **`lock_version`** increases with every save and guards against two
  tabs overwriting each other (section 7).
- **Rich text** columns are cleaned by `RichText::clean()` in one place, a
  model cast, so no controller can forget. Length limits are validated on
  the server, counted on the text without markup.
- **A `published` scope** on artworks, pages and media is the only way
  public code reads them. It is written and tested now so Phase 4 cannot
  leak a draft by omission.

## 6. Photographs

### Three kinds of photograph

(**Owner**, `D-075`.)

| Kind                       | Where it lives                                                                    | The website's job                                       |
| -------------------------- | --------------------------------------------------------------------------------- | ------------------------------------------------------- |
| Photographic masters       | The owner's archive, outside the website: RAW, TIFF, layered files, every version | None. The site is not an asset manager or RAW processor |
| Website source photographs | The site's private storage, exactly as uploaded                                   | Keep byte for byte; never rewrite; never expose         |
| Web derivatives            | Generated from the source                                                         | Regenerate at will; publish only for published pieces   |

The rule (`D-039`): no operation in the application may destroy the only
source photograph of a piece.

### Storage and the publication boundary

(**Owner** for the requirement, `D-076`; **Steward** for the mechanism,
`D-081`, to be proven in work package 6.)

| What                                 | Disk                                          | Reachable from the web                                       |
| ------------------------------------ | --------------------------------------------- | ------------------------------------------------------------ |
| Source upload                        | `originals`, private                          | Never. Staff download it through an authorised studio route  |
| Three WebP sizes (480, 1200, 2400px) | `derivatives`, private                        | Only to signed-in staff, through an authorised studio route  |
| Published copies of those sizes      | `public`, under an unguessable per-photo path | Yes, as plain files the web server serves and browsers cache |

**A photograph is public exactly when all of these hold:** its piece (or
page) is published and not in the trash; the photograph is live, meaning
neither staged nor removed; and its sizes exist. Publishing copies the
derivative files to the public disk; unpublishing, archiving, trashing,
removing or replacing deletes those public copies. Only regenerable
derivative copies are ever deleted, never a source.

- One place decides and performs this (`PhotoPublisher`). Nothing else
  writes to the public disk.
- `photos:reconcile` compares the public disk with what should be public,
  removes anything that should not be there, restores anything missing,
  and reports. It runs after deploys and on a schedule.
- The public path contains a random token stored on the photograph, so an
  address cannot be guessed from a piece's number, and a photograph that
  is unpublished and later republished can be given a new address.
- Plain files are used because a gallery page loads many images and
  shared hosting should not start PHP for each one.

**Limits to state plainly.** A photograph that was once public may already
have been downloaded, cached by a browser, or copied by a search engine or
another site. Unpublishing stops this site from serving it; it cannot
recall copies that left. Public files are served with long cache
lifetimes, so a visitor who already loaded an image may keep seeing it
from their own cache.

### Recorded for every photograph

SHA-256 checksum, original file name, byte size, pixel width and height
after orientation is applied, and the true pixel size of each derivative.
`photos:verify` re-checks every source against its checksum and reports
anything missing or altered.

### What each action does

| Action in the studio         | Effect on the source                                                                                                                                    |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Upload                       | Stored once; never modified                                                                                                                             |
| Generate or regenerate sizes | Reads the source; writes only derived files                                                                                                             |
| Remove a photo from a piece  | Soft delete. File stays. Shown under "Removed photos" on that piece with Restore                                                                        |
| Replace a photo              | Adds the new one in the old one's position with its label and alt text; the old one becomes a removed photo linked to its replacement. Never overwrites |
| Move a piece to the trash    | Soft delete of the listing. Photos untouched; public copies withdrawn                                                                                   |
| Restore a piece              | Everything returns. It comes back as it was, including published                                                                                        |
| Permanently delete           | **Not available in the studio** (`D-064`)                                                                                                               |

Tests assert each row by comparing the stored file's checksum before and
after, and assert that no studio route can hard-delete a listing, page or
photograph.

**The media library must be observed, not assumed.** Before the pipeline
is built on it, work package 6 starts with a short investigation, recorded
in the status document, of what the installed version actually does to
files on: removal, soft deletion, restoration, replacement, force
deletion, moving between disks, regenerating conversions, and deleting the
owning model. If any path can destroy a source, that path is closed or the
storage of sources is taken out of the library's hands.

### Derivatives

- 480, 1200 and 2400 pixel WebP are the approved initial defaults
  (**Owner**, `D-075`), held in configuration. Fitted within the bound,
  **never cropped, never distorted, never enlarged**: a source smaller
  than a bound is not scaled up, and the derivative records its true size.
  Half the existing photographs are smaller than 2400 pixels.
- **Orientation** from the camera is applied to the pixels, then the flag
  is dropped. An invalid flag is treated as "normal".
- **Colour.** Derivatives are converted to sRGB. A source with an embedded
  profile is converted from it; a source with none is taken to be sRGB.
  Most existing photographs carry no profile; a professional camera may
  well produce Adobe RGB or Display P3.
- **Metadata.** Location, camera, serial number, author and software
  fields are not carried into derivatives. A test checks this on a sample
  that has them.
- Generated on the queue, not inside the upload request. The photo tile
  shows the browser's own preview at once, then "Preparing…" until the
  sizes exist. If generation fails, the tile says so with "Try again";
  the source is safe either way.
- **Retry and regeneration.** A failed job is retried a bounded number of
  times, then marked failed and visible. `photos:regenerate` rebuilds
  sizes for one photograph, one piece, or everything, and is safe to run
  repeatedly.
- Each photo has a label (free text, with suggestions such as Front,
  Reverse, Detail, Side; the archive uses about a hundred different
  ones), alt text, and stored width and height so pages reserve the right
  shape. The first photo is the cover; order changes by dragging or with
  Move up / Move down buttons.

### Uploads

- One file per request, with progress, cancel and retry per file. A
  failed file never blocks the others or the text fields.
- **Accepted:** JPEG, PNG and WebP. The file's leading bytes decide, not
  its name or the type the browser claims. The image must also decode.
- **Refused with a helpful message**, for example: "This is an iPhone HEIC
  photo, which the studio can't read yet. Open it on your phone, share it
  as 'Most compatible' or JPEG, and add that instead." Likewise for RAW,
  TIFF, PSD, PDF, SVG and video.
- **Limits, all in configuration and set from the verified host:** file
  size (target 25 MB; the largest existing file is 12.5 MB), decoded
  pixels (target 60 megapixels, to allow a modern professional camera),
  longest side, and the image library's memory and time for one
  conversion. A file inside the byte limit but beyond the pixel limit is
  refused before it is decoded in full.
- **Duplicates.** Adding the same file twice to one piece is noticed by
  checksum and she is asked, not blocked. The same file on two pieces is
  allowed: a group photograph legitimately shows several.
- **Interrupted uploads and orphans.** An upload that never completes
  leaves at most a temporary file, removed by a scheduled clean-up after
  a day. A photograph row whose file is missing, and a file with no row,
  are reported by `photos:reconcile`. The clean-up may delete temporary
  files and stray derivatives. **It never deletes anything on the
  `originals` disk**; unexplained files there are reported for a person
  to look at.

### Depends on the host

Queued generation assumes cron runs the scheduler every minute and that
the host's image library can write WebP within its memory limit. The dev
container has Imagick with WebP, a 64 MB upload limit and 512 MB of
memory; **none of this is verified on Hostinger** (**Assumed**). Work
package 0 checks it, and **gates work package 6**. If the host cannot do
it, the fallbacks are, in order: smaller working memory through the image
library's settings; generating one size per scheduler run; preparing
large photographs on the laptop before upload; chunked uploads.

### Before real photographs go in

(**Owner**, `D-077`.) Before any real artwork is entrusted to the
application alone, an independent recoverable copy of the source
photographs must exist. Until Phase 6's automated backups, that means: the
owner's archive remains the master copy of everything uploaded, and on
staging a documented manual export of the `originals` disk and database
is taken after each session in which real photographs were added.

## 7. Artwork form and wizard

### One set of parts

(**Approved**, with the owner's list of what must be shared.)

```
ArtworkSections (one definition: id, title, fields, which errors belong to it)
├─ Photos        PhotosField
├─ What it is    Title, Collection, Subjects, Summary
├─ Details       Year, Medium, Support, Dimensions, Description (rich text)
├─ Selling       Availability, Price, PrintsField
└─ Review        read-only summary, with what is still missing
```

The edit form and the wizard share the same field components, the same
form state and data contract, the same validation rules, the same photo
and print components, and the same save behaviour and error handling. A
test asserts that both render the same field set.

- **Edit form:** every section on one page under headings, with a bar
  that stays in view holding the save state and the primary button in the
  same place on every screen.
- **Wizard:** the same sections one at a time with Back and Next, ending
  in Review. Linear, but every earlier step can be revisited from the
  step list at any time.
- **Progressive disclosure.** Each section shows what most pieces need.
  The rest sits behind "More details": private note, print options when
  she offers none, the featured switch. A field is not shown merely
  because the table has a column.
- **Server:** one controller and one save endpoint serve both. One
  validation class with two levels: _draft_ (only types and lengths, so
  anything half-finished can be saved) and _publish_ (title, collection,
  at least one prepared photo with alt text, and a price when the piece
  is for sale).

### One save contract

(**Steward**, `D-082`.)

A save sends the **whole intended state** of the piece: its fields, the
ordered list of its photographs with each one's label and alt text, the
photographs to remove, and its print options, together with the
`lock_version` the editor started from and a client-generated identifier
for that save. The server applies all of it in one database transaction
or none of it, then publishes or withdraws public photo copies to match.

### Drafts save themselves; published pieces wait for Save

(**Owner**, `D-067`.)

|                                          | Draft                                              | Published                                                                                                                             |
| ---------------------------------------- | -------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| Text, price, prints, photo order, labels | Saved a moment after each change and on every step | Held in the editor until **Save changes**                                                                                             |
| Uploading a photo                        | Stored and attached to the draft                   | Stored as a **staged** photo: private, invisible to the public, not yet part of the piece                                             |
| Removing a photo                         | Removed (recoverable)                              | Marked for removal in the editor; nothing happens until Save                                                                          |
| Leaving without saving                   | Nothing to lose                                    | She is asked. **Discard changes** leaves the public listing exactly as it was; staged photos become removed photos, still recoverable |

This staging of photographs is the whole mechanism: a photograph state and
a transactional save. There is no revision history, no second copy of the
piece and no drafts-of-published table. A general revision system would
need the owner's approval (`D-067`).

Publishing, unpublishing ("Take off the site") and moving to the trash are
explicit actions with their own buttons, never side effects of a save.

### Autosave and recovery

Built and proven first on a small form (work package 5: a page's title
and intro) before the artwork editor depends on it (**Owner**). One
client-side save queue per record is the only thing that talks to the save
endpoint.

| Situation                                     | Handling                                                                                                                                                                                                                       |
| --------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Saves completing out of order                 | One request in flight per record. A change made meanwhile is queued, and only the newest queued state is sent next. The server ignores a save whose identifier it has already applied                                          |
| Two tabs, or two people, on one record        | Every save carries `lock_version`. If the record has moved on, the save is refused and she sees: "This piece was changed somewhere else." with **Show me the latest** and **Keep my version**. Nothing is overwritten silently |
| Publishing while an autosave is pending       | Publish first waits for the queue to empty, then runs the publish checks against what was actually saved                                                                                                                       |
| The connection drops                          | State shows "Not saved yet. Trying again…"; retries back off; a **Try now** button; typing continues                                                                                                                           |
| The session expires                           | The save is refused as signed-out, not as an error page. She signs in again in the same tab and the queued save goes through                                                                                                   |
| Validation fails                              | The message appears beside the field in her words. **What she typed stays in the field.** For a draft, the valid fields are still saved                                                                                        |
| The browser closes or reloads                 | Unsaved state is kept in the browser and offered back: "You have changes from 3:42 pm that weren't saved. **Restore them** or **Discard**"                                                                                     |
| Recovery data is older than the server's copy | It is offered only with that warning, never applied automatically; discarding it is the default action                                                                                                                         |
| Whose recovery data                           | Keyed by signed-in user and record. Another user on the same computer never sees it, and it is cleared on sign-out                                                                                                             |
| Expiry and clean-up                           | Removed after a successful save, on discard, and when older than seven days                                                                                                                                                    |
| What she sees                                 | Four states in one fixed place, in words and an icon, announced to screen readers: **Saved**, **Saving…**, **Not saved yet**, **Couldn't save**                                                                                |

Recovery data holds text fields and the arrangement of photographs, never
file contents; a photograph is either uploaded or it is not.

## 8. Studio experience

(**Owner**: laptop first; approved navigation and shortcuts.)

Addresses move under `/studio`. The starter kit's dashboard and settings
pages are restyled into this structure rather than kept beside it.

```
Home            What needs attention; three big actions; drafts
Artwork         Search and filter; Add a piece; Trash
Pages           About, Contact, others
─────────────
Site settings   Theme, home page words, contact email, subjects   (permission)
People          Invite, roles, disable, reset two-factor          (permission)
Activity        Who changed what                                  (permission)
─────────────
My account      Name and email, password, two-factor, passkeys,
                trusted devices, light or dark
View the site · Sign out
```

- **Laptop first**, comfortable on a tablet, usable on a phone. The
  public gallery remains phone first.
- Readable type at a generous size; every control labelled in words;
  large photograph previews; the primary action in the same place on
  every screen; one obvious next step.
- Home's three actions: Add a piece, Edit my About page, Find a piece.
- Plain words throughout ("Add a piece", "On the site", "Move to trash")
  (**Owner**, `D-074`); refined in the usability exercise.
- Destructive actions are forgiving: an **Undo** in the confirmation
  message, then Removed photos and Trash views.
- Every interaction works by keyboard, with visible focus.
- A person sees only what their role allows. The server enforces it; the
  menu merely reflects it.
- Orders, Messages, shipping and the shop switch do not appear until the
  phase that makes them work.
- The studio keeps its neutral palette (`D-008`).
- The rich text toolbar on a phone is reviewed during implementation, but
  the laptop layout is not compromised to improve a less common case.

## 9. Permissions and security

### Roles

(**Owner**, `D-063`.)

| Permission                                    | Owner | Administrator | Editor |
| --------------------------------------------- | ----- | ------------- | ------ |
| Use the studio                                | ✓     | ✓             | ✓      |
| Artwork and prints                            | ✓     | ✓             | ✓      |
| Pages                                         | ✓     | ✓             | ✓      |
| Site settings                                 | ✓     | ✓             |        |
| People (editors and administrators), activity | ✓     | ✓             |        |
| Anything touching an owner or ownership       | ✓     |               |        |

The owner will hold the owner role and Cornelia the administrator role.

**Ownership protection.** Enforced in policies on the server, with a test
for each line:

- Only an owner can grant or remove the owner role.
- An administrator cannot invite an owner, and cannot change the role,
  email, password, two-factor or disabled state of an owner, or reset
  anything of an owner's. Invitations carry a role that is checked against
  the inviter's own level when the invitation is **accepted** as well as
  when it is sent.
- An administrator cannot raise anyone, themselves included, above
  administrator.
- The last owner cannot be removed, disabled or demoted, by anyone,
  including themselves.
- Account recovery (password reset by email) works for everyone but is
  always the account holder's own action; no one can trigger a change of
  another person's credentials except the owner-only "reset two-factor".

Every studio route names the permission it needs. A test walks every
studio route as each role, as a disabled user and as a signed-out visitor.

### Accounts

- Public registration is switched off, with a test that the address is
  gone.
- The first owner is created by a command on the server that asks for the
  password. No account or password is ever seeded.
- Others are invited by email: a single-use link that expires in 72
  hours; only its hash is stored.
- **Two-factor is required for every studio account** (**Owner**,
  `D-065`): a new person is taken to set it up before they can use
  anything else. A passkey satisfies it.
- **Disabling** a person ends their sessions and trusted devices at once.
- **Credential changes** (password, two-factor reset or removal, passkey
  removal) end that person's other sessions and all their trusted
  devices.
- **Fresh authentication** (password or passkey confirmed within the last
  few minutes) is required before: changing a password or email, anything
  under two-factor, passkeys or trusted devices, and every action in
  People.
- Resetting someone's two-factor is owner-only, clears their codes and
  trusted devices, is logged, and emails them.

### Trusted devices

The most security-sensitive piece of the phase (`D-007`, `D-065`).

- After a correct two-factor code, "Trust this device for 90 days" stores
  a random 256-bit token in a cookie that scripts cannot read, sent only
  over HTTPS, limited to this site. The database keeps only its hash,
  with the user, a readable label, last use and expiry.
- **A trusted-device token never signs anyone in.** It is looked at only
  after another factor has succeeded, and only to decide whether the
  extra code can be skipped.
- **Password sign-in:** correct password, plus a valid, unexpired token
  **belonging to that same user**, skips the code. Anything else asks for
  the code as usual.
- **Passkey sign-in:** a passkey is already a strong, phishing-resistant
  factor checked by the device. It signs her in with no password and no
  code, and does not consult or need a trusted-device token. **Assumed
  until verified:** exactly what the installed Fortify passkey
  implementation asserts about user verification, and how it interacts
  with the two-factor challenge, is to be read from the installed code in
  work package 12 before this is built. If the passkey flow cannot show
  that the user was verified, it is treated like a password and the code
  is asked for.
- 90 days from when it was trusted, not extended by use.
- Listed under My account with last use; revoke one or all. All are
  revoked on password change, on two-factor reset or removal, and when
  the account is disabled.
- **Regression tests:** another user's token; an expired one; a revoked
  one; a tampered or truncated cookie; a token presented without a
  password; a token for a disabled user; revocation on each trigger; that
  the sign-in and challenge rate limits still apply; that the token is
  compared in constant time; that the raw token never appears in the
  database, logs or activity log.
- **A separate security review** of this package, by a reviewer who did
  not write it, is required before it is accepted (**Owner**).

### Elsewhere

- Uploads validated by content; sources outside the web root; no SVG.
- Rich text cleaned on save in one place.
- The activity log records who did what to which item: created,
  published, taken off the site, trashed, restored, photo removed or
  replaced, settings changed, person invited or disabled, role changed,
  two-factor reset, device trusted or revoked. It never records
  passwords, tokens or page content.

## 10. Browser testing and the CI gate

(**Owner**, `D-073`.)

Studio tests change data, so they never run against the development
application. A second application instance runs inside the existing
Compose `browser` profile. Nothing is added to the host.

| Kept separate       | How                                                                                                                                                                          |
| ------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Database            | `cornelia_e2e_test`. The `_test` ending satisfies the existing safety check (`D-025`), which the instance also applies at start-up: it refuses to run against any other name |
| Storage and uploads | Its own storage root, outside the development `storage/`, on a named project volume                                                                                          |
| Sessions and cache  | In its own database; its own cookie name and cache prefix                                                                                                                    |
| Queue and scheduler | Jobs run inside the instance (its own queue table and worker); the development worker never sees them                                                                        |
| Mail                | Captured inside the instance, where tests can read it. Nothing is sent                                                                                                       |
| Configuration       | A fixed test environment with its own throw-away application key, generated at start; no Doppler secrets, no Stripe keys                                                     |
| Assets              | Compiled production assets, never the Vite dev server                                                                                                                        |

- Destructive operations (wiping and reseeding) are possible only against
  a database whose name ends in `_test`, checked in code, not by
  convention.
- **Repeatable:** the instance is rebuilt to a known state before each
  run, and each test creates what it needs under unique names.
- **Concurrent where supported:** tests do not depend on each other's
  data. Two whole runs at once on one machine are prevented by a lock
  rather than allowed to corrupt each other; trace output goes to a
  per-run folder.
- **CI gate, kept small:** the smoke tests plus sign-in, the page
  persistence round trip and the role check, on Chromium, with one retry.
  It is added as soon as the studio shell exists (work package 4) so
  later packages add to it. The full set stays a local command.

## 11. Host verification and private staging

### Verifying the host (work package 0)

(**Owner**, `D-072`.) The checklist, with the exact read-only commands and
where to look in the control panel, is in
[hosting-verification.md](../hosting-verification.md). It separates what
Hostinger's public documentation says from what has been observed on the
owner's account. The steward cannot reach the account; the owner runs the
checks and pastes back the output, which contains no secrets.

It **gates work package 6** (the photo pipeline) and the staging
deployment. Everything else proceeds meanwhile.

### Private staging (work package 14)

(**Owner**, `D-071`.) Cornelia tests from her own laptop, so a private
staging site is brought forward from Phase 6. It is meant to stay useful
in later phases.

**Nothing external is created, changed or deployed until the owner
approves the staging plan.** That plan is a separate short document,
written once the host is verified, covering:

| Requirement                    | Intended approach (**Steward**, subject to the host and the owner)                                                                                                            |
| ------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Address                        | `staging.corneliahull.com`, if available and approved                                                                                                                         |
| Isolation from production      | Its own database, its own storage directory, its own application key, the Doppler `stg` config                                                                                |
| HTTPS                          | The host's certificate for the subdomain                                                                                                                                      |
| Access boundary                | The whole site behind the web server's password protection, in front of the application, so no unauthenticated visitor sees anything. The studio's own sign-in sits behind it |
| Search engines                 | `noindex` header and a disallowing `robots.txt`, as a second measure only                                                                                                     |
| Assets                         | Compiled in CI, uploaded built                                                                                                                                                |
| Debug output                   | Off; errors logged, not shown                                                                                                                                                 |
| Sign-in, invitations, recovery | Working end to end, which needs real outbound mail to the two real people                                                                                                     |
| Safe email                     | Mail goes only to an allow-list of addresses; anything else is logged and dropped                                                                                             |
| Payments                       | No Stripe keys at all on staging in this phase                                                                                                                                |
| Deploy and rollback            | A manually triggered workflow that uploads a release into its own folder and switches to it; rollback switches back. Documented, and rehearsed once                           |
| Backup                         | Manual export of the database and `originals` after any session that adds real content (`D-077`)                                                                              |
| Cost                           | No new paid service. Anything that would cost money or become a permanent dependency goes to the owner first                                                                  |

Secrets are never requested or passed in conversation; they go straight
into Doppler or the host's control panel by the owner's hand.

## 12. Work packages

> **Amended 5 December 2026 (`D-123`).** Package 0 no longer comes before
> packages 6 to 9 and 15. They are built against the local containers,
> with every assumption about the host recorded in
> [hosting-verification.md](../hosting-verification.md) and kept
> configurable. Package 0 still gates package 14 and final acceptance of
> anything that depends on the host.

Each is bounded enough to delegate and review on its own. All land on one
branch, `phase-3-studio-and-catalog`, and end in one pull request.

| #   | Package                                                                                                                                                                                      | Depends on                     | Notes                                                 |
| --- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------ | ----------------------------------------------------- |
| 0   | **Verify the host.** The checklist in section 11, completed with observed values                                                                                                             | —                              | Needs the owner. No code. Gates 6 and 14              |
| 1   | **Data model.** Migrations, models, enums, factories, seeders, the `published` scope, rich text cast, default order, activity recorder                                                       | —                              |                                                       |
| 2   | **Access.** Roles and permissions, ownership protection, registration off, owner command, `/studio` route group, the route-by-role test                                                      | 1                              | Security-sensitive                                    |
| 3   | **Studio shell.** Layout, navigation, Home, shared form parts (field, save state, confirm, undo message)                                                                                     | 2                              |                                                       |
| 4   | **Isolated browser tests and the CI gate.** Section 10                                                                                                                                       | 3                              | Early, so later packages add to it                    |
| 5   | **Save mechanism.** The save queue, `lock_version`, recovery data and the four states, proven on a page's title and intro                                                                    | 3, 4                           | Before any large form uses it                         |
| 6   | **Photo pipeline.** Library investigation, disks, upload validation, checksums, queued sizes, publication boundary, remove, replace, restore, the three `photos:` commands, the photos field | 0, 1, 3                        | The preservation and privacy tests are the acceptance |
| 7   | **Artwork.** List with search, edit form, wizard, drafts, staged edits of published pieces, trash                                                                                            | 5, 6                           | The largest package; the heart of the phase           |
| 8   | **Prints.** The prints field inside Selling                                                                                                                                                  | 7                              | Small                                                 |
| 9   | **Pages.** List, edit with the rich text editor and pictures, system pages                                                                                                                   | 5, 6 (pictures)                | Carries the browser-to-database round-trip test       |
| 10  | **Site settings.** Settings store, screen, theme picker with previews, subjects; `Themes::active()` reads the setting                                                                        | 3                              |                                                       |
| 11  | **People.** Invitations, roles, disable, reset two-factor, fresh authentication                                                                                                              | 2, 3                           | Security-sensitive                                    |
| 12  | **Account security.** Required two-factor, passkeys, trusted devices, session invalidation; the separate security review                                                                     | 2, 3                           | Most careful review                                   |
| 13  | **Activity screen**                                                                                                                                                                          | 3, and the others' log entries | Small                                                 |
| 14  | **Private staging.** The staging plan for approval; then the deploy workflow, access boundary and a rehearsed rollback                                                                       | 0, and the owner's approval    | External; nothing happens without approval            |
| 15  | **Guide and usability exercise.** A short illustrated guide; the remote exercise in section 14; fixes from it                                                                                | all                            |                                                       |

Order: 0 (owner) and 1 start at once. Then 2, 3, 4, 5 in sequence. Then
9 (text), 10, 11 and 12 side by side, while 6 waits only on package 0. 7
follows 5 and 6; 8, 13 close the build; 14 can begin as soon as 0 is
answered; 15 is last.

The stronger model does 2, 5, 6, 7, 11 and 12; the others suit a lighter
one. The steward reviews each package independently and checks interface
work in the browser before accepting it.

### Checkpoints reported to the owner

1. Catalog assessment, hosting verification and the refined plan.
2. Data model, access control and studio foundation.
3. Photo pipeline, autosave and artwork editing.
4. Pages, settings, account management and the security review.
5. Private staging deployment and usability readiness.
6. Usability findings, corrections and final acceptance evidence.

These are reports, not approval gates. Work continues between them unless
a consequential decision, a blocker, a significant change of scope or an
external configuration need arises.

## 13. Test strategy and acceptance

| Layer                       | Covers                                                                                                                                                                                                                                                                                                                 |
| --------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| PHP feature tests (MariaDB) | Every route by role; ownership protection; draft and publish validation, including server-side length limits; soft delete and restore; the photo tables in section 6 with real sample images; the publication boundary; the save contract and `lock_version`; settings; invitations; trusted devices; activity entries |
| Static analysis             | Larastan level 7, TypeScript, as now                                                                                                                                                                                                                                                                                   |
| Browser tests               | The journeys below, on a laptop viewport, with the wizard and photo upload also on tablet and phone viewports                                                                                                                                                                                                          |
| Usability exercise          | Section 14                                                                                                                                                                                                                                                                                                             |

**Sample photographs** are synthetic images generated for the purpose,
never real artwork: portrait, landscape, square, a panorama wider than
4:1, a tall narrow piece, an irregular odd ratio, one stored sideways so
its orientation flag matters, one with an invalid orientation flag, one
in Adobe RGB and one in Display P3 with a recognisable colour patch, one
carrying GPS and camera metadata, one smaller than every bound, one at
about 60 megapixels, and one of each refused type. Each accepted image
must come out whole, the right way up, uncropped, undistorted, not
enlarged, in sRGB and without the metadata.

**Browser journeys:**

1. Sign in; a trusted device is not asked for a code the second time; a
   passkey signs in without one.
2. Add a piece through the wizard with photos; it appears in the list.
3. Leave the wizard halfway, come back, carry on. Reload mid-typing with
   the network cut and restore the recovery copy.
4. Edit a published piece, change text, add and remove a photo, then
   **discard**: the public state is unchanged. Do it again and **save**:
   it changes.
5. Open one piece in two tabs; the second save is refused with the
   conflict message and nothing is lost.
6. Remove a photo and restore it; replace a photo; trash a piece and
   restore it.
7. **Persistence round trip:** write a page with every kind of formatting
   and a picture, save, reload from the database, and confirm the editor
   and the rendered page show the same content; save again unchanged and
   confirm the stored text did not change. Submit over-long and hostile
   content directly to the server and confirm it is refused or cleaned.
8. An editor does not see, and cannot open, Site settings, People or
   Activity.
9. With a draft piece, a removed photo and a staged photo in place,
   request every address a public file could have; none is served.

### Acceptance criteria

1. Cornelia has had the opportunity to complete the exercise in section
   14 remotely, and material usability issues are addressed.
2. An editor cannot reach Site settings, People or Activity, by menu or
   by address. An administrator cannot become, create or control an
   owner by any route; the last owner cannot be removed.
3. Every row of the preservation table holds, proven by checksum tests;
   no studio route hard-deletes a listing, page or photograph.
4. The sample photographs appear whole, uncropped, undistorted and not
   enlarged at all three sizes, the right way up and in sRGB.
5. Public derivatives carry no location or camera metadata.
6. **No file of an unpublished, draft, staged or removed photograph, and
   no source file, can be fetched from any public address**, proven by
   tests that request them.
7. **Discarding an edit of a published piece leaves its public state
   unchanged**: fields, photographs, their order, prints and prices.
8. An interrupted wizard loses nothing; a failed save loses nothing; a
   conflicting save overwrites nothing silently.
9. Stored rich text is always sanitized; length limits hold on the
   server; the persistence round trip passes through browser, server and
   database.
10. Trusted devices pass their regression tests and the separate review.
11. Public registration is off; no credentials are seeded.
12. Changing the theme in Site settings restyles the public pages.
13. `make ci`, the browser tests and the CI browser gate pass. The
    browser tests can be run twice in a row with the same result and
    never touch development data.
14. No `Spin`, 3D, made-to-order or commerce code or interface exists.
15. The hosting table is filled in with values observed on the account.
16. Staging is private, isolated from production, and its deploy and
    rollback have each been carried out once.

## 14. Usability exercise for Cornelia

The point is to find where the studio confuses her, not to test her.

**Setting.** Her own laptop and browser, at home, on the private staging
site, with her own photographs of a real piece and the guide beside her.
The owner joins by call and watches her screen, says as little as
possible, and writes down every hesitation, wrong turn and question. If
she is stuck for about a minute, he helps and marks the task as helped.
Real photographs used here are covered by the backup step in section 11.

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
9. "Start changing a piece that's on the site, then change your mind."

**Passing.** Tasks 2, 4, 6 and 7 done without help; nothing lost at any
point; nothing she says she would be afraid to do alone. Every hesitation
is listed with a fix or a reason for leaving it. Fixes are made, and any
task that needed help is tried again, before the pull request.

The wording of the menu and status labels (`D-074`) is settled here.

## 15. Risks

| Risk                                                                          | Handling                                                                                 |
| ----------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------- |
| The host cannot generate large WebP files                                     | Package 0 before package 6; fallbacks listed in section 6                                |
| The host cannot protect a subdomain or send mail as staging needs             | Package 0 answers it before the staging plan is written                                  |
| The media library destroys or exposes a file on some path                     | Investigation first in package 6; our own code owns publication and deletion             |
| Autosave and the unsaved-changes guard interact badly with Inertia navigation | Package 5 proves the mechanism on a small form first                                     |
| Trusted devices or passkeys weaken sign-in                                    | Narrow design, read the installed code, hostile tests, separate review                   |
| The wizard and form drift apart                                               | One section definition; a test that both render the same field set                       |
| A draft or removed photograph leaks through a public address                  | One publisher, private disks by default, reconcile command, tests that request the files |
| Real photographs are lost on staging before backups exist                     | The archive stays the master; manual export after each session (`D-077`)                 |
| The phase grows                                                               | The Out list in section 2; anything new goes to the owner first                          |
| Browser tests in CI become flaky                                              | Small gate, one retry, built assets, own instance; widen only when stable                |
