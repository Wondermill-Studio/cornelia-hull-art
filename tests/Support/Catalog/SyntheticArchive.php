<?php

namespace Tests\Support\Catalog;

use App\Demo\SamplePainter;
use RuntimeException;

/**
 * A tiny made-up artwork archive in a temporary folder, in the shape of the
 * owner's real one (docs/catalog-assessment.md): a Catalog folder with the
 * three CSV ledgers (UTF-8 with a byte-order mark, quoted fields,
 * semicolon-separated tags, paths relative to the archive) and image files
 * painted in code. Never real artwork, titles or ledger rows: the
 * repository is public.
 *
 * Describe pieces with piece() and photographs with photo(), then call
 * write(). cleanUp() removes the folder.
 */
final class SyntheticArchive
{
    public readonly string $root;

    /** @var list<array<string, string>> */
    private array $artworks = [];

    /** @var list<array<string, string>> */
    private array $photos = [];

    /** @var list<array{string, string}> */
    private array $links = [];

    public function __construct(private readonly ?SamplePainter $painter = null)
    {
        $this->root = sys_get_temp_dir().'/synthetic-archive-'.bin2hex(random_bytes(6));

        if (! mkdir($this->root.'/Catalog', 0700, true)) {
            throw new RuntimeException('Could not make a folder for the made-up archive.');
        }
    }

    /**
     * @param  array<string, string>  $columns  Any other ledger columns.
     */
    public function piece(string $id, string $title, string $category, string $preferred = '', array $columns = []): self
    {
        $this->artworks[] = [
            'artwork_id' => $id,
            'title' => $title,
            'title_status' => 'proposed',
            'title_source' => 'Made-up review',
            'category' => $category,
            'medium' => '',
            'support' => '',
            'subject_tags' => '',
            'palette_tags' => '',
            'dimensions' => '',
            'artwork_date' => '',
            'legacy_sku' => '',
            'preferred_photo_id' => $preferred,
            'potential_duplicate_ids' => '',
            'identity_status' => 'provisional',
            'notes' => '',
            ...$columns,
        ];

        return $this;
    }

    /**
     * A photograph of one or more pieces. With a painter the file is a
     * real picture of the given size; without, a few bytes that are not an
     * image. The ledger's checksum is the file's own unless `sha256` says
     * otherwise.
     *
     * @param  string|list<string>  $shows  The piece or pieces it shows.
     * @param  array<string, string>  $columns  Any other ledger columns; `file` => 'none' writes no file.
     */
    public function photo(
        string $id,
        string|array $shows,
        string $view = 'front',
        int $width = 900,
        int $height = 700,
        string $classification = 'Needs-Refinement',
        string $format = 'jpeg',
        array $columns = [],
    ): self {
        $extension = $columns['extension'] ?? ($format === 'png' ? '.png' : '.jpg');
        $path = $columns['current_path'] ?? $classification.'/'.strtolower($id).'__'.$view.$extension;
        $file = $this->root.'/'.$path;
        $sha256 = '';
        $bytes = 0;

        if (($columns['file'] ?? '') !== 'none') {
            if (! is_dir(dirname($file))) {
                mkdir(dirname($file), 0700, true);
            }

            if ($this->painter !== null && in_array($format, ['jpeg', 'png'], true)) {
                $painted = $this->painter->paint('synthetic-'.$id, $width, $height, $format);
                rename($painted, $file);
            } else {
                file_put_contents($file, $format === 'psd' ? '8BPS'.str_repeat("\0", 64) : 'not an image '.$id);
            }

            $sha256 = (string) hash_file('sha256', $file);
            $bytes = (int) filesize($file);
        }

        unset($columns['file']);

        $this->photos[] = [
            'file_id' => 'FILE-'.substr($id, 4),
            'photo_id' => $id,
            'original_path' => 'Unsorted/'.basename($path),
            'current_path' => $path,
            'bytes' => (string) $bytes,
            'extension' => $extension,
            'file_modified_utc' => '',
            'sha256' => $sha256,
            'width' => (string) $width,
            'height' => (string) $height,
            'exif_orientation' => '',
            'capture_datetime' => '',
            'metadata_error' => '',
            'classification' => $classification,
            'quality_notes' => 'Made up, with a comma, and "quotes".',
            'view' => $view,
            'replacement_photo_id' => '',
            'display_limit' => '',
            'review_status' => 'batch reviewed',
            'batch_id' => '',
            'exact_duplicate_group' => '',
            'proposed_path' => '',
            'move_status' => '',
            ...$columns,
        ];

        foreach ((array) $shows as $artworkId) {
            $this->links[] = [$id, $artworkId];
        }

        return $this;
    }

    public function write(): self
    {
        $this->ledger('art-catalog.csv', $this->artworks, array_keys($this->artworks[0] ?? ['artwork_id' => '', 'title' => '', 'category' => '']));
        $this->ledger('photo-ledger.csv', $this->photos, array_keys($this->photos[0] ?? ['photo_id' => '', 'current_path' => '', 'classification' => '']));
        $this->ledger(
            'photo-artwork-links.csv',
            array_map(fn (array $link): array => ['photo_id' => $link[0], 'artwork_id' => $link[1], 'relationship' => 'depicts', 'confidence' => 'high', 'basis' => 'Made up', 'batch_id' => ''], $this->links),
            ['photo_id', 'artwork_id', 'relationship', 'confidence', 'basis', 'batch_id'],
        );

        return $this;
    }

    /** Every file under the archive with its checksum, to show nothing in it changed. */
    public function fingerprint(): string
    {
        $entries = [];

        foreach ($this->files($this->root) as $file) {
            $entries[] = substr($file, strlen($this->root)).' '.hash_file('sha256', $file).' '.filemtime($file);
        }

        sort($entries);

        return hash('sha256', implode("\n", $entries));
    }

    public function cleanUp(): void
    {
        foreach (array_reverse($this->files($this->root, directories: true)) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }

        @rmdir($this->root);
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @param  list<string>  $header
     */
    private function ledger(string $name, array $rows, array $header): void
    {
        $quote = fn (string $value): string => '"'.str_replace('"', '""', $value).'"';
        $lines = [implode(',', array_map($quote, $header))];

        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(fn (string $column): string => $quote($row[$column] ?? ''), $header));
        }

        file_put_contents($this->root.'/Catalog/'.$name, "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n");
    }

    /**
     * @return list<string>
     */
    private function files(string $directory, bool $directories = false): array
    {
        $found = [];

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.'/'.$entry;

            if (is_dir($path)) {
                if ($directories) {
                    $found[] = $path;
                }

                $found = [...$found, ...$this->files($path, $directories)];
            } else {
                $found[] = $path;
            }
        }

        return $found;
    }
}
