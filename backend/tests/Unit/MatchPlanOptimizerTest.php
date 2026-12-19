<?php

namespace Tests\Unit;

use App\Services\MatchPlanOptimizer;
use App\Services\MatchPlanPairingQuality;
use App\Services\MatchPlanRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MatchPlanOptimizerTest extends TestCase
{
    /** Last value: teams that cannot reach Q3 because they play against the volunteer. */
    public static function combinations(): array
    {
        return [[3, 1, 2, 0], [5, 1, 2, 4], [8, 2, 4, 0], [10, 2, 4, 0]];
    }

    #[DataProvider('combinations')]
    public function test_plan_keeps_all_rules_and_reaches_the_goals(int $teams, int $lanes, int $tables, int $missQ3): void
    {
        $optimizer = new MatchPlanOptimizer(new MatchPlanRules(), new MatchPlanPairingQuality());
        $matches = $optimizer->optimize($teams, $lanes, $tables, 6.0, 1);

        $this->assertSame([], (new MatchPlanRules())->violations($matches, $teams, $lanes, $tables));
        $this->assertSame([0, $missQ3, 0, 0], array_slice($optimizer->rank($matches, $teams, $lanes, $tables), 0, 4));

        // Swapping the first and last match of round 1 breaks the judging windows
        $last = (new MatchPlanRules())->matchesPerRound($teams);
        foreach ($matches as &$match) {
            if ($match['round'] === 1 && in_array($match['match_no'], [1, $last], true)) {
                $match['match_no'] = $last + 1 - $match['match_no'];
            }
        }
        unset($match);
        $this->assertStringContainsString('Jury', implode(' ', (new MatchPlanRules())->violations($matches, $teams, $lanes, $tables)));
    }
}
