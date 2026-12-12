# Release tool

Builds and checks the release archives of this site. It is the
repository-local deployment CLI of
[docs/plans/deployment-engineering.md](../../docs/plans/deployment-engineering.md)
(`D-281`). Only its host-independent part exists so far: `build` and
`inspect`. The commands that reach a host (`status`, `plan`, `deploy`,
`install`, `rollback`, `recover`, `backup`) wait for what the Hostinger
investigation finds.

It is kept apart from the application: its own `composer.json` and lock
(Symfony Console and Process; PHPUnit and PHPStan for development), its
own `vendor/`, and it never boots Laravel. Run it in the dev stack:

```sh
make release ARGS="build"                 # the release of HEAD
make release ARGS="build 1bc7047"         # of any commit git can name
make release ARGS="inspect releases/cornelia-hull-art-….tar.gz"
make release-test                         # its tests and static analysis (part of make ci)
```

## What `build` does

1. Takes the commit from git as committed, into a new temporary folder:
   uncommitted changes and ignored files are never in a release.
2. `composer install --no-dev` and `npm ci` from the lock files, then the
   Vite build. Every step gets an environment made by the tool, not
   yours: throwaway Laravel settings, SQLite in memory, and nothing from
   Doppler, so no secret can reach a step or end up in a built file.
3. Packages what the [package policy](src/Artifact/PackagePolicy.php)
   lists: code, production packages, built assets, migrations and
   seeders. Never an environment file, cached configuration, storage,
   uploads, source maps, the server-rendering bundle (undecided,
   `D-272`), tests or development packages. A symbolic link or special
   file in the build stops it.
4. Writes `releases/cornelia-hull-art-<commit time>-<commit>.tar.gz`, its
   `.sha256` (readable by `sha256sum -c`) and a copy of its manifest. The
   archive is the same byte for byte each time the same commit is built
   with the same tools.
5. Inspects the archive, then unpacks it into another new folder and
   builds Laravel's configuration, route, event and view caches there with
   throwaway storage: the smoke check (`--no-smoke` skips it).

## What `inspect` checks

Without unpacking or running anything, so it is safe on any archive:

- a gzip-compressed POSIX ustar archive of folders and regular files
  only: no links, devices or extended headers; no absolute, `..` or
  otherwise unsafe paths; modes 0755 and 0644 only; each folder before
  its contents; no path twice; nothing after the end marker; size limits;
- the manifest first, strict in its fields, and every other entry exactly
  as it lists them (type, mode, size, SHA-256): nothing added, missing or
  changed;
- the package policy, the migrations and `composer.lock` as the manifest
  records them, and no development packages;
- the archive's SHA-256: against `--sha256` from a record you trust, or
  else against the `.sha256` file beside it (which proves only that the
  two agree).

## Layout

| Folder         | Holds                                                                | Depends on                             |
| -------------- | -------------------------------------------------------------------- | -------------------------------------- |
| `src/Core`     | Paths, entries, the tar writer and reader, the manifest, extraction  | PHP only                               |
| `src/Artifact` | This site's package policy, the packager, the inspector, the builder | Core; the builder also Symfony Process |
| `src/Console`  | The commands                                                         | Symfony Console                        |

`Core` uses nothing but PHP, so that the small helper uploaded to the
host for each operation can carry the same reader and checks.

## Backups

Encrypted, verifiable backup sets of a target's database dump and media.
Making the dump, and pausing writes while it is made, belongs to the host
part that waits for the Hostinger findings; these commands take a dump
file and a media folder as they are.

```sh
make release ARGS="backup:keygen ~/recovery/cornelia-backup.key"   # once, on the owner's machine
make release ARGS="backup:seal SET --public-key=… --database=dump.sql.gz --media=storage/app --release-manifest=….manifest.json"
make release ARGS="backup:verify SET"                                # anywhere, no key: did the copy arrive intact?
make release ARGS="backup:verify SET --key=recovery.key"             # decrypt and check every byte, write nothing
make release ARGS="backup:verify SET --key=recovery.key --restore-to=NEW_FOLDER"
```

- **Keys.** `backup:keygen` makes an X25519 key pair (libsodium) and
  writes it to a new file of mode 0600. Only the public key goes to a
  target. The private key stays off every host and out of the
  application's secrets; keep a second copy wherever you keep recovery
  material. **Without it, no backup can be restored.**
- **Encryption.** Each set has its own random key, which encrypts each
  member with libsodium's secretstream (XChaCha20-Poly1305) in 64 KiB
  chunks, and is itself sealed (`crypto_box_seal`) to the public key. A
  target can make a set but never read one. Each chunk is authenticated
  together with the set's id and the member's name, so a changed, dropped,
  repeated or moved chunk, a file cut short, or a member taken from
  another set does not decrypt. Memory stays the same whatever the size:
  a 200 MiB photograph was sealed and verified with 0.3 MiB above the
  baseline.
- **A set** is a new folder of mode 0700: `set.json`, `contents.enc`,
  `database.enc` and `media.enc` (the media folder as one uncompressed
  ustar archive, streamed into the encryption; never written out in
  plaintext). `set.json` is written last, so a set without it is
  unfinished.
- **What is plaintext, and why.** `set.json` holds only what is needed
  before the key is at hand and reveals nothing private: the set's id and
  capture time, the key's fingerprint (SHA-256 of the public key) and the
  sealed set key, the release and its migration inventory (public in the
  repository, and what a rollback decision needs), and each encrypted
  file's size and SHA-256 for checking a copy. Everything about the
  contents is encrypted in `contents.enc`: each member's plaintext size
  and SHA-256, the dump's file name and the media's file count. With the
  key, `set.json`'s fields are compared with their encrypted copies, so
  editing it is caught; without the key it is not, and there is no
  signature.
- **Media** is archived with modes 0644 (0755 if executable) for files and
  0755 for folders, and the capture time as every file's time; the
  database holds the times that matter. A link or special file in the
  media stops the backup instead of being skipped.
- **Restore** checks the whole set first, then writes into a folder that
  must not exist: the dump under its original name with mode 0600, and the
  media under `media/`, validated in full before anything is unpacked. It
  loads nothing into a database. If anything fails, the folder is
  removed.
