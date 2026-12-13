<?php

namespace App\Atelier;

use App\Catalog\Archive\CheckedPhotoFile;
use App\Catalog\Archive\PhotoFileCheck;
use App\Catalog\Archive\PhotoFileRefused;
use Closure;
use stdClass;

/**
 * Reads a package folder of the format `atelier-catalog-sync`, version 1
 * (docs/plans/atelier-catalog-sync.md, section 2), and checks everything
 * that can be checked from the package alone: the folder holds exactly
 * `catalog.json` and the listed photos and no link; every key is there and
 * no other; every value is of its kind and length; nothing appears twice
 * where it must not; and every photo file has its size and fingerprint, is
 * the kind it says, and is a whole picture the site accepts
 * (PhotoFileCheck, the check an upload passes).
 *
 * It only reads. Any fault refuses the whole package, with every fault it
 * found (up to MAX_PROBLEMS), so that nothing is ever written from a
 * package that is partly wrong. What only the website can know (its
 * collections and subjects, earlier packages) is CatalogImport's to check.
 */
final class PackageReader
{
    public const FORMAT = 'atelier-catalog-sync';

    public const VERSION = 1;

    /** How many faults are listed before it stops looking. */
    public const MAX_PROBLEMS = 40;

    /** Far above any real catalog; a file larger than this is not read. */
    private const CATALOG_MAX_BYTES = 32 * 1024 * 1024;

    private const ID = '/\A[0-9a-f]{32}\z/';

    private const SHA256 = '/\A[0-9a-f]{64}\z/';

    private const EXTENSIONS = ['jpg', 'png', 'webp'];

    /** Control characters other than a tab and a line feed. */
    private const CONTROL = '/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}-\x{009F}]/u';

    private const ENDS = '/\A[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+\z/u';

    /** @var list<string> */
    private array $problems = [];

    public function __construct(private readonly PhotoFileCheck $files) {}

    /**
     * @param  (Closure(int, int): void)|null  $progress  Told after each photo file is checked: how many so far, of how many.
     *
     * @throws PackageRefused
     */
    public function read(string $folder, ?Closure $progress = null): Package
    {
        $this->problems = [];
        $folder = rtrim($folder, '/');

        if ($folder === '' || is_link($folder) || ! is_dir($folder)) {
            throw new PackageRefused(['The package folder is not there, or is a link.']);
        }

        $catalog = $folder.'/catalog.json';

        foreach ($this->entries($folder) as $entry) {
            if ($entry !== 'catalog.json' && $entry !== 'photos') {
                $this->problem('A file that does not belong in the package: '.self::show($entry));
            }
        }

        if (is_link($catalog)) {
            throw new PackageRefused(['catalog.json is a link.', ...$this->problems]);
        }

        if (! is_file($catalog) || ! is_readable($catalog)) {
            throw new PackageRefused(['There is no catalog.json.', ...$this->problems]);
        }

        if ((int) filesize($catalog) > self::CATALOG_MAX_BYTES) {
            throw new PackageRefused(['catalog.json is larger than any catalog could be.']);
        }

        $raw = (string) file_get_contents($catalog);
        $data = $this->decode($raw);
        $pieces = [];
        $made = null;
        $id = null;
        $practice = null;

        if ($data !== null) {
            $this->keys($data, ['format', 'version', 'package', 'made_at', 'kind', 'practice', 'pieces'], 'catalog.json');

            if (($data->format ?? null) !== self::FORMAT) {
                $this->problem('`format` is not "'.self::FORMAT.'".');
            }

            if (($data->version ?? null) !== self::VERSION) {
                $this->problem('`version` is not '.self::VERSION.': this site reads version '.self::VERSION.' only.');
            }

            if (($data->kind ?? null) !== 'full') {
                $this->problem('`kind` is not "full", the only kind version '.self::VERSION.' has.');
            }

            $id = $data->package ?? null;

            if (! is_string($id) || preg_match(self::ID, $id) !== 1) {
                $this->problem('`package` is not 32 lowercase hexadecimal digits.');
                $id = null;
            }

            $made = $data->made_at ?? null;

            if (! is_string($made) || ! self::isTime($made)) {
                $this->problem('`made_at` is not a time that exists, written as YYYY-MM-DDTHH:MM:SSZ.');
                $made = null;
            }

            $practice = $data->practice ?? null;

            if (! is_bool($practice)) {
                $this->problem('`practice` is not true or false.');
                $practice = null;
            }

            if (! is_array($data->pieces ?? null) || ! array_is_list($data->pieces)) {
                $this->problem('`pieces` is not a list.');
            } else {
                $pieces = $this->pieces($data->pieces);
            }
        }

        // The photo files are looked at only once the list is sound: a
        // faulty list cannot say which files should be there.
        $checked = $this->problems === [] ? $this->photoFiles($folder, $pieces, $progress) : [];

        if ($this->problems !== [] || $id === null || $made === null || $practice === null) {
            throw new PackageRefused($this->problems);
        }

        return new Package(
            id: $id,
            madeAt: $made,
            practice: $practice,
            catalogJson: $raw,
            catalogSha256: hash('sha256', $raw),
            pieces: $pieces,
            files: $checked,
        );
    }

