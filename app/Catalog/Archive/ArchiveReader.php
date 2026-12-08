<?php

namespace App\Catalog\Archive;

/**
 * Reads the owner's artwork archive (docs/catalog-assessment.md): the
 * artwork ledger, the photo ledger and the links between them, as typed
 * records. It states what the ledgers state and infers nothing; mapping to
 * the site's collections and subjects is CollectionMap and SubjectMap.
 *
 * The archive is only ever read. Nothing in this class can write, rename,
 * move or delete a file (D-061), and no row's contents appear in an error.
 *
 * Rows the reader cannot use (no identifier, an identifier in the wrong
 * shape, a second row with the same identifier, a link to something
 * unknown) are left out and counted in problems(), not guessed at.
 */
final class ArchiveReader
{
    public const ARTWORK_LEDGER = 'Catalog/art-catalog.csv';

    public const PHOTO_LEDGER = 'Catalog/photo-ledger.csv';

    public const LINK_LEDGER = 'Catalog/photo-artwork-links.csv';

    private readonly string $root;

    /** @var array<string, ArchiveArtwork>|null */
    private ?array $artworks = null;

    /** @var array<string, ArchivePhoto>|null */
    private ?array $photographs = null;

    /** @var array<string, list<string>>|null Photograph identifiers by artwork identifier. */
    private ?array $photosByArtwork = null;

    /** @var array<string, list<string>>|null Artwork identifiers by photograph identifier. */
    private ?array $artworksByPhoto = null;

    /** @var array<string, int> */
    private array $problems = [];

    /**
     * @throws ArchiveUnreadable
     */
    public function __construct(string $root)
    {
        $real = $root === '' ? false : realpath($root);

        if ($real === false || ! is_dir($real)) {
            throw new ArchiveUnreadable('The archive folder was not found. Give its location with --archive.');
        }

        if (! is_dir($real.'/Catalog')) {
            throw new ArchiveUnreadable('The archive folder has no Catalog folder with the ledgers in it.');
        }

        $this->root = rtrim($real, '/');
    }

    /**
     * Every row of the artwork ledger, merged rows included, by identifier.
     *
     * @return array<string, ArchiveArtwork>
     */
    public function artworks(): array
    {
        if ($this->artworks !== null) {
            return $this->artworks;
        }

        $rows = LedgerFile::rows($this->root.'/'.self::ARTWORK_LEDGER, ['artwork_id', 'title', 'category']);
        $artworks = [];

        foreach ($rows as $row) {
            $id = strtoupper($row['artwork_id']);

            if (preg_match('/^ART-\d+$/', $id) !== 1) {
                $this->problem('artwork rows without a usable identifier');

                continue;
            }

            if (isset($artworks[$id])) {
                $this->problem('artwork rows repeating an identifier');

                continue;
            }

            $artworks[$id] = new ArchiveArtwork(
                id: $id,
                title: $row['title'],
                titleStatus: $row['title_status'] ?? '',
                titleSource: $row['title_source'] ?? '',
                category: $row['category'],
                medium: $row['medium'] ?? '',
                support: $row['support'] ?? '',
                subjectTags: LedgerFile::listOf($row['subject_tags'] ?? ''),
                paletteTags: LedgerFile::listOf($row['palette_tags'] ?? ''),
                dimensions: $row['dimensions'] ?? '',
                artworkDate: $row['artwork_date'] ?? '',
                preferredPhotoId: strtoupper($row['preferred_photo_id'] ?? ''),
                identityStatus: $row['identity_status'] ?? '',
                notes: $row['notes'] ?? '',
            );
        }

        return $this->artworks = $artworks;
    }

    /**
     * The pieces that are still pieces of their own: not merged into another.
     *
     * @return array<string, ArchiveArtwork>
     */
    public function activeArtworks(): array
    {
        return array_filter($this->artworks(), fn (ArchiveArtwork $artwork): bool => $artwork->isActive());
    }

