# Collection curation and interaction refinements

The owner's brief of 15 December 2026 (`D-305`), with what was added to it
the same day (`D-306`). This says what was built and why that way;
[decisions.md](../decisions.md) has the approvals and
[project-status.md](../project-status.md) what was verified.

## Collections on the home page

Two choices for each collection, in **Site settings → Collections**, kept at
once like the section's other actions:

- **Show on home page** (`categories.on_home_page`, true by default). Only
  the home page reads it. The gallery, its filters and the pieces do not.
- **Cover** (`categories.cover_artwork_id`, null by default): the piece
  whose picture stands for the collection.

**Which piece stands for a collection** is answered in one place,
`PublicCatalog::covers()`:

1. the chosen piece, while it is on the site, has a photograph that can be
   shown, and is in that collection;
2. otherwise the collection's first piece in the gallery's order, as before
   there was a choice.

What becomes of a choice:

| What happens to the chosen piece  | The home page                          | The choice                                                                                                      |
| --------------------------------- | -------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| Taken off the site, or trashed    | Shows the first piece instead          | Kept; it is the cover again once it is back. Site settings says so                                              |
| Moved to another collection       | Shows the first piece **by number**    | Set to that piece for good (`D-306`). It does not return if the piece is moved back. None left: no chosen cover |
| Another piece is chosen           | Shows the other                        | Replaced                                                                                                        |
| "No choice" is picked in the list | Shows the first in the gallery's order | Cleared                                                                                                         |

The two "firsts" differ: the gallery's order begins with the newest piece
(`D-083`), the number with the oldest. Collections nobody has chosen for
keep the gallery's order, because the brief asks that they look as they do.

**The list of pieces** is fetched when it is opened, once, with the public
thumbnail files, which the web server sends without the application; those
out of view are not fetched. The home page itself asks the database the same
number of questions however many collections it shows (a test counts them);
before, every collection cost a full read of a piece of its own.

**From the piece's editor:** "Make this the collection's cover", under
"Featured on the home page". It changes the collection and not the piece, so
it is no part of the piece's saving: unsaved changes stay unsaved and the
piece's version is untouched. The question shows the present cover's picture
and title. The answer carries the cover she was shown; if another was chosen
meanwhile, nothing is changed and she is told. It is offered only for a piece
on the site, uses the stored collection, and needs the permission for Site
settings, so an Editor sees the flag but no button.

**Any number of cards.** One size and one distance, whatever the number:

| Collections | From 1280 pixels | Tablet     | Phone      |
| ----------- | ---------------- | ---------- | ---------- |
| 0           | Left out whole   |            |            |
| 1, 2, 3     | One row          | One row    | One column |
| 4           | 4                | 2 and 2    | 2 and 2    |
| 5           | 3 and 2          | 3 and 2    | 2, 2 and 1 |
| 6           | 3 and 3          | 3 and 3    | Twos       |
| 7           | 4 and 3          | 3, 3 and 1 | Twos and 1 |
| 8           | 4 and 4          | 3, 3 and 2 | Twos       |

A last row that is not full is centred.

## Selecting words in a photograph's tile

The whole tile is draggable, and a browser takes a press in a field inside it
for the beginning of a drag. The tile is now not draggable while the pointer
is over a field, a button or another control; it is decided before the
browser looks, and not again until the press is over. A plain page with the
same parts showed the fault in Chromium, Firefox and WebKit, and none of it
with the correction. There is no handle: everywhere else the tile is taken as
before.

## "Turn it over" opens the very photograph

The direct way, not a zoom on the home page: each face is an ordinary link to
the piece's page with `?photo=` and the photograph's key
(`App\Site\PhotoLink`). The server finds the view the key names and the page
begins there, so it works on a first visit, after a reload and from a
bookmark, and costs no request. A key that names nothing gives the usual
first view; the canonical address has no key.

The key is made from the photograph's row and the application's secret, so it
gives no record number away. The name of its public folder was not used: that
changes each time a piece leaves the site and returns.
