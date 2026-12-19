<?php

namespace Tests\Unit;

use App\Services\MatchPlanRules;
use PHPUnit\Framework\TestCase;

class MatchPlanRulesTest extends TestCase
{
    /** Valid plan for 4 teams, 1 lane, 2 tables: team pairs per round, starting with the test round. */
    private const PLAN = [
        [[2, 3], [1, 4]],
        [[3, 4], [1, 2]],
        [[4, 2], [1, 3]],
        [[1, 2], [3, 4]],
    ];

    public function test_valid_plan_has_no_violations(): void
    {
        $this->assertSame([], $this->violations(self::PLAN));
    }

    public function test_missing_round(): void
    {
        $this->assertSame(['3 Runden inklusive Testrunde statt 4.'], $this->violations(array_slice(self::PLAN, 0, 3)));
    }

    public function test_team_missing_and_used_twice(): void
    {
        $plan = self::PLAN;
        $plan[3][0] = [1, 3];

        $this->assertSame(
            ['Runde 3: Team 2 ohne Match.', 'Runde 3: Team 3 mehrfach eingesetzt.'],
            $this->violations($plan),
        );
    }

    public function test_judging_windows(): void
    {
        $plan = self::PLAN;
        $plan[1] = array_reverse($plan[1]);

        $this->assertSame([
            'Runde 1: Team 2 bei der Jury, darf erst ab Match 2 spielen.',
            'Runde 1: Team 3 danach bei der Jury, darf nur bis Match 1 spielen.',
        ], $this->violations($plan));
    }

    public function test_table_pairs_must_alternate_with_four_tables(): void
    {
        $this->assertContains('Testrunde: 1–2 und 3–4 wechseln sich nicht ab (Match 2).', $this->violations(self::PLAN, tables: 4));
    }

    public function test_volunteer_matches_must_be_spread(): void
    {
        // 3 teams, 4 rounds: one team meets the volunteer twice, the others once
        $fair = [[[2, 3], [1, 0]], [[3, 0], [1, 2]], [[2, 0], [1, 3]], [[1, 2], [3, 0]]];
        $this->assertSame([], $this->violations($fair, teams: 3));

        $unfair = $fair;
        $unfair[2] = [[1, 2], [3, 0]];
        $this->assertSame(['Matches gegen 0 sind nicht gleichmäßig verteilt (Team 2, 3).'], $this->violations($unfair, teams: 3));
    }

    public function test_windows_grow_with_lanes_and_shrink_for_a_partial_last_judging_round(): void
    {
        $rules = new MatchPlanRules();

        $five = $rules->juryWindows(20, 5);
        $this->assertSame([3, 3], [$five['last'], $five['first']]);

        // 13 teams, 3 lanes: judging round 5 has only team 13
        $last = $rules->juryWindows(13, 3)['rounds'][4];
        $this->assertSame([13], $last['now']);
        $this->assertSame(7, $last['now_from']);
        $this->assertSame([], $last['next']);
    }

    public function test_too_many_rounds_is_a_problem(): void
    {
        $rules = new MatchPlanRules();

        $this->assertNull($rules->problem(12, 2, 5));
        $this->assertSame('Braucht 7 Runden inklusive Testrunde, erlaubt sind 6.', $rules->problem(13, 2, 5));
    }

    /**
     * @param  list<list<array{0: int, 1: int}>>  $plan
     * @return list<string>
     */
    private function violations(array $plan, int $teams = 4, int $tables = 2): array
    {
        $matches = [];
        foreach ($plan as $round => $pairs) {
            foreach ($pairs as $index => [$team1, $team2]) {
                $matches[] = [
                    'round' => $round, 'match_no' => $index + 1, 'table_1' => 1, 'table_2' => 2,
                    'table_1_team' => $team1, 'table_2_team' => $team2,
                ];
            }
        }

        return (new MatchPlanRules())->violations($matches, $teams, 1, $tables);
    }
}
