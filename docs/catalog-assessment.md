# Catalog assessment

What the owner's existing artwork archive contains, and what that means for
the data model and the later import. Carried out on 5 December 2026 for
[Phase 3](plans/phase-3-studio-and-catalog.md).

**How it was done.** The archive lives on the owner's workstation, outside
this repository. It was read, never written: the ledger files were parsed
and image file headers were scanned in place. Nothing was copied into the
project, and nothing there was changed, renamed or moved (`D-061`).

**What is deliberately not here.** This repository is public. This document
holds counts and structure only: no titles, file names, paths, notes or
photographs. Read the archive itself for those.

Everything below was observed in the files unless it is marked as an
inference.

**Since 11 December 2026** the archive is the business of **Atelier
Catalog**, the owner's independent catalog tool (`D-276`). The
observations below stand. What they meant for an import on the website
(section 6) is replaced: the catalog reaches the website as a reviewed
export bundle (`D-277`), and the category mapping of section 2 becomes
Atelier's (`D-278`).

## 1. What the archive is

A folder of photographs organised by an earlier cataloguing effort, with a
set of CSV ledgers that are the authoritative record.

| Ledger              | Rows | Holds                                                            |
| ------------------- | ---- | ---------------------------------------------------------------- |
| Artwork catalog     | 152  | One row per identified piece. 142 active, 10 merged into another |
| Photo ledger        | 696  | One row per image file, with checksum, size, pixels and review   |
| Photo–artwork links | 737  | Which photograph shows which piece (many-to-many)                |
| Master-file links   | 21   | Layered editing files (PSD) to pieces                            |
| Review queue        | 27   | Questions about identity, titles and quality; 13 still open      |
| Source inventory    | 705  | Every original file with its original path and checksum          |

Conventions the import can rely on:

- **Permanent identifiers.** Every piece has an identifier of the form
  `ART-0001` and every photograph `IMG-0001`. The ledgers state that these
  never change and are never reused; merged pieces keep their row.
- **SHA-256 of every file**, verified by the earlier effort after each
  reorganisation.
- **Blank means unknown.** The cataloguers recorded no guesses for medium,
  dimensions or dates.
- UTF-8 with a byte-order mark; semicolon-separated tags; paths relative
  to the archive root.

## 2. Pieces

| Field in the ledger  | Filled            | Finding                                                                                                                                      |
| -------------------- | ----------------- | -------------------------------------------------------------------------------------------------------------------------------------------- |
| Identifier           | 152 of 152        | Stable; suitable as the import's source identifier                                                                                           |
| Title                | 152 of 152        | Unique; longest is 37 characters. **Only 3 are confirmed by the artist**; 143 are proposals by the cataloguer and 6 come from old file names |
| Category             | 152 of 152        | Ten values; see the mapping below                                                                                                            |
| Support              | 113 of 152        | Almost all "stone"; a handful of other supports, two marked unverified                                                                       |
| Medium               | 1 of 152          | One value, itself marked as the owner's belief                                                                                               |
| Subject tags         | 152 of 152        | Free descriptive words, roughly 200 distinct; not the site's four subjects                                                                   |
| Palette tags         | 65 of 152         | Descriptive; no place on the site                                                                                                            |
| Dimensions           | 0 of 152          | **Missing**                                                                                                                                  |
| Date of the artwork  | 0 of 152          | **Missing.** File dates exist but are not creation dates                                                                                     |
| Legacy SKU           | 0 of 152          | Unused                                                                                                                                       |
| Preferred photograph | 142 of 142 active | Every active piece names one                                                                                                                 |
| Notes                | 90 of 152         | Cataloguers' working notes, up to about 600 characters; private                                                                              |

Not recorded anywhere in the archive: **price, availability (for sale, sold,
not for sale), descriptions, alt text, and which pieces should be
featured.**

### Categories

The ten ledger categories fold into the site's three collections, and the
totals match the brief exactly. The mapping is the steward's inference;
since `D-278` it is Atelier's to make, as part of preparing an export.

