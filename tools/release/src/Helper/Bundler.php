<?php

declare(strict_types=1);

namespace Release\Helper;

use RuntimeException;

/**
 * Builds the host-side helper: one PHP file with no dependencies,
 * carrying the parts of this tool that run on the host (Core, Host,
 * Operation, Backup, Remote, and the inspector with its package policy)
 * and the two host templates. The host has PHP and nothing else of ours.
 *
 * The file is made the same, byte for byte, from the same sources: files
 * in a fixed order, nothing of the time or the machine. Its first act is
 * to compare its own SHA-256 with the one it was invoked with, and to
 * refuse to run on a mismatch: a copy cut short or changed in transit
 * never runs. The local side names the digest it built, so the file that
 * runs is the file that was built.
 */
final class Bundler
{
    /** Folders of src/ carried whole. */
    private const array FOLDERS = ['Core', 'Operation', 'Host', 'Backup', 'Remote'];

    /** Single files carried from elsewhere in src/. */
    private const array FILES = ['Version.php', 'Artifact/Inspection.php', 'Artifact/Inspector.php', 'Artifact/PackagePolicy.php', 'Artifact/Packager.php'];

    private const array TEMPLATES = ['front-controller.php', 'cron.php'];

    public const int REFUSED_EXIT = 97;

    public function __construct(private readonly string $toolRoot) {}

    /** @return array{source: string, sha256: string} */
    public function build(): array
    {
        $source = "<?php\n\ndeclare(strict_types=1);\n\n"
            ."// CorneliaHull.com release helper (tools/release, built by src/Helper/Bundler.php).\n"
            ."// Uploaded for each operation and run as: php helper.php <its SHA-256> <command> <base64 JSON>.\n"
            ."// Generated: do not edit.\n";

        foreach ($this->files() as $relative) {
            $source .= "\n// ---- src/".$relative." ----\n".$this->wrap($relative);
        }

        $templates = [];

        foreach (self::TEMPLATES as $name) {
            $templates[$name] = $this->read('host/'.$name);
        }

        $source .= "\n// ---- the entry ----\nnamespace {\n"
            ."    if (PHP_SAPI !== 'cli') {\n        exit(".self::REFUSED_EXIT.");\n    }\n\n"
            ."    \$__digest = hash_file('sha256', __FILE__);\n\n"
            ."    if (! is_string(\$argv[1] ?? null) || ! hash_equals((string) \$__digest, strtolower(\$argv[1]))) {\n"
            ."        fwrite(STDERR, 'release helper: this file\\'s SHA-256 is '.\$__digest.', not the one it was invoked with. It was changed or cut short in transit; refusing to run.'.\"\\n\");\n"
            .'        exit('.self::REFUSED_EXIT.");\n    }\n\n"
            .'    \\Release\\Host\\Templates::$embedded = '.var_export($templates, true).";\n\n"
            ."    exit(\\Release\\Remote\\Main::run(array_slice(\$argv, 2)));\n}\n";

        return ['source' => $source, 'sha256' => hash('sha256', $source)];
    }

    /** Writes the helper to $file (mode 0600) and returns its SHA-256. */
    public function write(string $file): string
    {
        $helper = $this->build();
        $partial = $file.'.partial';

        if (file_put_contents($partial, $helper['source']) !== strlen($helper['source']) || ! chmod($partial, 0600) || ! rename($partial, $file)) {
            @unlink($partial);

            throw new RuntimeException('Could not write the helper to '.$file);
        }

        return $helper['sha256'];
    }

    /** @return list<string> paths under src/, in the bundle's order */
    private function files(): array
    {
        $files = self::FILES;

        foreach (self::FOLDERS as $folder) {
            $found = glob($this->toolRoot.'/src/'.$folder.'/*.php') ?: [];
            sort($found, SORT_STRING);

            foreach ($found as $file) {
                $files[] = $folder.'/'.basename($file);
            }
        }

        return $files;
    }

    /** A file's code as one braced namespace block. */
    private function wrap(string $relative): string
    {
        $code = $this->read('src/'.$relative);
        $code = preg_replace('/^<\?php\s*/', '', $code, 1, $opened);
        $code = preg_replace('/^declare\(strict_types=1\);\s*/', '', (string) $code, 1, $declared);
        $code = preg_replace('/^namespace ([A-Za-z\\\\]+);$/m', 'namespace $1 {', (string) $code, 1, $named);

        if ($opened !== 1 || $declared !== 1 || $named !== 1 || str_contains((string) $code, '?>')) {
            throw new RuntimeException('src/'.$relative.' is not shaped as the helper expects (<?php, strict types, one namespace, no closing tag).');
        }

        return rtrim((string) $code)."\n}\n";
    }

    private function read(string $relative): string
    {
        $contents = @file_get_contents($this->toolRoot.'/'.$relative);

        if ($contents === false) {
            throw new RuntimeException('Missing '.$relative);
        }

        return $contents;
    }
}
