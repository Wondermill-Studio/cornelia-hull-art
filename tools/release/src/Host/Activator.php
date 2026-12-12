<?php

declare(strict_types=1);

namespace Release\Host;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Makes an unpacked release ready to serve, and then serves it.
 *
 * prepare(): the target's settings copied in from shared/.env (0600; the
 * copy is made again at every activation, a rollback included, so a
 * release never runs on settings older than the target's), then Laravel's
 * caches built against the shared storage. Nothing the site serves
 * changes.
 *
 * publish(): the release's public files copied into the website's fixed
 * folder before the switch, so pages of either release find their
 * assets. Hashed assets (build/assets/) are only ever added: an existing
 * one must already be identical. Other files (icons, themes, .htaccess)
 * are replaced one by one, each in a single rename. Nothing is ever
 * deleted, and the front controller, the storage link and Vite's `hot`
 * file are never touched.
 *
 * The folder's .htaccess holds the target's own lines (on staging, the
 * password and the one address let through for Stripe's messages, which
 * hPanel's own tool may also write) above a marker line, and the
 * release's rules below it. A deploy replaces only what is below the
 * marker. A .htaccess without the marker is refused, not guessed at, and
 * so is one with lines below the marker that are no release's rules
 * (assertRulesKept): they would be lost.
 *
 * switchTo(): the pointer. That is the moment the site changes.
 */
final readonly class Activator
{
    private const array NEVER_PUBLISHED = ['index.php', 'storage', 'hot', '.htaccess'];

    public const string RULES_MARKER = '# ---- CorneliaHull.com release rules below: replaced by each deploy; the target\'s own lines go above ----';

    public function __construct(private Layout $layout, private Php $php) {}

    public function prepare(string $release): void
    {
        $directory = $this->layout->release($release);

        if (! is_file($this->layout->env())) {
            throw new RuntimeException('The target has no shared/.env.');
        }

        $copy = $directory.'/.env';
        $partial = $copy.'.partial-'.bin2hex(random_bytes(4));

        if (! copy($this->layout->env(), $partial) || ! chmod($partial, 0600) || ! rename($partial, $copy)) {
            @unlink($partial);

            throw new RuntimeException('Could not copy the target\'s settings into the release.');
        }

        $this->php->artisan($this->layout, $release, ['optimize']);
    }

    /** @return array{added: int, replaced: int, unchanged: int} */
    public function publish(string $release): array
    {
        $from = $this->layout->release($release).'/public';
        $counts = ['added' => 0, 'replaced' => 0, 'unchanged' => 0];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $relative = substr($file->getPathname(), strlen($from) + 1);

            if (in_array(explode('/', $relative)[0], self::NEVER_PUBLISHED, true)) {
                continue;
            }

            if ($file->isLink()) {
                throw new RuntimeException('A link in the release\'s public folder: '.$relative);
            }

            $target = $this->layout->public.'/'.$relative;

            if ($file->isDir()) {
                if (! is_dir($target) && ! mkdir($target, 0755) && ! is_dir($target)) {
                    throw new RuntimeException('Cannot make '.$target);
                }

                continue;
            }

            $outcome = $this->place($file->getPathname(), $target, str_starts_with($relative, 'build/assets/'));
            $counts[$outcome]++;
        }

        if (is_file($from.'/.htaccess')) {
            $counts[$this->publishRules($from.'/.htaccess')]++;
        }

        return $counts;
    }

    /** @return 'added'|'replaced'|'unchanged' */
    private function publishRules(string $rules): string
    {
        $target = $this->layout->public.'/.htaccess';
        $own = '';

        if (is_file($target)) {
            $this->assertRulesKept();
            $current = (string) file_get_contents($target);
            $own = substr($current, 0, (int) strpos($current, self::RULES_MARKER));
        }

        $composed = $this->layout->root.'/incoming/.htaccess.composed';
        file_put_contents($composed, $own.self::RULES_MARKER."\n".file_get_contents($rules));

        try {
            return $this->place($composed, $target, false);
        } finally {
            @unlink($composed);
        }
    }

    /**
     * Refuses a website .htaccess whose lines below the marker are not
     * exactly the rules of a release kept on the target (or nothing, as
     * the installation leaves it): anything else there (hPanel's password
     * lines appended after the installation, say) would be dropped by the
     * next publish. Changes nothing.
     */
    public function assertRulesKept(): void
    {
        $file = $this->layout->public.'/.htaccess';

        if (! is_file($file)) {
            return;
        }

        $current = (string) file_get_contents($file);
        $at = strpos($current, self::RULES_MARKER);

        if ($at === false) {
            throw new RuntimeException('The website folder\'s .htaccess has no release marker. Put the target\'s own lines above this line and remove any old application rules: '.self::RULES_MARKER);
        }

        $below = substr($current, $at + strlen(self::RULES_MARKER));
        $below = str_starts_with($below, "\n") ? substr($below, 1) : $below;

        if ($below === '') {
            return;
        }

        foreach (glob($this->layout->root.'/releases/*/public/.htaccess') ?: [] as $rules) {
            if (preg_match(Layout::RELEASE_NAME, basename(dirname($rules, 2))) === 1 && file_get_contents($rules) === $below) {
                return;
            }
        }

        throw new RuntimeException('The website folder\'s .htaccess has lines below the release marker that are not a release\'s rules '
            .'(hPanel\'s password protection, changed after the installation, may have added them there). A deploy would drop them, so nothing was changed. '
            .'Move the target\'s own lines above the marker line, leaving below it only what the last deploy put there.');
    }

    public function switchTo(string $release): void
    {
        (new Pointer($this->layout))->switchTo($release);
    }

    /** @return 'added'|'replaced'|'unchanged' */
    private function place(string $source, string $target, bool $hashed): string
    {
        if (is_file($target)) {
            if (hash_file('sha256', $target) === hash_file('sha256', $source)) {
                return 'unchanged';
            }

            if ($hashed) {
                throw new RuntimeException('A hashed asset of the same name but other contents is already published: '.$target);
            }
        }

        $partial = $target.'.partial-'.bin2hex(random_bytes(4));

        if (! copy($source, $partial) || ! chmod($partial, 0644)) {
            @unlink($partial);

            throw new RuntimeException('Could not copy '.$target);
        }

        $existed = is_file($target);

        if (! rename($partial, $target)) {
            @unlink($partial);

            throw new RuntimeException('Could not put '.$target.' in place.');
        }

        return $existed ? 'replaced' : 'added';
    }
}
