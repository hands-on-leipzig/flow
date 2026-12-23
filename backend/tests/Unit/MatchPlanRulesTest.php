<?php

namespace Tests\Unit;

use App\Enums\FirstProgram;
use App\Services\MatchPlanRules;
use PHPUnit\Framework\TestCase;

class MatchPlanRulesTest extends TestCase
{
    /** Valid plan for 4 teams, 1 lane, 2 tables: team pairs per round, starting with the test round. */
    private const PLAN = [
        [[2, 4], [1, 3]],
        [[1, 3], [2, 4]],
        [[4, 1], [2, 3]],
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
        // 3 teams, 3 scoring rounds: every team once; the test round does not count
        $fair = [[[2, 0], [1, 3]], [[1, 3], [2, 0]], [[1, 0], [2, 3]], [[1, 2], [3, 0]]];
        $this->assertSame([], $this->violations($fair, teams: 3));

        $unfair = $fair;
        $unfair[3] = [[1, 0], [2, 3]];
        $this->assertSame(['Matches gegen 0 sind nicht gleichmäßig verteilt (Team 1, 3).'], $this->violations($unfair, teams: 3));
    }

    public function test_test_round_must_repeat_round_1(): void
    {
        $message = static fn (string $teams) => ["Testrunde: Team {$teams} nicht im selben Match am selben Platz wie in Runde 1."];

        $plan = self::PLAN;
        $plan[0] = [[4, 2], [1, 3]]; // same opponents, sides swapped
        $this->assertSame($message('2, 4'), $this->violations($plan));

        $plan[0] = [[2, 3], [1, 4]]; // other opponents, partly at the same table
        $this->assertSame($message('1, 2, 3, 4'), $this->violations($plan));
    }

    public function test_challenge_needs_a_match_between_rounds_from_4_matches_per_round(): void
    {
        $rules = new MatchPlanRules();
        $this->assertTrue($rules->needsMatchBetweenRounds(FirstProgram::CHALLENGE, 7));
        $this->assertFalse($rules->needsMatchBetweenRounds(FirstProgram::CHALLENGE, 6));
        $this->assertFalse($rules->needsMatchBetweenRounds(FirstProgram::FUTURE_8, 20));

        // Team 7 closes round 1 and opens round 2
        $plan = [1 => [[1, 2], [3, 4], [5, 6], [7, 8]], 2 => [[7, 1], [2, 3], [4, 5], [6, 8]]];
        $message = 'Runde 2: Team 7 im ersten Match, direkt nach dem letzten der Runde davor.';
        $this->assertContains($message, $this->violations($plan, teams: 8, lanes: 2, program: FirstProgram::CHALLENGE));
        $this->assertNotContains($message, $this->violations($plan, teams: 8, lanes: 2));
    }

    public function test_challenge_judging_group_3_must_not_close_the_test_round(): void
    {
        $rules = new MatchPlanRules();
        $this->assertSame([], $rules->notLastInTestRound(FirstProgram::CHALLENGE, 8, 2)); // 4 judging rounds
        $this->assertSame([5, 6], $rules->notLastInTestRound(FirstProgram::CHALLENGE, 10, 2)); // 5 judging rounds
        $this->assertSame([], $rules->notLastInTestRound(FirstProgram::FUTURE_8, 10, 2));

        $this->assertContains(
            'Testrunde: Team 5 darf wegen der Jury nicht im letzten Match spielen.',
            $this->violations([[[3, 4], [7, 8], [9, 10], [6, 2], [1, 5]]], teams: 10, lanes: 2, program: FirstProgram::CHALLENGE),
        );
    }

    public function test_challenge_judging_group_2_must_not_open_round_1(): void
    {
        $rules = new MatchPlanRules();
        $this->assertSame([], $rules->notFirstInRound1(FirstProgram::CHALLENGE, 8, 2)); // 4 judging rounds
        $this->assertSame([3, 4], $rules->notFirstInRound1(FirstProgram::CHALLENGE, 10, 2)); // 5 judging rounds
        $this->assertSame([], $rules->notFirstInRound1(FirstProgram::FUTURE_8, 10, 2));

        $this->assertContains(
            'Runde 1: Team 3 kommt gerade von der Jury, darf nicht im ersten Match spielen.',
            $this->violations([1 => [[3, 7], [8, 1], [2, 4], [9, 5], [10, 6]]], teams: 10, lanes: 2, program: FirstProgram::CHALLENGE),
        );
    }

    public function test_challenge_rounds_follow_its_judging_rounds(): void
    {
        $rules = new MatchPlanRules();
        $groups = static fn (int $teams) => array_map(
            static fn ($window) => $window['now'][0] ?? null,
            $rules->juryWindows(FirstProgram::CHALLENGE, $teams, 1)['rounds'],
        );

        $this->assertSame([1, 2, 3, 4], $groups(4));
        $this->assertSame([1, 3, 4, 5], $groups(5)); // round 2 without matches
        $this->assertSame([1, 3, 4, 5], $groups(6)); // round 2 and 6 without matches

        $this->assertNull($rules->problem(FirstProgram::CHALLENGE, 6, 1, 3));
        $this->assertSame('Braucht 7 Juryrunden, erlaubt sind 6.', $rules->problem(FirstProgram::CHALLENGE, 7, 1, 3));
    }