    private function decode(string $raw): ?stdClass
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $this->problem('catalog.json starts with a byte-order mark.');

            return null;
        }

        if (! mb_check_encoding($raw, 'UTF-8')) {
            $this->problem('catalog.json is not UTF-8.');

            return null;
        }

        $data = json_decode($raw, false, 32, JSON_BIGINT_AS_STRING);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->problem('catalog.json is not JSON ('.json_last_error_msg().').');

            return null;
        }

        if (! $data instanceof stdClass) {
            $this->problem('catalog.json does not hold one object.');

            return null;
        }

        return $data;
    }

    /**
     * @param  list<mixed>  $rows
     * @return list<PackagePiece>
     */
    private function pieces(array $rows): array
    {
        $pieces = [];
        $ids = [];
        $numbers = [];
        /** @var array<string, array{0: string, 1: int}> $filesSeen */
        $filesSeen = [];

        foreach ($rows as $index => $row) {
            if ($this->full()) {
                break;
            }

            $where = 'Piece '.($index + 1);

            if (! $row instanceof stdClass) {
                $this->problem("{$where} is not an object.");

                continue;
            }

            $number = $row->number ?? null;

            if (is_string($number) && preg_match('/\AART-\d{4,}\z/', $number) === 1) {
                $where = $number;
            } else {
                $this->problem("{$where}: `number` is not ART- and at least four digits.");
                $number = null;
            }

            $before = count($this->problems);
            $this->keys($row, ['id', 'number', 'title', 'collection', 'subjects', 'medium', 'support', 'dimensions', 'date', 'summary', 'description', 'photos'], $where);

            $id = $row->id ?? null;

            if (! is_string($id) || preg_match(self::ID, $id) !== 1) {
                $this->problem("{$where}: `id` is not 32 lowercase hexadecimal digits.");
                $id = null;
            } elseif (isset($ids[$id])) {
                $this->problem("{$where}: its `id` is also that of {$ids[$id]}.");
            } else {
                $ids[$id] = $where;
            }

            if ($number !== null) {
                if (isset($numbers[$number])) {
                    $this->problem("{$where}: this number appears twice.");
                }

                $numbers[$number] = true;
            }

            $title = $this->text($row->title ?? null, "{$where}: `title`", 160, oneLine: true, nullable: false);
            $collection = $this->text($row->collection ?? null, "{$where}: `collection`", 190, oneLine: true, nullable: false);
            $subjects = $this->subjects($row->subjects ?? null, $where);
            $medium = $this->text($row->medium ?? null, "{$where}: `medium`", 120, oneLine: true);
            $support = $this->text($row->support ?? null, "{$where}: `support`", 120, oneLine: true);
            $dimensions = $this->text($row->dimensions ?? null, "{$where}: `dimensions`", 120, oneLine: true);
            $date = $this->text($row->date ?? null, "{$where}: `date`", 40, oneLine: true);
            $summary = $this->text($row->summary ?? null, "{$where}: `summary`", 300);
            $description = $this->text($row->description ?? null, "{$where}: `description`", 5000);
            $photos = $this->photos($row->photos ?? null, $where, $filesSeen);

            if (count($this->problems) > $before || $id === null || $number === null || $title === null || $collection === null) {
                continue;
            }

            $pieces[] = new PackagePiece($id, $number, $title, $collection, $subjects, $medium, $support, $dimensions, $date, $summary, $description, $photos);
        }

        return $pieces;
    }

    /**
     * @return list<string>
     */
    private function subjects(mixed $value, string $where): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->problem("{$where}: `subjects` is not a list.");

            return [];
        }

        $subjects = [];

        foreach ($value as $subject) {
            $subject = $this->text($subject, "{$where}: a subject", 190, oneLine: true, nullable: false);

            if ($subject === null) {
                continue;
            }

            if (in_array($subject, $subjects, true)) {
                $this->problem("{$where}: the subject \"".self::show($subject).'" is listed twice.');

                continue;
            }

            $subjects[] = $subject;
        }

        return $subjects;
    }

    /**
     * @param  array<string, array{0: string, 1: int}>  $filesSeen  By fingerprint, the type and size the package gave it so far.
     * @return list<PackagePhoto>
     */
    private function photos(mixed $value, string $piece, array &$filesSeen): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->problem("{$piece}: `photos` is not a list.");

            return [];
        }

        if (count($value) < 1 || count($value) > 60) {
            $this->problem("{$piece}: it has ".count($value).' photos; a piece has 1 to 60.');

            return [];
        }

        $photos = [];
        $ids = [];
        $numbers = [];
        $files = [];

        foreach ($value as $index => $row) {
            $where = "{$piece}, photo ".($index + 1);

            if (! $row instanceof stdClass) {
                $this->problem("{$where} is not an object.");

                continue;
            }

            $number = $row->number ?? null;

            if (is_string($number) && preg_match('/\AIMG-\d{4,}\z/', $number) === 1) {
                $where = "{$piece}, {$number}";
            } else {
                $this->problem("{$where}: `number` is not IMG- and at least four digits.");
                $number = null;
            }

            $before = count($this->problems);
            $this->keys($row, ['id', 'number', 'sha256', 'ext', 'bytes', 'alt_text', 'caption'], $where);

            $id = $row->id ?? null;

            if (! is_string($id) || preg_match(self::ID, $id) !== 1) {
                $this->problem("{$where}: `id` is not 32 lowercase hexadecimal digits.");
                $id = null;
            } elseif (isset($ids[$id])) {
                $this->problem("{$where}: this photo `id` appears twice in the piece.");
            } else {
                $ids[$id] = true;
            }

            if ($number !== null) {
                if (isset($numbers[$number])) {
                    $this->problem("{$where}: this photo number appears twice in the piece.");
                }

                $numbers[$number] = true;
            }

            $sha256 = $row->sha256 ?? null;
            $ext = $row->ext ?? null;
            $bytes = $row->bytes ?? null;

            if (! is_string($sha256) || preg_match(self::SHA256, $sha256) !== 1) {
                $this->problem("{$where}: `sha256` is not 64 lowercase hexadecimal digits.");
                $sha256 = null;
            }

            if (! is_string($ext) || ! in_array($ext, self::EXTENSIONS, true)) {
                $this->problem("{$where}: `ext` is not jpg, png or webp.");
                $ext = null;
            }

            if (! is_int($bytes) || $bytes < 1) {
                $this->problem("{$where}: `bytes` is not a whole number above zero.");
                $bytes = null;
            }

            if ($sha256 !== null && $ext !== null && $bytes !== null) {
                if (isset($files[$sha256])) {
                    $this->problem("{$where}: the same file is on this piece twice.");
                }

                $files[$sha256] = true;

                if (isset($filesSeen[$sha256]) && $filesSeen[$sha256] !== [$ext, $bytes]) {
                    $this->problem("{$where}: its fingerprint has another type or size elsewhere in the package.");
                }

                $filesSeen[$sha256] ??= [$ext, $bytes];
            }

            $alt = $this->text($row->alt_text ?? null, "{$where}: `alt_text`", 1000, nullable: false);
            $caption = $this->text($row->caption ?? null, "{$where}: `caption`", 200, oneLine: true);

            if (count($this->problems) > $before || $id === null || $number === null || $sha256 === null || $ext === null || $bytes === null || $alt === null) {
                continue;
            }

            $photos[] = new PackagePhoto($id, $number, $sha256, $ext, $bytes, $alt, $caption);
        }

        return $photos;
    }

    /**
     * Every file in `photos` is one that is listed, and every listed one
     * is there, whole and what the list says.
     *
     * @param  list<PackagePiece>  $pieces
     * @param  (Closure(int, int): void)|null  $progress
     * @return array<string, CheckedPhotoFile>
     */
    private function photoFiles(string $folder, array $pieces, ?Closure $progress): array
    {
        $photos = $folder.'/photos';

        /** @var array<string, PackagePhoto> $expected */
        $expected = [];

        foreach ($pieces as $piece) {
            foreach ($piece->photos as $photo) {
                $expected[$photo->fileName()] ??= $photo;
            }
        }

        if (is_link($photos)) {
            $this->problem('The photos folder is a link.');

            return [];
        }

        if (! is_dir($photos)) {
            if ($expected !== []) {
                $this->problem('There is no photos folder.');
            }

            return [];
        }

        foreach ($this->entries($photos) as $entry) {
            if (! isset($expected[$entry])) {
                $this->problem('A file in photos that is not listed: '.self::show($entry));
            }
        }

        $checked = [];
        $done = 0;

        foreach ($expected as $name => $photo) {
            if ($this->full()) {
                break;
            }

            $path = $photos.'/'.$name;
            $done++;

            if (is_link($path)) {
                $this->problem("{$photo->number}: its file is a link.");
            } elseif (! is_file($path)) {
                $this->problem("{$photo->number}: its file is not in the package ({$name}).");
            } elseif ((int) filesize($path) !== $photo->bytes) {
                $this->problem("{$photo->number}: its file has another size than the list says.");
            } else {
                try {
                    $file = $this->files->inspect($path, $photo->sha256);

                    if ($file->extension !== $photo->ext) {
                        $this->problem("{$photo->number}: listed as {$photo->ext}, but the file is a {$file->kind}.");
                    } else {
                        $checked[$photo->sha256] = $file;
                    }
                } catch (PhotoFileRefused $refused) {
                    $this->problem("{$photo->number}: ".self::refusal($refused->reason));
                }
            }

            if ($progress !== null) {
                $progress($done, count($expected));
            }
        }

        return $checked;
    }

    private static function refusal(string $reason): string
    {
        return match ($reason) {
            'missing' => 'its file cannot be read.',
            'too_large' => 'its file is larger than the site accepts.',
            'checksum_mismatch' => 'its file does not have the fingerprint the list gives.',
            'wrong_kind' => 'its file is not a JPEG, PNG or WebP.',
            'too_many_pixels' => 'it has more pixels than the site accepts.',
            'too_long' => 'its longest side is longer than the site accepts.',
            default => 'its file is not a whole picture that can be read.',
        };
    }

    /**
     * A text, trimmed: null when it is null and may be. A fault is noted
     * and null returned.
     */
    private function text(mixed $value, string $where, int $max, bool $oneLine = false, bool $nullable = true): ?string
    {
        if ($value === null) {
            if (! $nullable) {
                $this->problem("{$where} is missing or null.");
            }

            return null;
        }

        if (! is_string($value)) {
            $this->problem("{$where} is not a text.");

            return null;
        }

        if (preg_match(self::CONTROL, $value) === 1) {
            $this->problem("{$where} has a control character in it (a Windows line break, or a badly converted sign).");

            return null;
        }

        if ($oneLine && str_contains($value, "\n")) {
            $this->problem("{$where} has a line break; it must be one line.");

            return null;
        }

        $value = (string) preg_replace(self::ENDS, '', $value);

        if ($value === '') {
            $this->problem("{$where} is an empty text; a value that is empty must be null.");

            return null;
        }

        if (mb_strlen($value, 'UTF-8') > $max) {
            $this->problem("{$where} is longer than {$max} characters.");

            return null;
        }

        return $value;
    }

    /**
     * @param  list<string>  $expected
     */
    private function keys(stdClass $object, array $expected, string $where): void
    {
        $present = array_map(strval(...), array_keys(get_object_vars($object)));

        foreach (array_diff($present, $expected) as $unknown) {
            $this->problem("{$where}: an unknown key, `".self::show($unknown).'`.');
        }

        foreach (array_diff($expected, $present) as $missing) {
            $this->problem("{$where}: the key `{$missing}` is missing. A value that is empty is null, but its key is there.");
        }
    }

    /**
     * @return list<string>
     */
    private function entries(string $folder): array
    {
        $entries = scandir($folder);

        return $entries === false ? [] : array_values(array_diff($entries, ['.', '..']));
    }

    private static function isTime(string $value): bool
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})Z\z/', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60;
    }

    /** A name from the package, made safe and short enough to print. */
    private static function show(string $value): string
    {
        return mb_substr((string) preg_replace('/[^\x20-\x7E]/', '?', $value), 0, 80);
    }

    private function problem(string $problem): void
    {
        if (count($this->problems) < self::MAX_PROBLEMS) {
            $this->problems[] = $problem;
        } elseif (count($this->problems) === self::MAX_PROBLEMS) {
            $this->problems[] = 'And more: only the first '.self::MAX_PROBLEMS.' are listed.';
        }
    }

    private function full(): bool
    {
        return count($this->problems) > self::MAX_PROBLEMS;
    }
}
