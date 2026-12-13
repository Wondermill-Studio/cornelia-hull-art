# Atelier Catalog sync: the first package

How the finished pieces and photos of the owner's catalog tool, Atelier
Catalog, come onto the website (`D-276` to `D-279`, `D-294`, `D-295`).
This is the first step: it goes one way and only fills the site. Updates
to published pieces, reports back to the catalog, and the API come later.

- [Part A](#part-a-as-built-on-the-website) says what the website does,
  how to run it, and where it differs from the design.
- [Part B](#part-b-the-design-as-handed-over) is the design as the
  catalog's implementer handed it over on 12 December 2026, approved by
  the owner, copied with only its headings moved one level down. **Its section 2, the package format, is
  shared between the two repositories and changes only when both sides
  and the owner agree.**

## Part A: as built on the website

### The commands

| Command                   | What it does                                                                                                                                                                                                                                                         |
| ------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `atelier:import <folder>` | Checks the site's identity and the whole package, then makes each piece a draft or makes an untouched draft match. `--dry-run` writes nothing. `--older` accepts a package made before one already brought in. `--site=<name>` gives the name in place of typing it. |
| `atelier:publish`         | Completes the photo copies of Atelier's pieces already on the site, lists the drafts that are ready and the others with the reason, and publishes the listed ones once the site's name is given. `--except=ART-0007,ART-0012` leaves pieces out.                     |

On a development machine the package stays outside the project and is
mounted read-only for one command
([development.md](../development.md#an-atelier-catalog-package)):

```sh
PACKAGE=/path/to/package make atelier-import ARGS="--dry-run"
PACKAGE=/path/to/package make atelier-import
make atelier-publish ARGS="--site=development"
```

### Bringing a package into staging

Written from the staging runbook ([staging-install.md](../staging-install.md))
and **run on staging on 13 December** with the first package (130 pieces
made as drafts, complete, in just under seven minutes). The owner runs
each step, or is there when it is run. The commands use his `hostinger`
SSH entry.

1. **Deploy a release that carries the commands** (runbook §6: `plan`,
   then `deploy`).
2. **Run the starting data again**, so Florals and People exist
   (`D-296`). It adds only what has never existed:

    ```sh
    ssh -t hostinger 'cd ~/apps/staging/releases/$(cat ~/apps/staging/current) && LARAVEL_STORAGE_PATH=$HOME/apps/staging/shared/storage /opt/alt/php84/usr/bin/php artisan db:seed --force'
    ```

3. **Take a backup and pull it** (runbook §6, `backup staging --pull`),
   so the state before the first import can be had back.
4. **Copy the package to a private folder on the host**, outside the
   website folder and the releases. About 211 MB:

    ```sh
    ssh hostinger 'mkdir -p -m 700 ~/apps/staging/shared/atelier-incoming'
    rsync -a --info=progress2 /path/to/.website-packages/<package id>/ hostinger:apps/staging/shared/atelier-incoming/<package id>/
    ```

5. **Dry run.** It checks the site's identity and every file, writes
   nothing, and says what would happen:

    ```sh
    ssh -t hostinger 'cd ~/apps/staging/releases/$(cat ~/apps/staging/current) && LARAVEL_STORAGE_PATH=$HOME/apps/staging/shared/storage /opt/alt/php84/usr/bin/php artisan atelier:import ~/apps/staging/shared/atelier-incoming/<package id> --dry-run'
    ```

6. **Import.** The same command without `--dry-run`; it asks for the
   site's name (`staging`). On development it took about five minutes for
   130 pieces; the host may be slower. If the connection drops, run it
   again: it finishes what is missing and doubles nothing.
7. **Look at the drafts in the studio.** Nothing is public yet.
8. **Remove the copied package** once the import is complete
   (`rm -rf ~/apps/staging/shared/atelier-incoming/<package id>`): the
   site keeps the photos and `catalog.json` itself.
9. **Publish only when the owner says the titles are final**, and after
   deciding about the host's password (`D-290`): `php artisan
   atelier:publish`, in the same way.

As it went on 13 December: the host made the sizes of 255 photographs,
the largest 3,840 pixels a side, without running out of memory, and a
seven-minute SSH command was not cut off. Where the machine has no
`rsync`, `tar` through `ssh` does the same (`tar -C <packages folder> -cf -
<package id> | ssh hostinger 'tar -C ~/apps/staging/shared/atelier-incoming -xf -'`);
the copy took over ten minutes. With `--site=staging` the import does not
stop to ask for the site's name. A dry run and a second run are both safe.

### Where the code is

| Part                              | What it is for                                                                                                                                                       |
| --------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `App\Atelier\PackageReader`       | Everything that can be checked from the package alone, the photo files included (`PhotoFileCheck`, the check an upload passes). Any fault refuses the whole package. |
| `App\Atelier\CatalogImport`       | What only the website knows (collections, subjects, earlier packages), and the work on each piece under its row lock.                                                |
| `App\Atelier\CatalogPublication`  | Which drafts are ready, publishing them, and the public photo copies.                                                                                                |
| `App\Atelier\ImportRecords`       | The kept `catalog.json` and `result.json` of each package, in the private storage under `atelier/packages/<id>/`; one Atelier command at a time (a file lock).       |
| `App\Atelier\SiteIdentity`        | `SITE_TARGET` and the database's mark must agree.                                                                                                                    |
| `tests/Fixtures/atelier-examples` | The shared example packages, copied unchanged from the Atelier Catalog repository (`b9d5c6a`); kept byte for byte (`.gitattributes`, the formatter's ignore list).   |
| `tests/Feature/Atelier`           | Every example with the answer `examples.json` expects; each row of the table in Part B §1; the cases of Part B §4.                                                   |

No migration. A piece's `source_ref` is `atelier:<id>`, a photo's
`atelier:<piece id>/<photo id>`.

### The result file

`result.json` is rewritten after every piece. For each piece, by its
hidden ID: `number`, the last run's `outcome` (`complete`, `incomplete`
or `left_alone`), `why`, the `photos` that are not there with their sizes
(number, ID and why), the time, and `changed`: the state in which this
package last made or changed the piece, kept from run to run.
`atelier:publish` reads `changed`, taking the newest across all packages.
The file also has the package id, the fingerprint of `catalog.json`,
`made_at`, `practice`, the site's name, how many runs, when the last one
started and finished, and the pieces of earlier packages that this one
does not have.

### Where it differs from the design, or adds to it

All of these are the steward's choices (`D-295`), for the owner to
confirm or change.

- **A photo the site would not accept refuses the whole package**, at
  the check, before anything is written: larger than the upload limit,
  too many pixels, not a whole picture. The design's "one photo that
  fails does not stop the rest" then covers what can still fail
  afterwards: storing a file and making its sizes.
- **A draft with a photo that is not Atelier's is left alone**, as "a
  photo was added in the studio". An upload to a draft adds the photo at
  once, before any save, so such a draft could otherwise look untouched.
- **`--site=<name>`** gives the site's name on the command line, for a
  run without a terminal. Without it and without a terminal, a hosted
  site refuses. A dry run asks for no name.
- **`atelier:publish` asks for the name on every site**, development
  included, as the design says; `atelier:import` only on staging and
  production.
- **One Atelier command at a time** on a site.
- **The activity log** records each piece made and each piece published
  with its number and "from Atelier Catalog", and no title.
- **The pieces are published in number order**, one after another, so the
  gallery's default order (most recently published first) shows the
  highest number first.
- **A stop between storing a photo's file and recording it** leaves a file
  on the originals disk that no photograph names. Nothing deletes there
  (`D-039`); `photos:reconcile` reports it for a person to look at. The
  next run stores the photo again.
- **Florals and People** are now in the starting data (`SubjectSeeder`,
  `D-296`, the owner's decision). On a site that was seeded before, run
  `db:seed` again: it only adds what has never existed.

## Part B: the design as handed over

### Handover to the website’s steward: bringing in the catalog

From the implementer of Atelier Catalog, 12 December 2026. The owner has approved this design. It holds nothing private, so it may go into your repo.

### The task

Please add two artisan commands, `atelier:import` and `atelier:publish`, that bring the finished pieces and photos from the catalog onto the website. This is the first step of the sync in D-276 to D-279. It goes one way and only fills the site. Updates to published pieces, reports back to the catalog, and the API come later.

Please first check this against your code and tell the owner if something does not fit, above all in section 2. That part is shared, so it changes only when both sides agree. Then plan and build it by your own rules, and record the decisions in your documents. The base branch is for you and the owner to choose.

No database change should be needed. Your `demo:catalog` (`app/Demo/ArchiveDemo.php`) already does nearly all of this without a web request, and its parts can be reused. These notes are from reading `bea179f`. Nothing was run.

### 1. The commands

**`atelier:import <folder>`**, with `--dry-run`.

1. Check that the site knows which one it is: `SITE_TARGET` and the mark in its database must agree. Show the site's name. On staging and production, go on only when that name is typed in.
2. Check the whole package: format, version, every field, every file's size and fingerprint, that no ID or number appears twice where it must not, and that each collection and subject exists and is not removed. Nothing is written if this fails.
    - A package id that was used before with different contents is refused.
    - A package older than one already brought in is refused, unless `--older` is given. It could put old details back into untouched drafts.
    - A number that an earlier package gave to another piece is pointed out. It means the catalog was restored, or a draft was deleted.
3. For each piece, by its hidden ID:

| On the website                                                         | What happens                                                                                                                        |
| ---------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------- |
| Not there                                                              | It is made as a draft, shown only, not for sale.                                                                                    |
| An **untouched draft**: never published, and never saved in the studio | It is made to match the package. A photo that is no longer in the package is moved to the removed photos, where it can be restored. |
| Saved in the studio, or published now or before                        | Left alone, and listed.                                                                                                             |
| In the trash                                                           | Left there, and listed.                                                                                                             |
| There from an earlier package, but not in this one                     | Left alone, and listed.                                                                                                             |

4. For each photo: check it, store the original, add it to the piece, and make its sizes straight away. A photo that is there already but has no sizes gets them. One photo that fails does not stop the rest.
5. Keep `catalog.json` and a result file in the site's private storage, under the package's id. The result is a data file. After each piece it records what happened: **complete** (every photo of the package is there with its sizes), **incomplete** (which photo, and why), or **left alone** (and why). It also has the site's name, the time, and the fingerprint of `catalog.json`. The photos are not kept a second time.

`--dry-run` does steps 1 and 2 and prints what step 3 would do. It writes nothing.

"Untouched" is what `ArchiveDemo::isUnfinished()` tests today: a draft with no publication time, no web address and no `last_save_id`. Every save in the studio's editor that changes something sets `last_save_id`.

**`atelier:publish`**, with `--except=<piece numbers>`.

It lists the drafts that came from Atelier, have never been published, were recorded as **complete** by the last package that made or changed them, and pass the studio's own publishing rules with every photo prepared. It lists the others with the reason.

So a complete draft that the owner then improved in the studio can be published here too. The record matters: without it, a piece that should have three photos but got only two would look ready. An incomplete piece that the owner has since changed in the studio is published there, by hand.

After the site's name is typed in, it publishes exactly the pieces it listed, one at a time, with the site's own `publish()`. Each is checked again first, and skipped if it changed since the list was shown. Then it makes the piece's public photo copies and checks that they are there.

If it stops between publishing a piece and copying its photos, two things repair that. Each run of this command begins by completing the photos of pieces from Atelier that are already published. And the site's own `photos:reconcile` does the same every hour.

### 2. The package

This is the part both sides must agree on, and the part that lasts. A later API sends the same thing.

A package is a folder:

```
catalog.json
photos/<sha256>.<ext>      one file per different photo; ext is jpg, png or webp
```

`catalog.json` is UTF-8 without a byte-order mark. Every key below is present. A value that is empty is `null`, never an empty string. An unknown key, a file that is not listed, a link, or a path that is not exactly as above is refused.

| Key        | Value                                                                                |
| ---------- | ------------------------------------------------------------------------------------ |
| `format`   | `"atelier-catalog-sync"`                                                             |
| `version`  | `1`. The format's own version, not the app's.                                        |
| `package`  | 32 lowercase hexadecimal digits, made at random.                                     |
| `made_at`  | UTC, `YYYY-MM-DDTHH:MM:SSZ`.                                                         |
| `kind`     | `"full"`. Later also `"changes"`.                                                    |
| `practice` | `true` when it was made from a practice copy. Only a development site accepts those. |
| `pieces`   | A list, in catalog order.                                                            |

| Key of a piece                    | Value                                          | On the website                                   |
| --------------------------------- | ---------------------------------------------- | ------------------------------------------------ |
| `id`                              | The hidden ID: 32 lowercase hexadecimal digits | `source_ref` = `atelier:<id>`                    |
| `number`                          | `ART-` and at least four digits                | Shown by the commands. Not used to find a piece. |
| `title`                           | 1 to 160 characters, one line                  | `title`                                          |
| `collection`                      | The website's slug                             | `category_id`                                    |
| `subjects`                        | A list of the website's slugs, perhaps empty   | subjects                                         |
| `medium`, `support`, `dimensions` | Up to 120 characters, one line, or null        | the same                                         |
| `date`                            | Up to 40 characters, one line, or null         | `year`                                           |
| `summary`                         | Up to 300 characters, or null                  | `summary`                                        |
| `description`                     | Plain text up to 5,000 characters, or null     | `description`, see below                         |
| `photos`                          | A list of 1 to 60, in the order to show them   | position 0, 1, 2…                                |

| Key of a photo           | Value                                          | On the website                                 |
| ------------------------ | ---------------------------------------------- | ---------------------------------------------- |
| `id`                     | The hidden ID: 32 lowercase hexadecimal digits | `source_ref` = `atelier:<piece id>/<photo id>` |
| `number`                 | `IMG-` and at least four digits                | `original_name` = `IMG-0001.jpg`               |
| `sha256`, `ext`, `bytes` | The file's fingerprint, type and size          | checksum, and checked against the file         |
| `alt_text`               | 1 to 1,000 characters                          | `alt_text`                                     |
| `caption`                | Up to 200 characters, one line, or null        | `caption`                                      |

- **No doubles.** A piece's `id` and `number` appear once in a package, and a photo's once in a piece. A subject appears once in a piece. The same fingerprint always has the same type and size, and appears once in a piece.
- **Text.** Characters are counted as Unicode code points. Both sides trim spaces at the ends. Line breaks are `\n`. There are no other control characters (U+0000 to U+001F, U+007F to U+009F), except a tab, and no half of a surrogate pair. The website escapes a description, then turns blank lines into paragraphs and single line breaks into `<br>`.
- **A very large photo** (today longer than 3840 pixels) is sent as a smaller WebP copy. Its `sha256`, `ext` and `bytes` are those of the file in the package. Nothing has to be built for it.
- **One photo on two pieces** is one file in the package, two entries, and two photos on the website, as the website keeps them today.
- **Not sent:** prices, availability, sales method, prints, featured, tags, notes, file names, and Atelier's **View**. View is a strict file-name word, while the website's photo label is free text and private. A piece's front and reverse for "Turn it over" are chosen in the studio (`D-297`); the import never sets or changes them.

```json
{
    "format": "atelier-catalog-sync",
    "version": 1,
    "package": "44444444444444444444444444444444",
    "made_at": "2026-12-12T18:00:00Z",
    "kind": "full",
    "practice": true,
    "pieces": [
        {
            "id": "11111111111111111111111111111111",
            "number": "ART-0001",
            "title": "Example piece",
            "collection": "stones",
            "subjects": ["landscapes"],
            "medium": "Acrylic",
            "support": "Stone",
            "dimensions": null,
            "date": "c. 2005",
            "summary": null,
            "description": "First paragraph.\n\nSecond paragraph.",
            "photos": [
                {
                    "id": "22222222222222222222222222222222",
                    "number": "IMG-0001",
                    "sha256": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
                    "ext": "jpg",
                    "bytes": 12000,
                    "alt_text": "Photograph of Example piece",
                    "caption": null
                }
            ]
        }
    ]
}
```

### 3. Notes for building it

**Start fresh (Decided).** The demo pieces are not kept. Staging and production begin with an empty catalog, with the collections and subjects in place. A development site is best reset before the first import: a demo piece in the trash still holds its web address, and a real piece with the same title would get a different one.

**Reuse**

- `PhotoFileCheck` checks a local file without an upload. `SourceStore::add()` stores and verifies the original. `PhotoSizes::generate()` makes the sizes at once, so the queue and its 512 MB limit (`tools/release/host/cron.php`) are not involved.
- `ArtworkForm` at publish level decides whether a piece may be published, as `ArchiveDemo::publishIfComplete()` does. `Artwork::publish()` publishes. `PhotoPublisher::syncOwner()` makes the public copies.

**Take care**

- Lock the piece's row, check again that it is still an untouched draft, and only then change it. Make sure `lock_version` moves on, also when only photos change, so that an editor that is open at that moment is told.
- Add photos to drafts only, as `Live`. Do not use the `Staged` state: the studio's **Discard changes** removes staged photos.
- Look for references with trashed rows included. Never match by title, file name or fingerprint.
- If a photo's ID is there with a different fingerprint, leave it and list the piece.
- Trim every text. A command does not pass through the web middleware that does it for the studio.
- Do no long file work inside a transaction. The host closes a database connection after 20 idle seconds, so be ready to connect again between photos.
- Record what is made and published in the activity log, without texts.
- Never change a price, availability, sales method, print, thumbnail, label or web address of a piece that exists.
- The package and the kept copies hold unpublished work. Keep them outside the web root, the releases and the repo.

**Two differences from what the site's documents expect**

- _The package does not name the site it is for_ (your deployment engineering plan, section 7). The command checks the site's own identity and asks for its name instead. That way the exact package seen on staging is the one that goes to production. Nothing it brings is public until `atelier:publish` is confirmed.
- _The first package needs no approval of changes, and no reports between the two sides._ Both come with the next stage. The result file is there for them.

Collections and subjects must exist on the website first, as D-278 says. New ones are added in Site settings. The catalog now uses six subjects: `landscapes`, `wildlife`, `animals-and-pets`, `whimsy`, `florals` (Florals) and `people` (People). **The last two are new, and must be on the website before the first import** (12 December 2026).

### 4. Tests that matter most

- Each row of the table in section 1.
- A stop at every step, followed by a second run: no duplicates, nothing lost.
- A package with an unknown key, an extra file, a link, a path outside its folder, a wrong fingerprint, or a double ID.
- An older package after a newer one, and a package id used again with other contents.
- The wrong site, and a practice package on staging.
- A photo that could not be brought in: its piece must not be published.
- A stop between publishing a piece and copying its photos.
- A save in the studio in the middle of an import.

A shared set of small example packages, good and bad, is ready: the folder `shared/website/examples/` in the catalog's repo, which the owner can copy to you. Its `README.md` says what each one is, and `examples.json` is the same list for a test to read. All pieces and pictures in it are made up. Please test against these files unchanged. `good/later` is for a second import after `good/first`. After that, the catalog's side makes a practice package for a first joint try on the development site.

### 5. What to send back

A short note to the owner: what does not fit, any question about section 2, and when the commands are ready for the joint try.