| Collection             | Ledger categories                                          | Pieces |
| ---------------------- | ---------------------------------------------------------- | ------ |
| Stones                 | Scenic rock, animal rock, miniature painted stone          | 106    |
| Painted objects        | Scenic object, whimsical object                            | 10     |
| Paintings and drawings | Framed, landscape, wildlife, floral and figurative artwork | 26     |

The ledger's subject tags do not map mechanically to the four subjects
(Landscapes, Wildlife, Animals and Pets, Whimsy). A deer and a house cat
are both "animal rock". The import needs an explicit tag-to-subject table,
with unmapped tags reported rather than guessed.

## 3. Photographs

### How photographs relate to pieces

- **Many-to-many.** 17 photographs show more than one piece (group shots,
  up to six pieces in one). Three files are linked to no piece: two
  signature images and a reference photograph.
- **Several views per piece.** Among photographs suitable for display, 52
  pieces have one, 34 have two, and the rest have three to fifteen.
- **View names are free text.** About a hundred distinct labels: "front"
  dominates, then numbered angles, reverse, detail, further faces of
  multi-sided stones, scale shots, framed, group. A fixed list would not
  fit.
- **Versions of the same photograph.** The ledger classifies every file:

    | Classification             | Files | Meaning                                                 |
    | -------------------------- | ----- | ------------------------------------------------------- |
    | Needs refinement           | 364   | The best available, but wants editing or reshooting     |
    | Production ready           | 17    | Approved for the web (11 are owner-approved crops)      |
    | Camera originals           | 38    | Full-resolution sources                                 |
    | Archived: exact duplicates | 201   | Byte-identical copies                                   |
    | Archived: superseded, poor | 73    | Replaced or unusable shots, linked to their replacement |
    | Supporting assets          | 3     | Signatures and a reference photograph                   |

    Only **14 of 142 pieces** have a production-ready photograph. For 122
    pieces the preferred photograph still needs refinement. Re-photographing
    and replacing photographs will be routine, not exceptional.

### Files

| Property           | Observed                                                                                                                                           |
| ------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| Formats            | JPEG 692, PNG 4. No HEIC, no WebP, no RAW. 19 PSD editing files, up to about 490 MB each                                                           |
| Largest image      | 4928 pixels on the long edge, 16.1 megapixels, 12.5 MB                                                                                             |
| Display candidates | Long edge from 121 to 4928 pixels, median about 2300. **187 of 364 are under 2400 pixels and 30 are under 1200**                                   |
| Shapes             | Width ÷ height from 0.48 to 4.26: portrait 38, square 30, landscape 265, wider than 2:1 31, taller than 1:2 2                                      |
| Orientation flag   | Present on 445 files; all but two say "normal". One is rotated (value 6) and one holds an invalid value (0)                                        |
| Colour profile     | Of 416 JPEG display candidates and camera originals scanned: 350 carry **no** profile, 29 carry sRGB, 37 carry a profile the scan did not identify |
| Capture date       | Not readable from any file                                                                                                                         |
| Location data      | A header scan found no GPS block in any file. This is a heuristic, not proof                                                                       |

## 4. What this means for the data model

