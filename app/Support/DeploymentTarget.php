<?php

namespace App\Support;

use Illuminate\Contracts\Config\Repository as Config;

/**
 * Which of the site's places this is (D-271): "development" on a
 * developer's machine and in tests, "staging" or "production" on the host.
 *
 * Both hosted targets run with APP_ENV=production, so APP_ENV cannot tell
 * them apart; SITE_TARGET does, and the database carries the same name
 * once the site is installed (site:mark-target), so a target set up with
 * the other one's database is noticed (site:check-target). Rules that
 * differ between staging and production read it here: live payments only
 * on production, mail restricted on staging and never on production, no
 * search engines on staging, no server rendering on either (D-282).
 *
 * Unset, it is "development": a host that forgets it gets the strictest
 * answer, because live payments and production mail readiness both need
 * SITE_TARGET=production said outright.
 */
final class DeploymentTarget
{
    public const DEVELOPMENT = 'development';

    public const STAGING = 'staging';

    public const PRODUCTION = 'production';

    public const ALL = [self::DEVELOPMENT, self::STAGING, self::PRODUCTION];

    /** The row in the settings table that names the target its database belongs to. */
    public const MARKER_KEY = 'deployment.target';

    /** The target as configured, lower-cased; may be a name that is not one of ALL. */
    public static function from(Config $config): string
    {
        return strtolower(trim((string) $config->get('site.target', self::DEVELOPMENT)));
    }

    public static function isKnown(string $target): bool
    {
        return in_array($target, self::ALL, true);
    }

    public static function isHosted(string $target): bool
    {
        return $target === self::STAGING || $target === self::PRODUCTION;
    }
}
