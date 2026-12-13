# "Turn it over" buttons, and the artwork editor's helper text

Status: **built** on 12 December 2026 (`D-297`, `D-298`). The owner
answered three of the questions and asked for the plan to be built as
discussed, with three additions;
[section 12](#12-decided-and-as-built) says what was decided and how the
build differs from the text below. Sections 1 to 11 are the plan as he
read it, written by the steward the same day, and still say "Back" where
the build says "Reverse".

Part A assesses the owner's proposed buttons for choosing the front and
back of a piece. Part B proposes tidier helper text for the artwork editor.
They can be built together or apart.

## Part A: choosing the front and back of a piece

### 1. Where things stand

- The home page's "Turn it over" section shows one piece from both sides.
- It finds that piece by a photo's private label: a published piece with
  a photo labelled exactly "Reverse" (`D-131`, provisional). The front is
  the photo labelled "Front", or else the first other photo.
- Nothing in the studio says the label does this. Its hint says "Visitors
  never see it."
- The Atelier import does not send labels, so none of the 130 pieces on the
  development site qualifies and the section is missing. Checked on the
  development database on 12 December: 255 photos, every label empty.

### 2. Assessment of the proposal

The proposal: beside "Use as thumbnail" under each photo, a "Turn it over"
button that marks the photo as the front or the back.

**It is a good fit, and a modest change.** The verdict in short:

| Point          | Assessment                                                                                           |
| -------------- | ---------------------------------------------------------------------------------------------------- |
| Fit            | Good. It mirrors the thumbnail button, and puts the choice where the photos are                      |
| Data           | One added column on `photographs`. No new table, no new dependency, no image processing              |
| Public site    | Its page data does not change shape. Only the rule that finds the two photos changes                 |
| Private labels | Improved. A label goes back to being only a private name, as `D-241` intended                        |
| Size           | Medium: one migration, about ten PHP files, four TypeScript files, tests, the guide and its pictures |
| Risk           | Low. The main care is in the button states, the screen reader names and the rules in section 5       |

**What the proposal leaves open.** Four things need an answer before
building. Each has a recommended default in section 3.

1. **Which piece the home page shows.** The buttons mark a pair on a
   piece, but the home page shows one piece. About two photos per piece
   are on the development site, so many pieces will have pairs. Under
   today's rule one piece wins (a featured piece first, then the order of
   the artwork list) and a pair on any other piece changes nothing a
   visitor sees. The owner raised this on 12 December and named two ways
   out: a picker like the Featured section's, or a random piece at each
   visit. Both are assessed in [section 3a](#3a-several-pieces-with-pairs).
2. **How to clear a side.** The proposal flips a lone button between Front
   and Back and has no way back to nothing.
3. **The same word for a state and an offer.** "Back" on an unpressed
   button means "make this the back"; "Back" on a pressed one means "this
   is the back". Colour alone would tell them apart.
4. **"Back" or "Reverse".** The home page calls the second side "Reverse"
   (`D-252`). The proposal says "Back".

**Smaller observations.**

- Pressing an active button means two things: with one side chosen it
  flips the side, with both chosen it clears that side. This follows from
  the proposal and is workable; the panel in section 4 says in words what
  is chosen, so the state is never read from the buttons alone.
- Flipping by pressing again is a hidden gesture. The panel's text names it.
- When both sides are chosen, the buttons under the other photos
  disappear. The panel says why ("Front: photo 1. Back: photo 3").

### 3. Questions for the owner

| #   | Question                                                                      | Steward's default                                                                                                                     |
| --- | ----------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| Q1  | With pairs on several pieces: a picker, or a random piece?                    | A random piece at each view of the home page, from every piece with both sides chosen. See section 3a                                 |
| Q2  | Must both sides be chosen for the section to appear?                          | Yes. Today a lone "Reverse" is enough and the front is guessed; with buttons, a guess is no longer needed                             |
| Q3  | Unpressed buttons: "Back" and "Front", or "Use as back" and "Use as front"?   | "Use as back" and "Use as front", matching "Use as thumbnail" beside them. Pressed buttons say "Front" and "Back" with a tick         |
| Q4  | A third press on a lone side clears it?                                       | Yes: Front, then Back, then nothing. The panel also has "Clear front and back"                                                        |
| Q5  | "Back" or "Reverse"?                                                          | "Back" in the studio, as asked. The home page keeps "Reverse" until the owner says otherwise; one word in both places would be better |
| Q6  | A photo left out of the piece's photos ("thumbnail only") is chosen as a side | The pair is not shown, and the studio says so. This keeps `D-224`, which is already on the owner's list to confirm                    |
| Q7  | Keep the "Label, for you only" field once the buttons exist?                  | Keep it, with a shorter hint (Part B). Removing it would leave two text fields per photo instead of three                             |

### 3a. Several pieces with pairs

The owner's two options, compared.

|                     | A random piece                                                             | A picker, like Featured                                                                               |
| ------------------- | -------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------- |
| What a visitor sees | The section as it is now, with a different piece from one view to the next | The section with a row of small pictures added; choosing one changes the piece                        |
| Which pieces        | Every piece on the site with both sides chosen                             | A limited number, as Featured shows six; the studio then needs a rule or a tick box for which         |
| The owner's control | A piece is in by having both sides chosen, out by clearing one             | Full: which pieces, and their order                                                                   |
| New design          | None. The accepted design (`D-275`) is untouched                           | A new part of the home page to design and review, in three themes and at every width                  |
| On a phone          | Unchanged                                                                  | Two rows of controls in one panel: the piece, and Front or Reverse                                    |
| Work                | Small: one line of the rule that finds the piece                           | Medium to large: a new component, its motion, keyboard use, tests, and more photos sent with the page |

**Recommended: a random piece.** The reasons:

- Every pair the owner marks is used, with no second thing to manage.
- The home page already has one picker, Featured, directly above. A
  second one in the next section repeats it, and on a phone it sits on
  top of the Front and Reverse buttons.
- It needs no new design, so the accepted look of the home page stands.
- A picker can be added later on the same data if the random piece
  proves too little.

How the random piece would work:

- It is chosen on the server at each view of the home page. A visitor who
  comes back, or reloads, may see another piece. Keeping one piece for a
  whole visit would mean remembering it per visitor, which the public
  pages avoid; not proposed.
- With one paired piece, that piece is always shown. With none, the
  section is left out, as now.
- "Featured first" no longer applies to this section. Featuring a piece
  affects only the Featured section.
- The picture used for link previews is unaffected: it comes from the
  Featured pieces.
- The studio panel says how many pieces the home page chooses from, and
  whether this piece is one of them.

Verified by reading the code, not by building: the home page is put
together at each request and nothing caches the whole page, so a
different piece at each view needs no other change.

### 4. Design

#### The buttons

One button per photo, in the same row as "Use as thumbnail", on the edit
form and in the "Add a piece" steps. Not on made-to-order series, which
the home page section does not use.

| Sides chosen   | Photo holding a side            | Every other photo |
| -------------- | ------------------------------- | ----------------- |
| None           | —                               | "Turn it over"    |
| Front only     | "Front", pressed                | "Use as back"     |
| Back only      | "Back", pressed                 | "Use as front"    |
| Front and back | "Front" pressed, "Back" pressed | No button         |

| Press                                 | Result                                                |
| ------------------------------------- | ----------------------------------------------------- |
| "Turn it over"                        | That photo is the front                               |
| "Use as back" or "Use as front"       | That photo takes the missing side                     |
| The pressed button, one side chosen   | Front becomes Back; Back becomes nothing (Q4)         |
| The pressed button, both sides chosen | That side is cleared; the other photos offer it again |

This is the owner's proposal with the defaults of Q3 and Q4 applied.

#### The panel

A short "Turn it over" panel after the Thumbnail panel, built the same way:

- One sentence on what it is: the home page can show a piece from both
  sides.
- What is chosen, in words: "Front: photo 1. Back: photo 3." With one side
  chosen it says what to do next, and that pressing the button again
  changes the side.
- Whether this piece is one of those the home page chooses from, and how
  many there are, as last saved (Q1). A piece not on the site is told it
  joins them once it is.
- "Clear front and back", with "Put it back" offered afterwards, as
  "Remove thumbnail" does.

#### Accessibility

- Each button is a toggle (`aria-pressed`) and is named with its photo, as
  the other photo buttons are: "Use as back: photo 2".
- Pressed is shown by a tick and the theme's accent, not by colour alone.
- The pressed button never disappears, so the focus is never lost.
- The panel's line of what is chosen is a status region, so a change is
  read out.
- Every button keeps the studio's touch size.

#### Saving

- The side is part of each photo in the piece's `photos` list, beside its
  label, caption and description: `face`, one of `front`, `reverse` or
  nothing.
- It saves as those do: a draft saves itself; a piece on the site keeps
  the change until "Save changes", and "Discard changes" puts it back.
- Reordering photos does not change sides.
- Replacing a photo passes its side to the new photo, as its label,
  caption and description pass now.
- Removing a photo clears its side. Restoring it before saving gives the
  side back if no other photo has taken it.

#### Data and server

- **Migration, additive:** `photographs.face`, nullable. One data step so
  that nothing disappears from a home page that shows a piece today: a
  piece with a photo labelled "Reverse" gets that photo as the reverse and
  its front as today's rule finds it. Labels are left as they are.
- **Rules** (`ArtworkForm`): a side is `front` or `reverse`; no side twice
  in one piece.
- **Applying** (`SavesListedPhotos`): only a listed photo may hold a side;
  the side is cleared from any other photo of the piece. A page that does
  not send the field changes nothing, as with captions, so the series
  editor is unaffected.
- **Public** (`PublicCatalog::turnItOver()`, `PublicPresenter::faces()`):
  read `face`, not labels, and take one qualifying piece at random (Q1).
  The section's page data keeps its shape.
- **Studio options:** how many pieces the home page chooses from, for the
  panel, as the featured count is given today.
- **Seeds and samples:** the sample pieces, the archive demo, the photo
  factory and the guide's screenshot pieces set `face` where they now rely
  on the "Reverse" label.

### 5. What does not change

- No photograph is altered, cropped or removed.
- The home page's layout, the two squares (`D-274`) and the names of the
  two faces.
- Labels stay private (`D-241`). After this they also stop having any
  effect on the site.
- The Atelier import never sets or changes a side, as it never changes a
  label. Pairs are chosen in the studio. Sending sides from Atelier Catalog
  would be a change to the package format, agreed with that project
  separately.

### 6. Tests and documents

- **PHP:** saving and validating sides; one per side; clearing on removal;
  passing on replacement; a series save untouched; the home page needing
  both sides, and showing only pieces that have them, over many views;
  a left-out photo (Q6); the data step of the migration.
- **Browser:** every row of the two tables in section 4, by mouse and by
  keyboard; the buttons' names; the accessibility scan of the editor; the
  home page tests with their fixtures moved to `face`.
- **Documents:** the guide's photo section and its pictures
  (`make guide-screenshots`), `usability-exercise.md`, `components.md`,
  `atelier-catalog-sync.md`, `phase-4-public-site.md` where it says "a
  featured piece that has a reverse", a new row in `decisions.md`
  replacing the "Turn it over" clause of `D-131`, and
  `project-status.md`.
- **Checks:** `make ci`, `make e2e`, and the editor looked at in the
  headless browser in each theme.

### 7. Order of work

1. Migration, model, form rules and applying, with their tests.
2. The public rule and its tests; seeds and samples.
3. The buttons, the panel and the editor state.
4. Browser and accessibility tests.
5. The guide, its pictures and the project documents.

## Part B: helper text in the artwork editor

### 8. What was reviewed

Every hint, description and note on the edit form, the "Add a piece"
steps and the thumbnail dialog. Not reviewed: error messages, the artwork
list, the series editor, and the public site.

The text is in good shape: plain, in one voice, with examples. Most of it
should stay. The proposals below shorten what repeats, fix one hint that
misleads, and settle four inconsistencies.

### 9. Proposed changes

**Shorter, same meaning.**

| Where                         | Now                                                                                                                                                                                                                                                                                                                                                              | Proposed                                                                                                                                                                                                         |
| ----------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Title                         | As visitors will see it. You can change it until the piece goes on the site, and afterwards too.                                                                                                                                                                                                                                                                 | As visitors will see it. You can change it at any time.                                                                                                                                                          |
| Featured                      | Shows this piece in the Featured part of the home page, where visitors choose among your featured pieces. It appears there only while the piece is on the site: featuring a piece does not put it on the site. Featured pieces are shown in the order of your artwork list, the first 6 of them. While none is featured, the home page shows your newest pieces. | Shows this piece in the Featured part of the home page once it is on the site. The home page shows the first 6 featured pieces, in the order of your artwork list, or your newest pieces while none is featured. |
| "What it is" heading          | Its name, which collection it belongs to, its subjects, and whether it is featured on the home page.                                                                                                                                                                                                                                                             | Its title, collection and subjects, and whether the home page features it.                                                                                                                                       |
| "Photos" heading              | The first photo is the one shown first on the site. You can add more later.                                                                                                                                                                                                                                                                                      | The first photo is the cover, the one visitors see first. You can add more at any time.                                                                                                                          |
| "Details" heading, and Review | Anything left empty is simply not shown.                                                                                                                                                                                                                                                                                                                         | Anything left empty is not shown.                                                                                                                                                                                |
| Prints, with prints listed    | Prints of this piece that you offer, in the order they are listed. Leave "How many" empty when there is no limit.                                                                                                                                                                                                                                                | The prints you offer, in the order visitors see them. Leave "How many" empty for no limit.                                                                                                                       |
| Thumbnail, "leave out" hint   | The thumbnail still uses it, and the piece stays on the site. Visitors just do not see this photo among the piece's other photos.                                                                                                                                                                                                                                | Visitors see this photo as the thumbnail only, not on the piece's page.                                                                                                                                          |
| Thumbnail pill                | The thumbnail is cut from this photo                                                                                                                                                                                                                                                                                                                             | Thumbnail cut from this photo                                                                                                                                                                                    |

The number 6 above stands for the site's limit, which the text reads from
the settings as it does now.

**Clearer.**

| Where                 | Now                                                                                                                     | Proposed                                                                                                                                      | Why                                                                                                             |
| --------------------- | ----------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| Photo label           | A working name to tell your photos apart, such as Front, Reverse or Detail. Visitors never see it.                      | A private name to tell your photos apart, such as Detail or Signature. Visitors never see it.                                                 | "Reverse" changes the home page today. With Part A built it no longer does, and the examples stop suggesting it |
| Photo caption         | Visitors see these words beside the photo. Leave it empty for no caption.                                               | A few words visitors see under the photo on the piece's page. Leave it empty for none.                                                        | Says where it appears; the caption sits under the large picture (`D-252`)                                       |
| Photo description     | For people who cannot see it; their computer reads it aloud. For example: "…" Needed before the piece goes on the site. | One sentence for visitors who cannot see the photo; their computer reads it aloud. Needed before the piece goes on the site. For example: "…" | Says how much to write. The example moves last and shows under the first photo only                             |
| Price of the original | Label "Price"; hint "In dollars, without the $ sign."                                                                   | Label "Price in dollars"; hint "A number, such as 85."                                                                                        | The print rows already say it this way                                                                          |

If Part A is not built, the label hint must instead say what "Reverse"
does: "A photo named Reverse is the back of the piece in the home page's
Turn it over."

**Repetition under each photo.** The three hints repeat under every photo,
so a piece with five photos shows fifteen. Proposed: the short hints stay
under every photo, and the example sentence shows under the first photo
only.

**Inconsistencies to settle.**

| Now                                                                                        | Proposed                                            |
| ------------------------------------------------------------------------------------------ | --------------------------------------------------- |
| "homepage" twice (the Featured tick box), "home page" seven times                          | "home page" everywhere: "Featured on the home page" |
| "your site" four times, "the site" sixty-seven times                                       | "the site" everywhere in the editor                 |
| Draft: "Your changes save themselves as you work." Hidden: "Your changes save themselves." | "as you work" in both                               |
| "More details" opens one field, "Private note"                                             | Name the button "Private note"                      |

**Two label changes, for the owner to weigh.** These are labels, not
hints, and the first uses words from the owner's brief:

- "Leave this photo out of the piece's photos" could be "Use this photo
  for the thumbnail only", matching its "Thumbnail only" pill.
- "A sentence about it" could stay; it is the one field whose label is a
  phrase where the others are a word or two. No change proposed.

### 10. Left as they are

The drop zone, the year, size, "Made with" and "Painted on" examples, the
collection and subjects hints, the description hint, the private note, the
"Is the original for sale?" hints, the sold note, the print fields, the
thumbnail panel and dialog, "Removed photos", the earlier-photos notice,
the taking-off, hiding and trash texts and their confirmations. Each was
read and found short and clear enough that a change would be a matter of
taste.

### 11. Work for Part B

Text only, in six files under `resources/js`. The browser tests and the
guide quote some of these sentences, so those are updated with them, and
the guide's pictures retaken. No server change, apart from the two
"your site" sentences the server writes.

## 12. Decided and as built

**The owner's answers, 12 December 2026** (`D-297`):

| Question           | Answer                                                                                           |
| ------------------ | ------------------------------------------------------------------------------------------------ |
| Q1, several pieces | "We can go with a random piece for now."                                                         |
| Q5, the word       | "Use Reverse." In the studio as on the home page                                                 |
| Q2, both sides     | Yes, and more: both must be chosen for the choice to be kept. One without the other is not saved |

He asked for three things besides: "Featured on the home page" moved up
under the title; a flag on a piece that is featured and one on a piece
saved for "Turn it over"; and the same on the Artwork list.

The other questions keep the plan's defaults (`D-298`): Q3 "Use as front"
and "Use as reverse", Q4 a third press clears, Q6 a left-out photo is no
side, Q7 the label field stays.

**How the build differs from sections 4 to 11.**

- **One side is never saved.** The list of photos holds a front and a
  reverse or neither. A single side chosen is kept in the editor's own
  state, shown on the buttons and in the box, and never sent: a draft's
  own saving cannot store it or undo it. The server keeps the same rule
  for any page: unless exactly one listed photo is the front and another
  the reverse, the piece keeps none (`SavesListedPhotos::applyFaces()`).
- **Clearing one of two sides** therefore takes the pair off the piece at
  once (at the next save, for a piece on the site) and leaves the other
  as the one side chosen. So does removing a side's photo. Restoring a
  removed photo does not bring its side back.
- **The box** says how many pieces the home page chooses from and whether
  this piece is one, from what was last saved (`turn_it_over` in the
  record's answer); it does not name another piece, since no one piece is
  shown.
- **A left-out photo** is kept out in the query itself
  (`PublicCatalog::turnItOverPieces()`), so a piece the page could not
  show is never the one taken at random.
- **Flags** are a shared studio part, `PieceFlag`, on `/studio/reference`
  with the others. They show what is saved. In the list the words
  "Featured on homepage" under the title gave way to the flag.
- **Sample and demonstration pieces** get their sides from their labels
  as they are made (`App\Demo\FacesFromLabels`), as the migration does
  once for pieces that exist.
- **Part B** is built as listed in section 9, except the label "Leave
  this photo out of the piece's photos", which was offered for the owner
  to weigh and is unchanged. The three sentences "View on site" writes
  ("Not on the site yet." and the like) changed for pages and series too,
  since they share them.