| Finding                                                 | Consequence                                                                                                                                              |
| ------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Permanent identifiers exist                             | `artworks.source_ref` and a source reference on each photograph, both unique when present, so an import can be repeated safely                           |
| Titles are mostly unconfirmed proposals                 | Imported pieces arrive as **drafts**. Cornelia confirms or changes each title before publishing; the slug is fixed at first publication, not at creation |
| Year, medium, support, dimensions largely unknown       | All stay optional, and the public page shows only what is known, as already planned                                                                      |
| Price and availability unknown                          | Price optional; availability defaults to "not for sale". Neither can be imported                                                                         |
| No description or alt text                              | Written in the studio. Publishing still requires alt text on each photograph                                                                             |
| Ten categories, three collections                       | The three fixed collections are enough (`D-070`); the finer distinction survives as medium and support (`D-068`)                                         |
| Free-text subject tags                                  | Subjects stay a small managed list; the import maps tags explicitly                                                                                      |
| View names are free text                                | A photograph's label is free text with suggestions, not a fixed list                                                                                     |
| A photograph can show several pieces                    | The site stores one copy per piece it appears on. Duplicate detection is therefore **per piece**, not across the whole library                           |
| Half the photographs are smaller than 2400 pixels       | Sizes are never enlarged; a derivative is recorded with its true pixel size, and the full size is simply the original's size when that is smaller        |
| Most files carry no colour profile                      | Untagged images are treated as sRGB; tagged ones are converted to sRGB for the web                                                                       |
| Largest source is 16 megapixels, 12.5 MB                | Comfortable inside a 25 MB limit today. A professional camera will produce 45 to 60 megapixel files; the limit is on decoded pixels as well as bytes     |
| No HEIC anywhere                                        | JPEG, PNG and WebP are sufficient now. HEIC waits for evidence from her devices                                                                          |
| Cataloguers' notes are useful but private               | An optional private note on each piece, never shown publicly                                                                                             |
| Most photographs will be replaced by better ones        | Replacement must be easy and recoverable, and must keep the label, alt text and position of the photograph it replaces                                   |
| The archive already separates masters from web versions | Matches the three-tier photography model: the archive stays the master archive; the site holds only website sources                                      |

## 5. What can and cannot be imported

| Reliable                                                       | Needs an explicit decision or mapping                        | Genuinely missing         |
| -------------------------------------------------------------- | ------------------------------------------------------------ | ------------------------- |
| Identifier → source reference                                  | Category → collection (table above)                          | Dimensions                |
| Title, as a draft title marked unconfirmed in the private note | Subject tags → subjects                                      | Year                      |
| Support, where recorded and not marked unverified              | Which photographs to bring for each piece, and in what order | Medium (one exception)    |
| Preferred photograph → cover                                   | Group photographs: attach to each piece, or leave out        | Price and availability    |
| View name → photograph label                                   | Pieces whose best photograph is too small to show well       | Descriptions and alt text |
| Checksum → duplicate detection and verification                | Supports marked unverified                                   | Featured pieces           |
| Notes → private note                                           | The 13 open review questions                                 |                           |

## 6. How the catalog reaches the website

Replaced on 11 December 2026 (`D-276` to `D-279`). The earlier plan, an
import built into the website for Phase 6, is deferred; the steward's
inferences that served it are no longer the website's to confirm.

**Atelier Catalog** organises the archive, prepares exports, maps them
for each destination, synchronises and reviews what is to be published.
Its first operational goal is a **reviewed export bundle**: artwork
metadata and photographs, for development, staging and production, each
on its own. The website applies a bundle only through a bounded receiving
and application mechanism of its own, which the first bundle needs and
which does not exist yet.

**The website keeps its authority** over what it accepts, whatever a
bundle holds:

- **Validation:** every field, as the Studio validates it, and every
  collection and subject a bundle names must exist.
- **Photograph processing:** sizes, orientation, colour and the untouched
  source copy are the website's, as for an upload (section 4).
- **Stable identifiers:** pieces and photographs are matched on their
  source reference (`D-084`), unique and never reassigned.
- **Publication requirements:** what a piece needs to go on the site
  (alternative text on each photograph, among others) applies to anything
  a bundle brings.
- **Slug integrity:** a slug is fixed when a piece is first published and
  is not changed by a later bundle.
- **Edits made in the Studio are protected:** a later bundle does not
  overwrite them.

**Kept apart from releases.** Applying a bundle to a target is a catalog
operation of its own, reviewed on its own. Routine deployment never
resets, reseeds or re-imports an existing target's catalog (`D-270`).

**In order, and not designed yet:** first the bounded receiving and
application mechanism on the website, without which no bundle can be
applied; then an authenticated synchronisation API. The design of both
waits for the forthcoming Atelier integration proposal; nothing is
designed or built for either now. A general-purpose archive importer on
the website is deferred.

**What exists today** is `demo:catalog` (`D-139`): a local demonstration
that reads the archive read-only into a development database. It is not
the route to staging or production. The alternative text it wrote before
11 December carries the view's name in brackets; that text is revised
through Atelier's content preparation, and descriptions written on
purpose are kept (`D-279`).
