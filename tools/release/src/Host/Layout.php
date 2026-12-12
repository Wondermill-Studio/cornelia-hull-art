<?php

declare(strict_types=1);

namespace Release\Host;

use RuntimeException;

/**
 * Where a hosted target keeps things (D-285, the hosting report's layout):
 *
 *   <root>/                 private: 0711, passed through, never listed
 *     releases/<name>/      each release, unpacked; never changed after
 *     shared/.env           the target's settings (0600)
 *     shared/storage/       photographs, logs, sessions, the maintenance file
 *     shared/locks/         gate.lock (requests and cron: shared; deploy: exclusive),
 *                           deploy.lock, cron.lock
 *     shared/journal/       the operation journal
 *     incoming/             archives being received
 *     current               one line: the active release's name
 *   <public>/               the website's folder: fixed, never replaced whole
 *     index.php             the front controller (host/front-controller.php)
 *     build/assets/…        hashed assets, added to and never removed by a deploy
 *     storage               a link to shared/storage/app/public, made once with ln -s
 */
final readonly class Layout
{
    public const string RELEASE_NAME = '/^\d{8}T\d{6}Z-[0-9a-f]{12}$/';

    /** A plain absolute path: letters, digits, ".", "_", "-" and "/", no empty, "." or ".." part, no trailing "/". */
    public const string PLAIN_PATH = '#^(/(?!\.\.?(/|$))[A-Za-z0-9._-]+)+$#';

    /**
     * Refuses folders that are not plain absolute paths, that sit one
     * inside the other (the private folder must never be served, and the
     * website's folder must not be inside the private one), or a private
     * folder inside any website folder (public_html).
     */
    public function __construct(public string $root, public string $public)
    {
        foreach ([$root, $public] as $path) {
            if (preg_match(self::PLAIN_PATH, $path) !== 1) {
                throw new RuntimeException('A target\'s folders are plain absolute paths (letters, digits, ".", "_", "-"; no ".." or "." parts, no trailing "/"): '.$path);
            }
        }

        if ($root === $public || str_starts_with($root.'/', $public.'/') || str_starts_with($public.'/', $root.'/')) {
            throw new RuntimeException('The private folder and the website\'s folder must not be the same or one inside the other: '.$root.', '.$public);
        }

        if (preg_match('#/public_html(/|$)#', $root) === 1) {
            throw new RuntimeException('The private folder must not be inside a website folder (public_html): '.$root);
        }
    }

    /** The host name the website folder belongs to on Hostinger (…/domains/<host>/public_html), or null. */
    public function websiteHost(): ?string
    {
        return preg_match('#/domains/([a-z0-9.-]+)/public_html$#', $this->public, $match) === 1 ? $match[1] : null;
    }

    public function release(string $name): string
    {
        if (preg_match(self::RELEASE_NAME, $name) !== 1) {
            throw new RuntimeException('Not a release name: '.$name);
        }

        return $this->root.'/releases/'.$name;
    }

    public function pointer(): string
    {
        return $this->root.'/current';
    }

    public function env(): string
    {
        return $this->root.'/shared/.env';
    }

    public function storage(): string
    {
        return $this->root.'/shared/storage';
    }

    public function lock(string $name): string
    {
        return $this->root.'/shared/locks/'.$name.'.lock';
    }

    public function journal(): string
    {
        return $this->root.'/shared/journal/operations.jsonl';
    }

    /** Laravel's maintenance file in the shared storage: the gate is closed while it exists. */
    public function gateClosed(): bool
    {
        return is_file($this->storage().'/framework/down');
    }
}
