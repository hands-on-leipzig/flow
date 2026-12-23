<?php

namespace Tests\Unit;

use App\Core\Future8Generator;
use PHPUnit\Framework\TestCase;

class Future8JudgingAlignmentTest extends TestCase
{
    public function test_protected_index_stays_staggered_after_all_teams_have_a_slot(): void
    {
        // 8 teams, 4 lanes, 4 matches/round, N=4: compress used to set rMB=0 from block 2.
        for ($block = 1; $block <= 4; $block++) {
            $this->assertSame(
                2,
                Future8Generator::catalogProtectedMatchIndex($block, 4, 8, 4, 4),
                "block {$block}"
            );
        }
    }

    public function test_protected_index_partial_last_judging_block(): void
    {
        $this->assertSame(4, Future8Generator::catalogProtectedMatchIndex(1, 6, 11, 4, 6));
        $this->assertSame(3, Future8Generator::catalogProtectedMatchIndex(6, 6, 11, 4, 6));
    }

    public function test_two_lanes_next_judging_waits_for_first_two_matches(): void
    {
        $this->assertSame(2, Future8Generator::catalogEarlyMatchesForNextJudging(2, 4));
        $this->assertSame(2, Future8Generator::catalogEarlyMatchesForNextJudging(2, 2));
        $this->assertSame(1, Future8Generator::catalogEarlyMatchesForNextJudging(2, 1));
        $this->assertSame(2, Future8Generator::catalogEarlyMatchesForNextJudging(4, 4));
        $this->assertSame(3, Future8Generator::catalogEarlyMatchesForNextJudging(5, 6));
    }
}
