<?php

declare(strict_types=1);

namespace Release\Plan;

use JsonException;
use Release\Core\ArchiveError;
use Release\Core\PathRules;

/**
 * The reviews of migrations a release carries in
 * database/migration-reviews.json: for each migration, the SHA-256 that
 * was reviewed and whether the release before it still works with the
 * database once it has run. A review counts only for the exact bytes it
 * names.
 */
final readonly class MigrationReviews
{
    public const string FILE = 'database/migration-reviews.json';

    /** @param array<string, array{sha256: string, previous_release_compatible: bool, note: string}> $reviews */
    public function __construct(public array $reviews = []) {}

    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ArchiveError(self::FILE.' is not valid JSON.');
        }

        if (! is_array($data) || ($data['version'] ?? null) !== 1 || ! is_array($data['reviews'] ?? null)) {
            throw new ArchiveError(self::FILE.' is not a version 1 list of reviews.');
        }

        $reviews = [];

        foreach ($data['reviews'] as $path => $review) {
            if (! is_string($path) || PathRules::problem($path) !== null || ! is_array($review)
                || ! is_string($review['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $review['sha256']) !== 1
                || ! is_bool($review['previous_release_compatible'] ?? null)) {
                throw new ArchiveError(sprintf('%s has a malformed review for %s.', self::FILE, is_string($path) ? $path : '?'));
            }

            $reviews[$path] = [
                'sha256' => $review['sha256'],
                'previous_release_compatible' => $review['previous_release_compatible'],
                'note' => is_string($review['note'] ?? null) ? $review['note'] : '',
            ];
        }

        return new self($reviews);
    }

    /** @return array{sha256: string, previous_release_compatible: bool, note: string}|null */
    public function of(string $path, string $sha256): ?array
    {
        $review = $this->reviews[$path] ?? null;

        return $review !== null && hash_equals($review['sha256'], $sha256) ? $review : null;
    }

    public function hasStale(string $path, string $sha256): bool
    {
        return isset($this->reviews[$path]) && ! hash_equals($this->reviews[$path]['sha256'], $sha256);
    }
}
