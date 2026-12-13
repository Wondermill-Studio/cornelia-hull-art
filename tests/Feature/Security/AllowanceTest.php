<?php

namespace Tests\Feature\Security;

use App\Security\Allowance;
use Tests\TestCase;

/**
 * App\Security\Allowance counts in fixed windows: a window starts with its
 * first take and ends a fixed time later, however many are taken in it.
 * Taking does not move the end, or a steady trickle of tries would never
 * see the count start again, and a pause would never end.
 */
class AllowanceTest extends TestCase
{
    public function test_the_window_ends_a_fixed_time_after_its_first_take(): void
    {
        $this->freezeTime();

        $this->assertSame(1, Allowance::take('allowance-test', 60));
        $this->assertSame(60, Allowance::secondsLeft('allowance-test'));

        $this->travel(40)->seconds();
        $this->assertSame(2, Allowance::take('allowance-test', 60));
        $this->assertSame(20, Allowance::secondsLeft('allowance-test'), 'Taking moved the end of the window.');

        $this->travel(19)->seconds();
        $this->assertSame(3, Allowance::take('allowance-test', 60));

        // 61 seconds after the first take, 2 after the last: a new window.
        $this->travel(2)->seconds();
        $this->assertSame(1, Allowance::take('allowance-test', 60), 'The count went on past the end of its window.');
        $this->assertSame(60, Allowance::secondsLeft('allowance-test'));
    }
}
