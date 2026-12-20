<?php

namespace Tests\Unit;

use App\Services\MatchPlanPairingQuality;
use PHPUnit\Framework\TestCase;

class MatchPlanPairingQualityTest extends TestCase
{
    public function test_meeting_matrix_and_q_metrics_for_simple_plan(): void
    {
        $matches = [
            // TR: 1vs2 on tables 1-2, 3vs0 on 1-2
            ['round' => 0, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 0, 'match_no' => 2, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 3, 'table_2_team' => 0],
            // R1 same tables as TR for Q4
            ['round' => 1, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 1, 'match_no' => 2, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 3, 'table_2_team' => 0],
            // R2 different opponents
            ['round' => 2, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 3],
            ['round' => 2, 'match_no' => 2, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 2, 'table_2_team' => 0],
        ];

        $result = (new MatchPlanPairingQuality())->evaluate($matches, 3, 2);
        $matrix = $result['meeting_matrix'];

        $this->assertSame([1, 2], $result['scoring_rounds']);
        $this->assertSame(3, $result['q4_ok_count']);
        $this->assertSame([0, 1, 2, 3], $matrix['labels']);
        // indices: 0=team0, 1=team1, 2=team2, 3=team3
        $this->assertSame('1', $matrix['cells'][1][2]); // team1 vs team2 in R1
        $this->assertSame('2', $matrix['cells'][1][3]); // team1 vs team3 in R2
        $this->assertSame('1', $matrix['cells'][3][0]); // team3 vs 0 in R1
        $this->assertSame('2', $matrix['cells'][2][0]); // team2 vs 0 in R2
        $this->assertSame('', $matrix['cells'][1][1]);

        $team1 = $result['match_summary'][0];
        $this->assertSame(1, $team1['team']);
        $this->assertTrue($team1['q4_ok']);
        $this->assertSame(2, $team1['teams']); // opponents 2 and 3
        $this->assertTrue($team1['q3_ok']); // 2 scoring rounds → need 2 opponents
    }

    public function test_q4_needs_the_same_match_not_only_the_same_table(): void
    {
        $quality = new MatchPlanPairingQuality();

        // Other order: still the same matches
        $this->assertSame(4, $quality->evaluate($this->rounds([[[3, 4], [1, 2]], [[1, 2], [3, 4]]]), 4, 2)['q4_ok_count']);
        // Everyone at the same table, but against somebody else
        $this->assertSame(0, $quality->evaluate($this->rounds([[[1, 4], [3, 2]], [[1, 2], [3, 4]]]), 4, 2)['q4_ok_count']);
        // Same opponent, sides swapped
        $this->assertSame(2, $quality->evaluate($this->rounds([[[2, 1], [3, 4]], [[1, 2], [3, 4]]]), 4, 2)['q4_ok_count']);
    }

    public function test_q3_requires_n_distinct_opponents_for_four_scoring_rounds(): void
    {
        $matches = [
            ['round' => 0, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 1, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 2, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 3],
            ['round' => 3, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 4],
            ['round' => 4, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 5],
        ];

        $result = (new MatchPlanPairingQuality())->evaluate($matches, 5, 2);

        $this->assertSame([1, 2, 3, 4], $result['scoring_rounds']);
        $team1 = $result['match_summary'][0];
        $this->assertSame(4, $team1['teams']);
        $this->assertTrue($team1['q3_ok']);
        $this->assertSame(4, $team1['q3_target']);

        // Only three distinct opponents → fail for N=4
        $matchesFail = array_slice($matches, 0, 4); // rounds 0–3 only
        $fail = (new MatchPlanPairingQuality())->evaluate($matchesFail, 5, 2);
        $this->assertSame([1, 2, 3], $fail['scoring_rounds']);
        $this->assertTrue($fail['match_summary'][0]['q3_ok']); // 3 opponents for N=3

        $matchesFourRoundsThreeOpps = [
            ['round' => 1, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 2, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 3],
            ['round' => 3, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 4],
            ['round' => 4, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2], // repeat opp 2
        ];
        $failN4 = (new MatchPlanPairingQuality())->evaluate($matchesFourRoundsThreeOpps, 5, 2);
        $this->assertSame([1, 2, 3, 4], $failN4['scoring_rounds']);
        $this->assertSame(3, $failN4['match_summary'][0]['teams']);
        $this->assertFalse($failN4['match_summary'][0]['q3_ok']);
    }

