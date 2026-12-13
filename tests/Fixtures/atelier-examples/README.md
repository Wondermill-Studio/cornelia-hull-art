# Example packages

Small packages in the format `atelier-catalog-sync`, version 1, with made-up pieces and generated pictures. Nothing here is private. Both sides of the sync test against the same files: copy this whole folder, and do not change a copy. They are written by `scripts/website-examples.ts` in the Atelier Catalog repo. `examples.json` is the same list for a test to read.

In git, keep these files exactly as they are (`-text` in `.gitattributes`): changed line breaks would change them.

**To be accepted.** `practice` is true in all of them, so only a development site may take them.

| Folder | What is in it |
|---|---|
| `good/first` | Four pieces. Photos 1 and 2 have an order. Pieces 2 and 3 share one photo: one file, two entries. Every kind of file, and texts with signs, accents and line breaks. |
| `good/later` | Made a day after `good/first`. Piece 1 has another title, no summary, photo 1 gone, photo 2 now first and photo 6 new. Pieces 2 and 3 are the same. Piece 5 is not in it. Piece 6 is new, and its photo is the file that was photo 1. |

**To be refused from the package alone** (`refuse`). Each has one thing wrong.

| Folder | What is wrong |
|---|---|
| `bad/other-format` | `format` is another word. |
| `bad/newer-version` | `version` is 2. |
| `bad/other-kind` | `kind` is "changes", which version 1 does not have yet. |
| `bad/time-that-does-not-exist` | `made_at` is 30 February. |
| `bad/unknown-key` | A piece has a `price`. |
| `bad/missing-key` | A piece has no `summary` key. It should be there, as null. |
| `bad/empty-text` | A `summary` is an empty text, not null. |
| `bad/title-too-long` | A title of 161 characters. |
| `bad/title-of-two-lines` | A line break in a title. |
| `bad/windows-line-break` | A line break in a `description` is `\r\n`, not `\n`. |
| `bad/control-character` | A title has U+0092 in it, which is what a badly converted Windows apostrophe leaves. |
| `bad/no-alt-text` | A photo's `alt_text` is null. |
| `bad/no-photos` | A piece without photos. |
| `bad/id-in-capitals` | A hidden ID in capitals. |
| `bad/piece-twice` | Two pieces with the same `id`. |
| `bad/number-twice` | Two pieces with the same `number`. |
| `bad/subject-twice` | A subject listed twice. |
| `bad/photo-twice` | One piece has the same photo `id` twice. |
| `bad/photo-number-twice` | One piece has the same photo `number` twice. |
| `bad/same-file-twice` | One piece has two photos that are the same file. |
| `bad/file-with-two-sizes` | The same fingerprint has another size at the second piece. |
| `bad/path-in-fingerprint` | A fingerprint that is a path out of the folder. |
| `bad/not-json` | `catalog.json` stops halfway. |
| `bad/byte-order-mark` | `catalog.json` starts with a byte-order mark. |
| `bad/not-utf-8` | `catalog.json` has a byte that is not UTF-8. |
| `bad/no-catalog` | There is no `catalog.json`. |
| `bad/extra-file` | A file that does not belong there, beside `catalog.json`. |
| `bad/extra-photo` | A photo that is not listed. |
| `bad/missing-photo` | A listed photo is not there. |
| `bad/changed-photo` | A photo with the right size and another content. |
| `bad/cut-off-photo` | A photo that is not complete, as after a broken upload. |
| `bad/wrong-type` | A JPEG that is listed and named as PNG. |

**To be refused by what the website knows** (`refuse-later`). The package itself is in order.

| Folder | What is wrong |
|---|---|
| `bad/unknown-collection` | A collection the website does not have. |
| `bad/unknown-subject` | A subject the website does not have. |
| `bad/package-id-used-before` | It has the package id of `good/first` and other contents. Refused when `good/first` was brought in before. |

**Not here, so make these in a test:** a photo, `catalog.json` or the `photos` folder that is a link. Git does not keep links the same on every system.
