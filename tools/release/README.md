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