    public function test_q3_target_is_capped_at_other_teams_even_with_more_rounds(): void
    {
        $matches = [
            ['round' => 1, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 2, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 3, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 4, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
        ];

        $result = (new MatchPlanPairingQuality())->evaluate($matches, 2, 2);
        $team1 = $result['match_summary'][0];

        $this->assertSame([1, 2, 3, 4], $result['scoring_rounds']);
        $this->assertSame(1, $team1['q3_target']);
        $this->assertSame(1, $team1['teams']);
        $this->assertTrue($team1['q3_ok']);
        $this->assertTrue($result['match_summary'][1]['q3_ok']);
    }

    public function test_q3_ignores_the_volunteer_team_and_keeps_the_target(): void
    {
        // 5 teams, 4 rounds: team 1 meets 2, 3, 4 and the volunteer (0)
        $matches = [
            ['round' => 1, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 2, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 0, 'table_2_team' => 1],
            ['round' => 3, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 3],
            ['round' => 4, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 4],
        ];
        $team1 = (new MatchPlanPairingQuality())->evaluate($matches, 5, 2)['match_summary'][0];

        $this->assertSame(3, $team1['teams']);
        $this->assertSame(4, $team1['q3_target']);
        $this->assertFalse($team1['q3_ok']);

        // 3 teams: there are only 2 other teams, so the match against 0 costs nothing
        $three = array_slice($matches, 0, 3);
        $team1 = (new MatchPlanPairingQuality())->evaluate($three, 3, 2)['match_summary'][0];

        $this->assertSame(2, $team1['teams']);
        $this->assertSame(2, $team1['q3_target']);
        $this->assertTrue($team1['q3_ok']);
    }

    public function test_q5_spread_covers_every_single_pause_not_team_averages(): void
    {
        // Same order in every round: all pauses are equal
        $matches = $this->rounds([
            [[1, 2], [3, 4]],
            [[1, 2], [3, 4]],
        ]);
        $same = (new MatchPlanPairingQuality())->pauses($matches, 4);
        $this->assertSame([1], $same['teams'][1]['gaps']);
        $this->assertSame(0.0, $same['stddev']);

        $matches = $this->rounds([
            [[3, 4], [1, 2]],
            [[1, 2], [3, 4]],
            [[3, 4], [1, 2]],
        ]);
        $result = (new MatchPlanPairingQuality())->pauses($matches, 4);

        $this->assertSame([0, 2], $result['teams'][1]['gaps']);
        $this->assertSame([2, 0], $result['teams'][3]['gaps']);
        // Every team averages 1, yet the single pauses differ
        $this->assertSame(1.0, (float) $result['teams'][1]['avg']);
        $this->assertSame(1.0, (float) $result['teams'][3]['avg']);
        $this->assertSame(1.0, (float) $result['avg']);
        $this->assertSame(1.0, (float) $result['stddev']);
    }

    public function test_q5_counts_only_the_given_rounds_and_skips_the_volunteer(): void
    {
        $matches = $this->rounds([
            [[1, 2], [3, 0]],
            [[3, 1], [2, 0]],
            [[2, 3], [1, 0]],
        ]);
        $quality = new MatchPlanPairingQuality();

        $all = $quality->pauses(array_reverse($matches), 3); // input order does not matter
        $this->assertSame([1, 2, 3], array_keys($all['teams']));
        $this->assertSame([1, 2], $all['teams'][1]['gaps']);

        $withoutTestRound = $quality->pauses($matches, 3, [1, 2]);
        $this->assertSame([2], $withoutTestRound['teams'][1]['gaps']);
    }

    public function test_q5_is_zero_without_matches(): void
    {
        $result = (new MatchPlanPairingQuality())->pauses([], 2);

        $this->assertSame(0.0, $result['avg']);
        $this->assertSame(0.0, $result['stddev']);
        $this->assertSame([], $result['teams'][2]['gaps']);
    }

    /**
     * @param  list<list<array{0: int, 1: int}>>  $rounds  team pairs per round, starting with the test round
     * @return list<array<string, int>>
     */
    private function rounds(array $rounds): array
    {
        $matches = [];
        foreach ($rounds as $round => $pairs) {
            foreach ($pairs as $index => [$team1, $team2]) {
                $matches[] = [
                    'round' => $round,
                    'match_no' => $index + 1,
                    'table_1' => 1,
                    'table_2' => 2,
                    'table_1_team' => $team1,
                    'table_2_team' => $team2,
                ];
            }
        }

        return $matches;
    }

    public function test_q2_target_is_min_of_tables_and_scoring_rounds(): void
    {
        // 4 tables + 4 rounds → goal 4
        $fourRounds = [
            ['round' => 1, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 2, 'match_no' => 1, 'table_1' => 2, 'table_2' => 3, 'table_1_team' => 1, 'table_2_team' => 3],
            ['round' => 3, 'match_no' => 1, 'table_1' => 3, 'table_2' => 4, 'table_1_team' => 1, 'table_2_team' => 4],
            ['round' => 4, 'match_no' => 1, 'table_1' => 4, 'table_2' => 1, 'table_1_team' => 1, 'table_2_team' => 5],
        ];
        $allFour = (new MatchPlanPairingQuality())->evaluate($fourRounds, 5, 4);
        $this->assertSame(4, $allFour['match_summary'][0]['q2_target']);
        $this->assertSame(4, $allFour['match_summary'][0]['tables']);
        $this->assertTrue($allFour['match_summary'][0]['q2_ok']);

        // Same 4 rounds but only 3 distinct tables → fail
        $threeOfFour = [
            ['round' => 1, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 2, 'match_no' => 1, 'table_1' => 2, 'table_2' => 3, 'table_1_team' => 1, 'table_2_team' => 3],
            ['round' => 3, 'match_no' => 1, 'table_1' => 3, 'table_2' => 1, 'table_1_team' => 1, 'table_2_team' => 4],
            ['round' => 4, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 5],
        ];
        $fail3 = (new MatchPlanPairingQuality())->evaluate($threeOfFour, 5, 4);
        $this->assertSame(4, $fail3['match_summary'][0]['q2_target']);
        $this->assertSame(3, $fail3['match_summary'][0]['tables']);
        $this->assertFalse($fail3['match_summary'][0]['q2_ok']);

        // 4 tables + 3 rounds → goal 3 (max achievable)
        $threeRounds = [
            ['round' => 1, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 2, 'match_no' => 1, 'table_1' => 2, 'table_2' => 3, 'table_1_team' => 1, 'table_2_team' => 3],
            ['round' => 3, 'match_no' => 1, 'table_1' => 3, 'table_2' => 4, 'table_1_team' => 1, 'table_2_team' => 4],
        ];
        $ok3 = (new MatchPlanPairingQuality())->evaluate($threeRounds, 5, 4);
        $this->assertSame(3, $ok3['match_summary'][0]['q2_target']);
        $this->assertSame(3, $ok3['match_summary'][0]['tables']);
        $this->assertTrue($ok3['match_summary'][0]['q2_ok']);

        // 2 tables → goal always capped at 2
        $twoTables = [
            ['round' => 1, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2],
            ['round' => 2, 'match_no' => 1, 'table_1' => 2, 'table_2' => 1, 'table_1_team' => 1, 'table_2_team' => 3],
            ['round' => 3, 'match_no' => 1, 'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 4],
            ['round' => 4, 'match_no' => 1, 'table_1' => 2, 'table_2' => 1, 'table_1_team' => 1, 'table_2_team' => 5],
        ];
        $t2 = (new MatchPlanPairingQuality())->evaluate($twoTables, 5, 2);
        $this->assertSame(2, $t2['match_summary'][0]['q2_target']);
        $this->assertSame(2, $t2['match_summary'][0]['tables']);
        $this->assertTrue($t2['match_summary'][0]['q2_ok']);
    }
}
