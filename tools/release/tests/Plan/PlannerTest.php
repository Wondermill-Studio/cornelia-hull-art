<?php

declare(strict_types=1);

namespace Release\Tests\Plan;

use PHPUnit\Framework\TestCase;
use Release\Core\ArchiveError;
use Release\Core\Entry;
use Release\Core\Manifest;
use Release\Plan\DeployPlan;
use Release\Plan\MigrationReviews;
use Release\Plan\Planner;

final class PlannerTest extends TestCase
{
    /** @param array<string, string> $migrations name => contents */
    private static function release(string $commitChar, array $migrations): Manifest
    {
        $list = [];
        $entries = [Entry::dir('database'), Entry::dir('database/migrations')];

        foreach ($migrations as $name => $contents) {
            $path = 'database/migrations/'.$name.'.php';
            $list[] = ['path' => $path, 'sha256' => hash('sha256', $contents)];
            $entries[] = Entry::file($path, 0644, strlen($contents), hash('sha256', $contents));
        }

        return new Manifest(str_repeat($commitChar, 64), 1_797_000_000, [], ['php' => '^8.4', 'extensions' => []], [], false, $list, $entries);
    }

    /** @param array<string, array{string, bool}> $reviews path-less name => [contents, compatible] */
    private static function reviews(array $reviews): MigrationReviews
    {
        $data = [];

        foreach ($reviews as $name => [$contents, $compatible]) {
            $data['database/migrations/'.$name.'.php'] = ['sha256' => hash('sha256', $contents), 'previous_release_compatible' => $compatible, 'note' => ''];
        }

        return MigrationReviews::fromJson((string) json_encode(['version' => 1, 'reviews' => $data]));
    }

    /**
     * @param  array<string, string>  $before
     * @param  array<string, string>  $after
     * @param  array<string, array{string, bool}>  $reviews
     */
    private function plan(array $before, array $after, array $reviews = []): DeployPlan
    {
        return (new Planner)->plan('staging', self::release('a', $before), self::release('b', $after), str_repeat('c', 64), self::reviews($reviews));
    }

    public function test_the_same_migrations_are_a_code_only_change(): void
    {
        $plan = $this->plan(['one' => '1'], ['one' => '1']);

        $this->assertSame(Planner::NONE, $plan->rollbackClass);
        $this->assertTrue($plan->deployable());
        $this->assertFalse($plan->needsBackup());
    }

    public function test_reviewed_compatible_additions_are_compatible_and_need_a_backup(): void
    {
        $plan = $this->plan(['one' => '1'], ['one' => '1', 'two' => '2'], ['two' => ['2', true]]);

        $this->assertSame(Planner::COMPATIBLE, $plan->rollbackClass);
        $this->assertTrue($plan->deployable());
        $this->assertTrue($plan->needsBackup());
        $this->assertSame(['database/migrations/one.php'], $plan->expectedApplied);
    }

    public function test_an_incompatible_addition_needs_acknowledgement(): void
    {
        $plan = $this->plan(['one' => '1'], ['one' => '1', 'two' => '2', 'three' => '3'], ['two' => ['2', true], 'three' => ['3', false]]);

        $this->assertSame(Planner::INCOMPATIBLE, $plan->rollbackClass);
        $this->assertTrue($plan->deployable());
        $this->assertTrue($plan->needsAcknowledgement());
    }

    public function test_every_doubt_fails_closed(): void
    {
        $cases = [
            'not reviewed' => [['one' => '1'], ['one' => '1', 'two' => '2'], []],
            'reviewed for other bytes' => [['one' => '1'], ['one' => '1', 'two' => '2 changed'], ['two' => ['2', true]]],
            'a deployed migration changed' => [['one' => '1'], ['one' => '1 changed'], []],
            'a deployed migration removed' => [['one' => '1', 'two' => '2'], ['one' => '1'], []],
            'incompatible and unreviewed together' => [['one' => '1'], ['one' => '1', 'two' => '2', 'three' => '3'], ['two' => ['2', false]]],
        ];

        foreach ($cases as $case => [$before, $after, $reviews]) {
            $plan = $this->plan($before, $after, $reviews);

            $this->assertSame(Planner::UNCERTAIN, $plan->rollbackClass, $case);
            $this->assertFalse($plan->deployable(), $case);
            $this->assertNotEmpty($plan->reasons, $case);
        }
    }

    public function test_the_plan_records_what_the_target_must_be_found_in(): void
    {
        $plan = json_decode($this->plan(['one' => '1'], ['one' => '1', 'two' => '2'], ['two' => ['2', true]])->toJson(), true);

        $this->assertSame('staging', $plan['target']);
        $this->assertSame(['database/migrations/one.php'], $plan['expected']['applied_migrations']);
        $this->assertSame(str_repeat('c', 64), $plan['to']['sha256']);
        $this->assertSame('compatible', $plan['added_migrations'][0]['review']);
    }

    public function test_malformed_reviews_are_refused(): void
    {
        foreach (['{', '{"version":2,"reviews":{}}', '{"version":1,"reviews":{"../x.php":{"sha256":"'.str_repeat('a', 64).'","previous_release_compatible":true}}}', '{"version":1,"reviews":{"x.php":{"sha256":"abc","previous_release_compatible":true}}}', '{"version":1,"reviews":{"x.php":{"sha256":"'.str_repeat('a', 64).'","previous_release_compatible":"yes"}}}'] as $json) {
            try {
                MigrationReviews::fromJson($json);
                $this->fail('Accepted: '.$json);
            } catch (ArchiveError) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
