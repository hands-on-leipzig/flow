<?php

namespace Tests\Unit;

use App\Enums\FirstProgram;
use App\Services\MatchPlanOptimizer;
use App\Services\MatchPlanPairingQuality;
use App\Services\MatchPlanRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MatchPlanOptimizerTest extends TestCase
{
    /** Teams, lanes, tables, teams that cannot reach Q3 (mostly because of the volunteer), chosen game rounds. */
    public static function combinations(): array
    {
        $future = FirstProgram::FUTURE_8;
        $challenge = FirstProgram::CHALLENGE;

        return [
            [$future, 3, 1, 2, 0], [$future, 5, 1, 2, 4], [$future, 8, 2, 4, 0], [$future, 10, 2, 4, 0],
            // the same teams with more game rounds
            [$future, 8, 2, 4, 0, 4], [$future, 9, 3, 4, 5, 5],
            // 4, 5 and 6 judging rounds
            [$challenge, 8, 2, 4, 0], [$challenge, 9, 2, 4, 3], [$challenge, 12, 2, 4, 0],
        ];
    }

    #[DataProvider('combinations')]
    public function test_plan_keeps_all_rules_and_reaches_the_goals(FirstProgram $program, int $teams, int $lanes, int $tables, int $missQ3, ?int $gameRounds = null): void
    {
        $optimizer = new MatchPlanOptimizer(new MatchPlanRules(), new MatchPlanPairingQuality());
        $matches = $optimizer->optimize($program, $teams, $lanes, $tables, 6.0, 1, $gameRounds);

        $this->assertSame([], (new MatchPlanRules())->violations($program, $matches, $teams, $lanes, $tables, $gameRounds));
        // Challenge puts tables before opponents, Future the other way round
        $goals = $program === FirstProgram::CHALLENGE ? [0, 0, $missQ3, 0] : [0, $missQ3, 0, 0];
        $this->assertSame($goals, array_slice($optimizer->rank($program, $matches, $teams, $lanes, $tables, $gameRounds), 0, 4));

        // Swapping the first and last match of round 2 breaks the judging windows
        $last = (new MatchPlanRules())->matchesPerRound($teams);
        foreach ($matches as &$match) {
            if ($match['round'] === 2 && in_array($match['match_no'], [1, $last], true)) {
                $match['match_no'] = $last + 1 - $match['match_no'];
            }
        }
        unset($match);
        $this->assertStringContainsString('Jury', implode(' ', (new MatchPlanRules())->violations($program, $matches, $teams, $lanes, $tables, $gameRounds)));
    }
}
