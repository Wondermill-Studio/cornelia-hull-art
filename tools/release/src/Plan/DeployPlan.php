<?php

declare(strict_types=1);

namespace Release\Plan;

/**
 * A deployment, decided before anything changes: which release replaces
 * which on which target, what that does to the database, and what the
 * target must be found in when the deploy begins. The deploy (not yet
 * built) refuses a target that is not in the expected state.
 */
final readonly class DeployPlan
{
    public const int VERSION = 1;

    /**
     * @param  list<array{path: string, sha256: string, review: string|null}>  $addedMigrations
     * @param  list<string>  $reasons
     * @param  list<string>  $expectedApplied  the migrations the target must have run, and no others
     */
    public function __construct(
        public string $target,
        public string $fromRelease,
        public string $fromCommit,
        public string $toRelease,
        public string $toCommit,
        public string $toSha256,
        public string $rollbackClass,
        public array $addedMigrations,
        public array $reasons,
        public array $expectedApplied,
    ) {}

    public function deployable(): bool
    {
        return $this->rollbackClass !== Planner::UNCERTAIN;
    }

    /** A deploy that runs any migration first takes a verified backup of database and media. */
    public function needsBackup(): bool
    {
        return $this->addedMigrations !== [];
    }

    public function needsAcknowledgement(): bool
    {
        return $this->rollbackClass === Planner::INCOMPATIBLE;
    }

    public function toJson(): string
    {
        return json_encode([
            'version' => self::VERSION,
            'target' => $this->target,
            'from' => ['release' => $this->fromRelease, 'commit' => $this->fromCommit],
            'to' => ['release' => $this->toRelease, 'commit' => $this->toCommit, 'sha256' => $this->toSha256],
            'rollback_class' => $this->rollbackClass,
            'deployable' => $this->deployable(),
            'needs_backup' => $this->needsBackup(),
            'needs_acknowledgement' => $this->needsAcknowledgement(),
            'added_migrations' => $this->addedMigrations,
            'reasons' => $this->reasons,
            'expected' => ['active_release' => $this->fromRelease, 'applied_migrations' => $this->expectedApplied],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }
}
