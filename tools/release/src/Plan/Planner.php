<?php

declare(strict_types=1);

namespace Release\Plan;

use Release\Core\Manifest;

/**
 * What deploying one release over another would do to the database, and
 * so how it could be undone: the rollback class of deployment-tool.md.
 *
 * - none: the two releases carry the same migrations, byte for byte.
 *   Going back is a switch of code alone.
 * - compatible: it adds migrations, each reviewed (for its exact bytes)
 *   as leaving the database usable by the release before. Going back is
 *   still a switch of code, once the state after migrating is confirmed.
 * - incompatible: it adds a migration reviewed as not compatible. Going
 *   back means a reviewed forward fix or, by the owner's separate
 *   decision, a restore. Deployable only when acknowledged.
 * - uncertain: a migration is unreviewed, its review is for other bytes,
 *   a migration already deployed has changed, or one has been removed.
 *   Not deployable: the plan fails closed.
 *
 * It compares releases (host-independent). The target's own migration
 * ledger is compared with the plan's expectation on the host, before
 * anything changes; that half waits for the hosting work.
 */
final class Planner
{
    public const string NONE = 'none';

    public const string COMPATIBLE = 'compatible';

    public const string INCOMPATIBLE = 'incompatible';

    public const string UNCERTAIN = 'uncertain';

    public function plan(string $target, Manifest $current, Manifest $next, string $nextSha256, MigrationReviews $reviews): DeployPlan
    {
        $before = self::byPath($current->migrations);
        $after = self::byPath($next->migrations);
        $added = [];
        $reasons = [];
        $class = self::NONE;

        foreach ($before as $path => $sha256) {
            if (! isset($after[$path])) {
                $reasons[] = sprintf('%s is removed: a migration the target has run is gone from the new release.', $path);
                $class = self::UNCERTAIN;
            } elseif ($after[$path] !== $sha256) {
                $reasons[] = sprintf('%s has changed since it was deployed: the target ran other bytes.', $path);
                $class = self::UNCERTAIN;
            }
        }

        foreach ($after as $path => $sha256) {
            if (isset($before[$path])) {
                continue;
            }

            $review = $reviews->of($path, $sha256);
            $added[] = ['path' => $path, 'sha256' => $sha256, 'review' => $review === null ? null : ($review['previous_release_compatible'] ? self::COMPATIBLE : self::INCOMPATIBLE)];

            if ($review === null) {
                $reasons[] = $reviews->hasStale($path, $sha256)
                    ? sprintf('%s was reviewed, but not these bytes: review it again.', $path)
                    : sprintf('%s is not reviewed (%s).', $path, MigrationReviews::FILE);
                $class = self::UNCERTAIN;
            } elseif (! $review['previous_release_compatible']) {
                $reasons[] = sprintf('%s is reviewed as not compatible with the release before: going back means a forward fix or a restore.', $path);
                $class = $class === self::UNCERTAIN ? $class : self::INCOMPATIBLE;
            } elseif ($class === self::NONE) {
                $class = self::COMPATIBLE;
            }
        }

        return new DeployPlan(
            target: $target,
            fromRelease: $current->releaseName(),
            fromCommit: $current->commit,
            toRelease: $next->releaseName(),
            toCommit: $next->commit,
            toSha256: $nextSha256,
            rollbackClass: $class,
            addedMigrations: $added,
            reasons: $reasons,
            expectedApplied: array_map(fn (array $m) => $m['path'], $current->migrations),
        );
    }

    /**
     * @param  list<array{path: string, sha256: string}>  $migrations
     * @return array<string, string>
     */
    private static function byPath(array $migrations): array
    {
        $byPath = [];

        foreach ($migrations as $migration) {
            $byPath[$migration['path']] = $migration['sha256'];
        }

        return $byPath;
    }
}