    /**
     * Every row of the photo ledger, by photograph identifier.
     *
     * @return array<string, ArchivePhoto>
     */
    public function photographs(): array
    {
        if ($this->photographs !== null) {
            return $this->photographs;
        }

        $rows = LedgerFile::rows($this->root.'/'.self::PHOTO_LEDGER, ['photo_id', 'current_path', 'classification']);
        $photographs = [];

        foreach ($rows as $row) {
            $id = strtoupper($row['photo_id']);

            if (preg_match('/^IMG-\d+$/', $id) !== 1) {
                $this->problem('photograph rows without a usable identifier');

                continue;
            }

            if (isset($photographs[$id])) {
                $this->problem('photograph rows repeating an identifier');

                continue;
            }

            $path = str_replace('\\', '/', $row['current_path']);
            $sha256 = strtolower($row['sha256'] ?? '');

            $photographs[$id] = new ArchivePhoto(
                id: $id,
                fileId: $row['file_id'] ?? '',
                path: $path,
                bytes: max(0, (int) ($row['bytes'] ?? 0)),
                extension: strtolower(ltrim(($row['extension'] ?? '') !== '' ? $row['extension'] : pathinfo($path, PATHINFO_EXTENSION), '.')),
                sha256: preg_match('/^[0-9a-f]{64}$/', $sha256) === 1 ? $sha256 : '',
                width: max(0, (int) ($row['width'] ?? 0)),
                height: max(0, (int) ($row['height'] ?? 0)),
                classification: $row['classification'],
                view: $row['view'] ?? '',
                replacementPhotoId: strtoupper($row['replacement_photo_id'] ?? ''),
                reviewStatus: $row['review_status'] ?? '',
            );
        }

        return $this->photographs = $photographs;
    }

    /**
     * The photographs the link ledger says show this piece, in the ledger's
     * order. A photograph may show several pieces.
     *
     * @return list<ArchivePhoto>
     */
    public function photographsOf(string $artworkId): array
    {
        $this->readLinks();
        $photographs = $this->photographs();

        return array_map(fn (string $id): ArchivePhoto => $photographs[$id], $this->photosByArtwork[$artworkId] ?? []);
    }

    /**
     * The identifiers of the pieces a photograph shows: more than one for a
     * group photograph, none for a signature or reference picture.
     *
     * @return list<string>
     */
    public function artworksShownIn(string $photoId): array
    {
        $this->readLinks();

        return $this->artworksByPhoto[$photoId] ?? [];
    }

    /**
     * Where a photograph's file is, for reading, or null when it is not
     * there. The ledger's path is taken as relative to the archive and may
     * not climb out of it, by `..` or through a link.
     */
    public function fileOf(ArchivePhoto $photo): ?string
    {
        $path = $photo->path;

        if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1
            || in_array('..', explode('/', $path), true)) {
            return null;
        }

        $real = realpath($this->root.'/'.$path);

        if ($real === false || ! is_file($real) || ! str_starts_with($real, $this->root.'/')) {
            return null;
        }

        return $real;
    }

    /**
     * What was left out while reading, as a count for each kind of problem.
     * Complete only once the ledgers concerned have been read.
     *
     * @return array<string, int>
     */
    public function problems(): array
    {
        return $this->problems;
    }

    private function readLinks(): void
    {
        if ($this->photosByArtwork !== null) {
            return;
        }

        $artworks = $this->artworks();
        $photographs = $this->photographs();
        $byArtwork = [];
        $byPhoto = [];

        foreach (LedgerFile::rows($this->root.'/'.self::LINK_LEDGER, ['photo_id', 'artwork_id']) as $row) {
            $photoId = strtoupper($row['photo_id']);
            $artworkId = strtoupper($row['artwork_id']);

            if (! isset($photographs[$photoId]) || ! isset($artworks[$artworkId])) {
                $this->problem('links to a piece or photograph the ledgers do not list');

                continue;
            }

            if (in_array($photoId, $byArtwork[$artworkId] ?? [], true)) {
                continue;
            }

            $byArtwork[$artworkId][] = $photoId;
            $byPhoto[$photoId][] = $artworkId;
        }

        $this->photosByArtwork = $byArtwork;
        $this->artworksByPhoto = $byPhoto;
    }

    private function problem(string $kind): void
    {
        $this->problems[$kind] = ($this->problems[$kind] ?? 0) + 1;
    }
}