    public function test_finale_round_2_keeps_judging_round_5_together_and_away_from_4(): void
    {
        // Judging round 4: teams 10–12, judging round 5: teams 13–15
        $valid = [[10, 11], [12, 1], [13, 14], [15, 2], [3, 4], [5, 6], [7, 8], [9, 16]];
        $round2 = fn (array $pairs) => array_values(array_filter(
            (new MatchPlanRules())->forFinale()->violations(FirstProgram::CHALLENGE, $this->round(2, $pairs), 16, 3, 4),
            static fn ($violation) => str_contains($violation, 'Jurygruppe'),
        ));

        $this->assertSame([], $round2($valid));

        $againstFour = $valid;
        [$againstFour[1], $againstFour[3]] = [[12, 15], [1, 2]];
        $this->assertSame(['Runde 2: Team 15 spielt gegen Team 12 aus Jurygruppe 4.'], $round2($againstFour));

        $threeMatches = $valid;
        [$threeMatches[2], $threeMatches[4]] = [[13, 3], [14, 4]];
        $this->assertSame(['Runde 2: Jurygruppe 5 spielt in 3 statt höchstens 2 Matches.'], $round2($threeMatches));

        $samePair = $valid;
        [$samePair[3], $samePair[4]] = [[3, 4], [15, 2]];
        $this->assertSame(['Runde 2: Jurygruppe 5 spielt nicht abwechselnd an 1–2 und 3–4.'], $round2($samePair));

        // Outside the finale the rule does not exist
        $this->assertNull((new MatchPlanRules())->finaleRound2Groups(16, 3));
    }

    /**
     * One round on 4 tables, pairs taking turns from 1–2.
     *
     * @param  list<array{0: int, 1: int}>  $pairs
     * @return list<array<string, int>>
     */
    private function round(int $round, array $pairs): array
    {
        $matches = [];
        foreach ($pairs as $index => [$team1, $team2]) {
            $first = $index % 2 === 0 ? 1 : 3;
            $matches[] = [
                'round' => $round, 'match_no' => $index + 1, 'table_1' => $first, 'table_2' => $first + 1,
                'table_1_team' => $team1, 'table_2_team' => $team2,
            ];
        }

        return $matches;
    }

    public function test_windows_grow_with_lanes_and_shrink_for_a_partial_last_judging_round(): void
    {
        $rules = new MatchPlanRules();

        $five = $rules->juryWindows(FirstProgram::FUTURE_8, 20, 5);
        $this->assertSame([3, 3], [$five['last'], $five['first']]);

        // 13 teams, 3 lanes: judging round 5 has only team 13
        $last = $rules->juryWindows(FirstProgram::FUTURE_8, 13, 3)['rounds'][4];
        $this->assertSame([13], $last['now']);
        $this->assertSame(7, $last['now_from']);
        $this->assertSame([], $last['next']);
    }

    public function test_rounds_without_judging_put_nobody_under_pressure(): void
    {
        $windows = static fn (int $teams, int $gameRounds) => array_map(
            static fn ($window) => [$window['now'], $window['next']],
            (new MatchPlanRules())->juryWindows(FirstProgram::FUTURE_8, $teams, 2, $gameRounds)['rounds'],
        );

        // 8 teams, 2 lanes: 4 judging rounds
        $this->assertSame([[[1, 2], [3, 4]], [[3, 4], [5, 6]], [[5, 6], [7, 8]], [[7, 8], []]], $windows(8, 3));
        $this->assertSame([[[1, 2], [3, 4]], [[3, 4], [5, 6]], [[5, 6], [7, 8]], [[7, 8], []], [[], []]], $windows(8, 4));
        $this->assertSame([[[], []], [[1, 2], [3, 4]], [[3, 4], [5, 6]], [[5, 6], [7, 8]], [[7, 8], []], [[], []]], $windows(8, 5));
        // 6 teams, 2 lanes: 3 judging rounds
        $this->assertSame([[[1, 2], []], [[], []], [[3, 4], []], [[], []], [[5, 6], []], [[], []]], $windows(6, 5));
    }

    public function test_more_judging_than_game_rounds_is_a_problem(): void
    {
        $rules = new MatchPlanRules();

        $this->assertNull($rules->problem(FirstProgram::FUTURE_8, 10, 2, 5, 4));
        $this->assertSame('5 Juryrunden passen nicht zu 3 Spielrunden.', $rules->problem(FirstProgram::FUTURE_8, 10, 2, 5, 3));
    }

    public function test_too_many_rounds_is_a_problem(): void
    {
        $rules = new MatchPlanRules();

        $this->assertNull($rules->problem(FirstProgram::FUTURE_8, 12, 2, 5));
        $this->assertSame('Braucht 7 Runden inklusive Testrunde, erlaubt sind 6.', $rules->problem(FirstProgram::FUTURE_8, 13, 2, 5));
    }

    /**
     * @param  list<list<array{0: int, 1: int}>>  $plan
     * @return list<string>
     */
    private function violations(array $plan, int $teams = 4, int $tables = 2, int $lanes = 1, FirstProgram $program = FirstProgram::FUTURE_8): array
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

        return (new MatchPlanRules())->violations($program, $matches, $teams, $lanes, $tables);
    }
}
