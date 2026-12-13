# Authored thumbnails: technical design

Work package 4 of the December 2026 design refinement pass. The owner asked
for a concise design before implementation. Status: **design, not yet
built**. The steward's defaults for the four open questions are in
[section 8](#8-open-questions-and-the-defaults-taken); the owner may
overrule any of them.

## 1. What changes, and what does not

Until now nothing on the site cropped a photograph. The owner has asked for
authored, cropped thumbnails in lists (gallery tiles, home page sections),
and for a tile's other photographs to be cover-fitted to the tile's frame.

- Lists may show an authored crop.
- The artwork page's viewer, the zoom and the share image always show whole
  photographs at their own proportions.
- Source photographs are never altered, duplicated or destroyed.

## 2. Data

New table `artwork_thumbnails`, at most one row per piece. A table of its
own, because it carries render state and a public token like `photographs`.

| Column                                                           | Notes                                                                                         |
| ---------------------------------------------------------------- | --------------------------------------------------------------------------------------------- |
| `artwork_id`                                                     | Unique                                                                                        |
| `photograph_id`                                                  | The source; a photograph of the same piece                                                    |
| `crop_x`, `crop_y`, `crop_width`, `crop_height`                  | Fractions (0 to 1) of the oriented source, origin top left                                    |
| `preset`                                                         | `square`, `landscape` (4:3), `portrait` (3:4), `original`, `free`. A hint for the editor only |
| `mask`                                                           | JSON or null. `{"type":"ellipse"}` now; `{"type":"path",…}` or a named shape later            |
| `hides_source`                                                   | Leave the source out of the piece's ordinary photographs                                      |
| `rendered`                                                       | What is on disk: source, crop, sizes and a key that changes when any of them does             |
| `render_state`, `render_error`, `render_attempts`, `rendered_at` | As on `photographs`                                                                           |
| `public_token`                                                   | The folder of the public copies                                                               |

The migration only adds the table. Every existing piece has no row and
shows exactly as before.

The definition is one more field of the piece's own save
(`App\Saving\ArtworkForm`): `thumbnail: null | {photo_id, crop, preset,
mask, hides_source}`. So it follows the existing rules without a new
endpoint: a draft saves itself; a piece on the site changes only at Save
(`D-082`); the lock version and the save queue apply.

## 3. Files

- **Made:** an unmasked, cropped WebP at 320, 640 and 960 pixels wide, cut
  from the source photograph, never enlarged. Same orientation, colour and
  metadata steps as photograph sizes.
- **How:** `PhotoConverter::convertCrop()`, a `ThumbnailSizes` beside
  `PhotoSizes`, a `GenerateThumbnail` job shaped like `GeneratePhotoSizes`.
  `DerivativeStore` keeps them under `thumbnails/{artwork}/`.
- **Published by `PhotoPublisher` only**, when the piece is on the site and
  the source photograph is itself public. A draft, a hidden or trashed
  piece, or a removed source has no public copy.
- **Three existing sweepers must learn about thumbnails**, or they delete
  them: `PhotoPublisher::publish()` and `reconcile()`, and
  `CleanPhotoTemp`. Tests for these are written first.
- **Addresses are versioned.** Each new render gets a new public token, so
  a thumbnail's address never shows an old crop from a cache.
- **Masks are applied when shown (CSS `clip-path`), never baked in.** One
  unmasked file serves the piece's own mask, a different mask chosen by a
  page, and no mask. A mask-only change makes no new file.

| Event                                | Behaviour                                                                                                   |
| ------------------------------------ | ----------------------------------------------------------------------------------------------------------- |
| Crop or source changed               | The last rendered thumbnail keeps showing until the new one is ready; with none, the cover                  |
| Render fails                         | The same; the studio shows the reason and "Try again"                                                       |
| Source photograph removed            | The definition is kept but dormant; the site shows the cover. Restoring the photograph brings it back       |
| Source photograph replaced           | The editor moves the thumbnail to the new photograph, refits the crop and asks her to check it, before Save |
| Photographs reordered                | Nothing                                                                                                     |
| Piece unpublished, trashed, restored | Public copies withdrawn or published with the piece's photographs                                           |
| `photos:regenerate`                  | Also makes thumbnails again                                                                                 |

## 4. Which photographs are shown where

P is the piece's public photographs in her order; K is the thumbnail's
source; T is the authored thumbnail. The thumbnail is _active_ when it has
been rendered and K is public.

| Case                                               | Gallery tile        | Tile's shape | Artwork page          | Share image          |
| -------------------------------------------------- | ------------------- | ------------ | --------------------- | -------------------- |
| No thumbnail                                       | P in order          | P's first    | P                     | P's first            |
| Thumbnail, source not hidden                       | T, then P without K | T's          | P, unchanged          | P's first            |
| Thumbnail, source hidden                           | T, then P without K | T's          | P without K           | First of P without K |
| Thumbnail, source hidden, K is the only photograph | T                   | T's          | K (hiding is ignored) | K                    |
| Thumbnail not rendered yet, source hidden          | P without K         | Its first    | P without K           | First of P without K |
| Source removed or not ready                        | P                   | P's first    | P                     | P's first            |

- A tile never shows K as well as T.
- Hiding the source never hides the piece: a piece whose only photograph is
  hidden still shows it on its page, and the studio says so.
- Hiding takes effect at Save whether or not the render has finished, so a
  hidden photograph does not appear while a render is waiting.

## 5. One resolver, one component

**Server.** `App\Site\PieceMedia::of($piece)` answers `viewer()` (artwork
page, share image), `thumbnail()` (only when active), `tile()` (the tile's
other photographs) and `cover()`. `PublicPresenter` uses it for every
list and page. A card carries `thumbnail` (authored, or the cover as
before, with its true pixel size and optional `mask`) and `photos` (the
others, for cycling). The in-tile cycling of work package 3 uses these same
two fields.

**Page.** `<ArtworkThumbnail thumbnail aspect? fit? position? mask? sizes?>`.

Mask precedence, in one function:

1. `mask` given by the page (a mask, or `false` for none).
2. The piece's own mask.
3. None.

Consumers: gallery and featured tiles (no `aspect` given, so tiles without
an authored thumbnail keep today's shapes), "Find your way in", "Turn it
over".

## 6. The editor

In the studio's artwork editor, beside the photographs: "Use as thumbnail"
on a photograph, "Edit thumbnail", "Remove thumbnail", and "Leave this
photo out of the piece's photos".

- A dialog with a design pane (the whole photograph, a crop box with four
  corner and four edge handles) and a preview pane.
- One crop definition, in fractions of the photograph. Both panes draw from
  it and change it, so they cannot disagree, and it is right at any size of
  the dialog.
- Presets: square, horizontal (4:3), vertical (3:4), the photograph's own
  proportions, and free. In free mode edges resize one direction and Shift
  keeps the proportions.
- Dragging the photograph in the preview moves the crop in the design pane.
- Mask: none or ellipse, previewed in both panes.
- Without a pointer: the crop box and handles take arrow keys (1%, 10% with
  Shift, 0.1% with Alt), and four number fields give exact pixels.
- Reset returns to what the dialog opened with; Cancel discards; "Use this
  thumbnail" writes it into the piece's form, which saves by its usual
  rules.

## 7. Crop library

No crop library is installed. Assessed from memory, not against the
registry:

| Option                   | Assessment                                                                                         |
| ------------------------ | -------------------------------------------------------------------------------------------------- |
| `react-image-crop`       | Closest. Lacks Shift-lock and preview linking; ships its own stylesheet with colour literals       |
| `react-easy-crop`        | Fixed frame with pan and zoom; no movable boundary                                                 |
| `react-advanced-cropper` | Capable but larger and slowly maintained                                                           |
| `cropperjs` 2            | Web components; awkward as controlled state                                                        |
| Written here             | A pure geometry module and two panes on pointer events; exact control of everything section 6 asks |

**Chosen: written here, no dependency.** What a library would not provide
is most of the work. If pointer handling proves troublesome,
`react-image-crop` can replace the design pane alone.

## 8. Open questions and the defaults taken

| Question                                                                                | Default taken (steward)                         |
| --------------------------------------------------------------------------------------- | ----------------------------------------------- |
| A hidden source's whole-image files: withdrawn, or left at an address nothing links to? | Left. Hiding is about the sequence, not secrecy |
| "Turn it over": the authored crop, or whole photographs?                                | Whole photographs, as now                       |
| Preset proportions                                                                      | 4:3 and 3:4                                     |
| Thumbnails for made-to-order series                                                     | Not now; pieces only                            |

## 9. Order of work

1. Table, model, crop and mask values, `PieceMedia` with the table of
   section 4 as tests. Everything still falls back.
2. Rendering, storage, publishing, the sweepers, the commands.
3. The form field and its lifecycle rules.
4. `<ArtworkThumbnail>` and its consumers.
5. The studio field and the editor.
6. Browser and accessibility tests; the guide.

## 10. As built

Built as designed, with these differences and details.

- **"Not made, not hidden" row.** `PieceMedia` shows the whole sequence
  until the first render exists: a definition whose files have not been
  made changes nothing for visitors.
- **Earlier render kept only while it may be shown.** After the
  definition changes, the earlier files stay in use until the new ones
  are made, but only while the photograph they were cut from is still
  public. A thumbnail's public rule asks that both the photograph it was
  rendered from and the one it names now are public (D-076).
- **A new address at every render.** The thumbnail's public token is
  renewed whenever its files are made again, and the earlier public
  folder removed, so no cache serves an old crop.
- **Replacement moves the thumbnail in the browser.** When the source is
  replaced, the editor form moves the definition to the new photograph
  and refits the crop to the preset; the studio asks the artist to check
  it. The server does not do this itself: a save that removes the source
  and leaves the definition alone leaves the thumbnail dormant.
- **The studio preview is drawn with CSS** from the photograph's private
  studio size, placed behind a frame of the crop's shape. There is no
  private address for thumbnail files; the status line says when the
  files are made.
- **Two studio routes**, `studio.artwork.thumbnail.show` (how the files
  stand, asked while they are being made) and
  `studio.artwork.thumbnail.try-again`.
- **Corner resizing with a fixed shape** follows whichever way the
  pointer went further, so a corner can be dragged along one axis alone.
- **Preset names for the artist**: Square, Wide (4:3), Tall (3:4), Same
  as photo, Free. The mask is called Oval.
- **"Turn it over"** uses the viewer's photographs, so a source that is
  left out of the piece's photos is left out there too.
