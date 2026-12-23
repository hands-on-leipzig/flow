<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Services\QualityEvaluatorService;
use Illuminate\Support\Facades\DB;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/**
 * Finale Q4: test round 1 is round 1 and test round 2 is round 2, same table and same opponent, for both programs.
 */
class QualityFinaleTestRoundTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
    }

    public function test_both_test_rounds_like_their_rounds_are_ok_for_both_programs(): void
    {
        foreach ([FirstProgram::CHALLENGE, FirstProgram::FUTURE_8] as $program) {
            $plan = GeneratorSchema::plan([$program->value], [], 3);
            $this->testRound($plan, $program, 1, [[1, 1, 2], [3, 3, 4]]);
            $this->testRound($plan, $program, 2, [[1, 1, 2], [3, 3, 4]]);

            $result = $this->apply($plan, $program);

            $this->assertSame(4, $result['q4_ok_count']);
            $this->assertTrue($result['match_summary'][0]['tr_ok']);
            $this->assertTrue($result['match_summary'][0]['tr2_ok']);
        }
    }

    public function test_the_order_of_matches_does_not_matter(): void
    {
        $plan = GeneratorSchema::plan([FirstProgram::CHALLENGE->value], [], 3);
        $this->testRound($plan, FirstProgram::CHALLENGE, 1, [[3, 3, 4], [1, 1, 2]]);
        $this->testRound($plan, FirstProgram::CHALLENGE, 2, [[3, 3, 4], [1, 1, 2]]);

        $this->assertSame(4, $this->apply($plan, FirstProgram::CHALLENGE)['q4_ok_count']);
    }

    public function test_another_table_in_test_round_two_is_not_ok(): void
    {
        $plan = GeneratorSchema::plan([FirstProgram::FUTURE_8->value], [], 3);
        $this->testRound($plan, FirstProgram::FUTURE_8, 1, [[1, 1, 2], [3, 3, 4]]);
        $this->testRound($plan, FirstProgram::FUTURE_8, 2, [[1, 3, 4], [3, 1, 2]]);

        $result = $this->apply($plan, FirstProgram::FUTURE_8);

        $this->assertTrue($result['match_summary'][0]['tr_ok']);
        $this->assertFalse($result['match_summary'][0]['tr2_ok']);
        $this->assertSame(0, $result['q4_ok_count']);
    }

    public function test_the_same_table_with_another_opponent_is_not_ok(): void
    {
        $plan = GeneratorSchema::plan([FirstProgram::CHALLENGE->value], [], 3);
        $this->testRound($plan, FirstProgram::CHALLENGE, 1, [[1, 1, 2], [3, 3, 4]]);
        $this->testRound($plan, FirstProgram::CHALLENGE, 2, [[1, 1, 2], [3, 3, 4]]);
        // Test round 1 puts team 1 at table 1 against team 4; round 1 has them against team 2.
        DB::table('activity')->where('table_1_team', 1)->where('start', 'like', '%11:%')->update(['table_2_team' => 4]);

        $result = $this->apply($plan, FirstProgram::CHALLENGE);

        $this->assertFalse($result['match_summary'][0]['tr_ok']);
        $this->assertSame(2, $result['q4_ok_count']);
    }

    public function test_a_normal_event_is_left_alone(): void
    {
        $plan = GeneratorSchema::plan([FirstProgram::CHALLENGE->value], [], 1);
        $pairing = ['match_summary' => [['team' => 1, 'q4_ok' => true]], 'q4_ok_count' => 1];

        $this->assertSame($pairing, (new QualityEvaluatorService)->applyFinaleTestRounds($pairing, $plan, FirstProgram::CHALLENGE->value));
    }

    /**
     * Teams 1 and 2 meet at tables 1 and 2, teams 3 and 4 at tables 3 and 4, in round 1 and in round 2.
     *
     * @return array<string, mixed>
     */
    private function apply(int $plan, FirstProgram $program): array
    {
        $summary = [];
        foreach ([1 => [1, 2], 2 => [2, 1], 3 => [3, 4], 4 => [4, 3]] as $team => [$table, $opponent]) {
            $summary[] = [
                'team' => $team,
                'r1_table' => $table, 'r1_opponent' => $opponent,
                'r2_table' => $table, 'r2_opponent' => $opponent,
            ];
        }

        return (new QualityEvaluatorService)->applyFinaleTestRounds(
            ['match_summary' => $summary, 'q4_ok_count' => 0],
            $plan,
            $program->value,
        );
    }

    /**
     * One test round as activity group with one match per entry: [first team, table 1, table 2].
     * Teams of a match are the first team and the next one (1-2, 3-4).
     *
     * @param  list<array{0: int, 1: int, 2: int}>  $matches
     */
    private function testRound(int $plan, FirstProgram $program, int $number, array $matches): void
    {
        $future = $program === FirstProgram::FUTURE_8;
        $group = DB::table('activity_group')->insertGetId([
            'plan' => $plan,
            'activity_type_detail' => DB::table('m_activity_type_detail')->where('code', $future ? 'f8_test_round' : 'r_test_round')->value('id'),
        ]);
        $match = DB::table('m_activity_type_detail')->where('code', $future ? 'f8_r_match' : 'r_match')->value('id');
        foreach ($matches as $index => [$team, $table1, $table2]) {
            DB::table('activity')->insert([
                'activity_group' => $group,
                'activity_type_detail' => $match,
                'start' => sprintf('2027-01-16 1%d:%02d:00', $number, $index * 10),
                'end' => sprintf('2027-01-16 1%d:%02d:00', $number, $index * 10 + 10),
                'table_1' => $table1, 'table_1_team' => $team,
                'table_2' => $table2, 'table_2_team' => $team + 1,
            ]);
        }
    }
}
