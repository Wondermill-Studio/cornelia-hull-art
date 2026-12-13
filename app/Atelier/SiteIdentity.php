<?php

namespace App\Atelier;

use App\Support\DeploymentTarget;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Which site this is, for the Atelier commands: SITE_TARGET and the mark
 * in the database (site:mark-target, D-284) must agree before anything is
 * brought in or published. A package does not name the site it is for, so
 * that the package seen on staging is the one that goes to production;
 * the site says its own name, and on a hosted site a person types it.
 *
 * A development database need not be marked, as site:check-target allows;
 * one marked as another site's is refused there too.
 */
final class SiteIdentity
{
    public function __construct(private readonly Config $config) {}

    /**
     * The site's name: development, staging or production.
     *
     * @throws RuntimeException when the site cannot say which one it is
     */
    public function name(): string
    {
        $target = DeploymentTarget::from($this->config);

        if (! DeploymentTarget::isKnown($target)) {
            throw new RuntimeException('SITE_TARGET names no site: it must be "development", "staging" or "production".');
        }

        try {
            $marker = DB::table('settings')->where('key', DeploymentTarget::MARKER_KEY)->value('value');
        } catch (Throwable) {
            throw new RuntimeException('The database cannot be read, or has no settings table yet.');
        }

        $marked = is_string($marker) ? json_decode($marker) : null;

        if ($marker === null) {
            if (DeploymentTarget::isHosted($target)) {
                throw new RuntimeException("The database is not marked as {$target}'s (site:mark-target). Nothing was done.");
            }

            return $target;
        }

        if ($marked !== $target) {
            throw new RuntimeException('SITE_TARGET says "'.$target.'" but the database is marked as '.(is_string($marked) ? '"'.$marked.'"' : 'an unreadable site').'\'s. Nothing was done.');
        }

        return $target;
    }

    public function isHosted(string $name): bool
    {
        return DeploymentTarget::isHosted($name);
    }
}
