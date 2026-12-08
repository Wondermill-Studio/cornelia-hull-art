<?php

namespace Tests\Support\Site;

/**
 * A page's HTML without the addresses of the site's own compiled files.
 *
 * The tests of the public pages look for "/studio" to prove that no studio
 * address, link or value reaches a visitor. The build names its files after
 * what is in them, and one shared file is called "studio-….js" (the public
 * pages still load some studio code; splitting it off is recorded for
 * Phase 6 in docs/project-status.md). That name is not a studio address,
 * and it appears only where assets were built, which is why these tests
 * passed locally and failed on GitHub. Only addresses under /build/assets/
 * are taken out; everything else on the page is still searched.
 */
trait WithoutBuiltFiles
{
    private function withoutBuiltFiles(string $html): string
    {
        return (string) preg_replace('#/build/assets/[A-Za-z0-9._~-]+#', '/build/assets/…', $html);
    }
}
