<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use App\Services\MatchPlanOptimizer;
use App\Services\PlanGeneratorService;
use App\Support\Finale;
use Illuminate\Support\Facades\DB;
use Tests\Support\FinaleDay1Catalog;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/**
 * Finale: 16 Challenge and 16 Future teams play the one finale plan. Day 2 two judging rounds per game round;
 * day 1 the Live Challenge and the Future activity in the order of the day-2 jury, beside test rounds 1 and 2.
 */
class FinaleGeneratorTest extends TestCase
{
    private const C = FirstProgram::CHALLENGE->value;

    private const F8 = FirstProgram::FUTURE_8->value;

    private const DAY_1 = '2027-01-16';

    private const DAY_2 = '2027-01-17';

    private const PARAMS = [
        'c_teams' => Finale::TEAMS, 'j_lanes' => Finale::LANES, 'r_tables' => Finale::TABLES,
        'f8_teams' => Finale::TEAMS, 'f8_lanes' => Finale::LANES, 'f8_fields' => Finale::TABLES,
    ];

    /** @var list<array{round: int, match_no: int, table_1: int, table_2: int, table_1_team: int, table_2_team: int}> */
    private array $plan;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
        (require database_path('migrations/2026_12_19_120000_add_afternoon_block.php'))->up();
        (require database_path('migrations/2026_12_19_130000_add_separate_rooms_to_extra_block.php'))->up();
        (require database_path('migrations/2026_12_22_100000_add_finale_to_match_catalog.php'))->up();
        FinaleDay1Catalog::ensure();

        $this->plan = $this->app->make(MatchPlanOptimizer::class)->forFinale()
            ->optimize(FirstProgram::CHALLENGE, Finale::TEAMS, Finale::LANES, Finale::TABLES, 1.0, seed: 1);
        $key = ['first_program' => self::C, 'teams' => Finale::TEAMS, 'lanes' => Finale::LANES, 'tables' => Finale::TABLES, 'game_rounds' => Finale::GAME_ROUNDS, 'finale' => true];
        DB::table('m_supported_plan')->where('finale', true)->delete(); // the export brings the real finale plan
        DB::table('m_match')->where('finale', true)->delete();
        DB::table('m_supported_plan')->insert($key);
        DB::table('m_match')->insert(array_map(fn (array $match) => $key + $match, $this->plan));
    }

    public function test_only_16_plus_16_is_supported(): void
    {
        $service = new PlanGeneratorService;

        $this->assertSame(['supported' => true], $service->isSupported($this->finalePlan()));

        $result = $service->isSupported($this->finalePlan(['c_teams' => 25, 'j_lanes' => 5]));
        $this->assertFalse($result['supported']);
        $this->assertStringContainsString('Challenge: 25 Teams', $result['details']);

        $this->assertFalse($service->isSupported(GeneratorSchema::plan([self::C], self::PARAMS, level: 3))['supported']);
    }

    public function test_day_2_plays_the_finale_plan_in_blocks_future_first(): void
    {
        // The export holds a regular plan of the same size; it must not get in the way.
        $this->assertTrue(DB::table('m_match')->where(['first_program' => self::C, 'teams' => Finale::TEAMS, 'lanes' => Finale::LANES, 'tables' => Finale::TABLES])->where('finale', false)->exists());

        $planId = $this->finalePlan();
        PlanGeneratorCore::generate($planId);

        $day2 = $this->day2Activities($planId);
        $this->assertSame([], $day2->whereIn('group', ['r_test_round', 'f8_test_round'])->values()->all(), 'No test round on day 2');

        $rounds = [];
        foreach ($day2 as $row) {
            if (preg_match('/^(r|f8)_round_(\d)$/', $row['group'], $m)) {
                $rounds["{$m[1]}{$m[2]}"]['start'] = min($rounds["{$m[1]}{$m[2]}"]['start'] ?? INF, $row['start']);
                $rounds["{$m[1]}{$m[2]}"]['end'] = max($rounds["{$m[1]}{$m[2]}"]['end'] ?? 0, $row['end']);
            }
        }
        uasort($rounds, fn ($a, $b) => $a['start'] <=> $b['start']);
        $this->assertSame(['f81', 'r1', 'f82', 'r2', 'f83', 'r3', 'f84'], array_values(array_intersect(array_keys($rounds), ['f81', 'r1', 'f82', 'r2', 'f83', 'r3', 'f84'])));
        $this->assertArrayNotHasKey('r4', $rounds);

        // Game rounds take turns with the short pause; only a jury that needs longer stretches it. No lunch.
        $flip = (int) DB::table('m_parameter')->where('name', 'f_duration_flip')->value('value');
        $order = ['f81', 'r1', 'f82', 'r2', 'f83', 'r3'];
        foreach (array_slice($order, 1) as $index => $key) {
            $this->assertGreaterThanOrEqual($flip, $rounds[$key]['start'] - $rounds[$order[$index]]['end'], "{$key}: pause before it");
        }
        $this->assertSame($flip, $rounds['r1']['start'] - $rounds['f81']['end'], 'C1 right after F1');
        $this->assertSame($flip, $rounds['f82']['start'] - $rounds['r1']['end'], 'F2 right after C1');
        $this->assertSame([], $day2->whereIn('group', ['c_lunch_break'])->values()->all(), 'No lunch in the finale');
        // Nachmittag goes on from RG 3, not from the end of judging; a block only waits for its own teams.
        $first = $day2->whereIn('group', ['c_presentations', 'r_final_8', 'f8_round_4'])->sortBy('start')->first();
        $this->assertSame('c_presentations', $first['group'], 'Default Nachmittag order starts with the Challenge research');
        $change = max(5, (int) DB::table('m_parameter')->where('name', 'c_ready_presentations')->value('value'));
        $teamsBack = $day2->where('code', 'j_with_team')->max('end');
        $this->assertSame(max($rounds['r3']['end'] + $change, $teamsBack), $first['start'], 'Nachmittag right after RG 3 or the last judging');
        $this->assertSame($day2->where('group', 'r_final_8')->max('end') + 5, $rounds['f84']['start'], 'Future round 4 right after the quarter-final');

        foreach ([self::C => ['r', 'j_with_team', 'c_duration_transfer'], self::F8 => ['f8', 'f8_j_with_team', 'f8_duration_transfer']] as $program => [$prefix, $jury, $transfer]) {
            $minutes = (int) DB::table('m_parameter')->where('name', $transfer)->value('value');
            $this->assertTeamsKeepTheRules($planId, $day2, $program, $prefix, $jury, $minutes);
        }
    }

    /** The finale plan of 2026/27: round => matches in order, [table_1, team, team on the next table]. */
    private const CATALOG = [
        0 => [[1, 6, 4], [3, 11, 5], [1, 10, 8], [3, 13, 12], [1, 14, 7], [3, 16, 15], [1, 1, 2], [3, 9, 3]],
        1 => [[3, 11, 5], [1, 6, 4], [3, 13, 12], [1, 10, 8], [3, 16, 15], [1, 14, 7], [3, 9, 3], [1, 1, 2]],
        2 => [[3, 12, 10], [1, 3, 11], [3, 5, 16], [1, 13, 1], [3, 14, 4], [1, 2, 15], [3, 8, 6], [1, 7, 9]],
        3 => [[1, 12, 16], [3, 3, 1], [1, 11, 10], [3, 2, 9], [1, 4, 5], [3, 6, 7], [1, 8, 13], [3, 15, 14]],
        4 => [[1, 16, 3], [3, 1, 11], [1, 9, 12], [3, 10, 2], [1, 5, 14], [3, 4, 8], [1, 15, 6], [3, 7, 13]],
    ];

    public function test_test_round_2_pairs_teams_anew_if_no_order_of_round_2_works(): void
    {
        // Judging round 4 plays judging round 5: one of them is always at its activity.
        $catalog = self::CATALOG;
        $catalog[2][0] = [3, 12, 13];
        $catalog[2][3] = [1, 10, 1];
        $this->useCatalog($catalog);
        $planId = $this->finalePlan();
        PlanGeneratorCore::generate($planId);

        foreach (['r_test_round' => 'r_match', 'f8_test_round' => 'f8_r_match'] as $group => $code) {
            $matches = $this->activities($planId, self::DAY_1)->where('group', $group)->where('code', $code)->groupBy('group_id')->values()[1];
            $teams = $matches->flatMap(fn ($m) => [$m['table_1_team'], $m['table_2_team']])->filter()->sort()->values()->all();
            $this->assertSame(range(1, Finale::TEAMS), $teams, "{$group}: every team once in test round 2");
        }
    }

    /** @param  array<int, list<array{0: int, 1: int, 2: int}>>  $rounds */
    private function useCatalog(array $rounds): void
    {
        $this->plan = [];
        foreach ($rounds as $round => $matches) {
            foreach ($matches as $index => [$table, $team1, $team2]) {
                $this->plan[] = ['round' => $round, 'match_no' => $index + 1, 'table_1' => $table, 'table_2' => $table + 1, 'table_1_team' => $team1, 'table_2_team' => $team2];
            }
        }
        $key = ['first_program' => self::C, 'teams' => Finale::TEAMS, 'lanes' => Finale::LANES, 'tables' => Finale::TABLES, 'game_rounds' => Finale::GAME_ROUNDS, 'finale' => true];
        DB::table('m_match')->where('finale', true)->delete();
        DB::table('m_match')->insert(array_map(fn (array $match) => $key + $match, $this->plan));
    }

    public function test_day_1_follows_the_day_2_jury_beside_both_test_rounds(): void
    {
        $this->useCatalog(self::CATALOG);
        $planId = $this->finalePlan();
        PlanGeneratorCore::generate($planId);
        $day1 = $this->activities($planId, self::DAY_1);
        $day2 = $this->activities($planId, self::DAY_2);

        $testRoundStarts = [];
        foreach ([self::C => ['lc', 'j_with_team', 'r', 'c_duration_transfer'], self::F8 => ['f8_d1', 'f8_j_with_team', 'f8', 'f8_duration_transfer']] as $program => [$activity, $jury, $prefix, $transfer]) {
            $order = fn ($rows) => $rows->sortBy([['start', 'asc'], ['jury_lane', 'asc']])->map(fn ($row) => [$row['jury_lane'], $row['jury_team']])->values()->all();
            $withTeam = $day1->where('code', "{$activity}_with_team");
            $this->assertCount(Finale::TEAMS, $withTeam, "{$activity}: each team once");
            $this->assertSame($order($day2->where('code', $jury)), $order($withTeam), "{$activity}: lanes and order of the day-2 jury");
            $this->assertCount(Finale::JUDGING_ROUNDS, $withTeam->pluck('start')->unique(), "{$activity}: six rounds");
            $this->assertCount(1, $day1->where('code', "{$activity}_deliberations"));

            $minutes = (int) DB::table('m_parameter')->where('name', $transfer)->value('value');
            $groups = $day1->where('group', "{$prefix}_test_round")->where('code', $prefix === 'r' ? 'r_match' : 'f8_r_match')->groupBy('group_id')->values();
            $this->assertCount(2, $groups, "{$prefix}: two test rounds on day 1");
            foreach ($groups as $index => $matches) {
                $pairs = $matches->sortBy('start')->map(fn ($m) => [$m['table_1'], $m['table_1_team'], $m['table_2_team']])->values()->all();
                if ($index === 0) {
                    $this->assertSame(self::CATALOG[1], $pairs, "{$prefix}: test round 1 is game round 1");
                } else {
                    $this->assertEqualsCanonicalizing(self::CATALOG[2], $pairs, "{$prefix}: test round 2 has the matches and tables of game round 2, in any order");
                }
                $slots = $day1->where('group_id', $matches->first()['group_id']);
                $testRoundStarts[$index + 1][$program] = $slots->min('start'); // with robot check or alliance meeting
                foreach ($slots as $slot) {
                    foreach ([$slot['table_1_team'], $slot['table_2_team']] as $team) {
                        foreach ($withTeam->where('jury_team', $team) as $busy) {
                            $this->assertTrue($slot['end'] + $minutes <= $busy['start'] || $busy['end'] + $minutes <= $slot['start'], "{$prefix} team {$team}: test round ".($index + 1).' too close to its day-1 activity');
                        }
                    }
                }
            }
        }

        foreach ($testRoundStarts as $testRound => $starts) {
            $this->assertSame($starts[self::C], $starts[self::F8], "Test round {$testRound}: both programs at the same time");
        }
        $round4 = $day1->where('code', 'lc_with_team')->pluck('start')->unique()->sort()->values()[3];
        $this->assertSame($round4, $testRoundStarts[2][self::C], 'Test round 2 starts with judging round 4');

        foreach (['c_opening_day_1', 'c_briefing', 'r_briefing', 'lc_briefing', 'f8_briefing', 'f8_r_briefing', 'f8_d1_briefing', 'r_debriefing', 'f8_r_debriefing', 'j_briefing_day_1', 'f8_j_briefing_day_1'] as $code) {
            $this->assertCount(1, $day1->where('code', $code), "Day 1: one {$code}");
        }
    }

    /**
     * Same pairings as the catalog; each team once at the jury; jury 2k−1 before its late match, jury 2k after
     * its early match; time to get there between jury and games.
     */
    private function assertTeamsKeepTheRules(int $planId, $day2, int $program, string $prefix, string $juryCode, int $transfer): void
    {
        $lastRound = Finale::gameRounds(FirstProgram::from($program));
        $live = DB::table('match')->where('plan', $planId)->where('first_program', $program)->where('round', '>=', 1)
            ->orderBy('round')->orderBy('match_no')->get(['round', 'match_no', 'table_1_team', 'table_2_team'])
            ->map(fn ($row) => array_map('intval', (array) $row))->all();
        $catalog = array_values(array_map(
            fn ($match) => ['round' => $match['round'], 'match_no' => $match['match_no'], 'table_1_team' => $match['table_1_team'], 'table_2_team' => $match['table_2_team']],
            array_filter($this->plan, fn ($match) => $match['round'] >= 1 && $match['round'] <= $lastRound),
        ));
        $this->assertSame($catalog, $live, "{$prefix}: pairings come from the finale plan");

        $slots = array_fill(1, Finale::TEAMS, []);
        $jury = [];
        foreach ($day2 as $row) {
            if ($row['code'] === $juryCode) {
                $jury[$row['jury_team']][] = $row;
                $slots[$row['jury_team']][] = $row + ['what' => 'jury'];
            } elseif (preg_match("/^{$prefix}_round_(\\d)$/", $row['group'], $m)) {
                // A match may come with an alliance meeting or robot check: one slot per team and round.
                foreach ([$row['table_1_team'], $row['table_2_team']] as $team) {
                    if ($team) {
                        $key = "round {$m[1]}";
                        $slot = $slots[$team][$key] ?? $row + ['what' => $key, 'round' => (int) $m[1]];
                        $slots[$team][$key] = ['start' => min($slot['start'], $row['start']), 'end' => max($slot['end'], $row['end'])] + $slot;
                    }
                }
            }
        }
        $slots = array_map('array_values', $slots);

        foreach (range(1, Finale::TEAMS) as $team) {
            $this->assertCount(1, $jury[$team] ?? [], "{$prefix} team {$team}: one judging slot");
            $matches = array_filter($slots[$team], fn ($slot) => $slot['what'] !== 'jury');
            $this->assertCount($lastRound, $matches, "{$prefix} team {$team}: one match per round");

            $block = (int) ceil($team / Finale::LANES);
            $judging = $jury[$team][0];
            $match = array_values(array_filter($matches, fn ($slot) => $slot['round'] === Finale::gameRoundForJudgingBlock($block)))[0];
            if (Finale::judgedBeforeGameRound($block)) {
                $this->assertLessThanOrEqual($match['start'], $judging['end'], "{$prefix} team {$team}: judged before its match");
            } else {
                $this->assertLessThanOrEqual($judging['start'], $match['end'], "{$prefix} team {$team}: plays before its judging");
            }

            usort($slots[$team], fn ($a, $b) => $a['start'] <=> $b['start']);
            foreach (array_slice($slots[$team], 1) as $index => $slot) {
                $before = $slots[$team][$index];
                $needed = $before['what'] === 'jury' || $slot['what'] === 'jury' ? $transfer : 0;
                $this->assertGreaterThanOrEqual($before['end'] + $needed, $slot['start'], "{$prefix} team {$team}: {$before['what']} too close to {$slot['what']}");
            }
        }
    }

    /** @param  array<string, int>  $params */
    private function finalePlan(array $params = []): int
    {
        return GeneratorSchema::plan([self::C, self::F8], $params + self::PARAMS, level: 3);
    }

    private function day2Activities(int $planId)
    {
        return $this->activities($planId, self::DAY_2);
    }

    private function activities(int $planId, string $day)
    {
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->join('m_activity_type_detail as gd', 'gd.id', '=', 'g.activity_type_detail')
            ->where('g.plan', $planId)
            ->where('a.start', 'like', $day.'%')
            ->get(['d.code', 'gd.code as group', 'g.id as group_id', 'a.start', 'a.end', 'a.jury_lane', 'a.jury_team', 'a.table_1', 'a.table_1_team', 'a.table_2_team'])
            ->map(fn ($row) => [
                ...(array) $row,
                'jury_lane' => (int) $row->jury_lane,
                'jury_team' => (int) $row->jury_team,
                'table_1' => (int) $row->table_1,
                'table_1_team' => (int) $row->table_1_team,
                'table_2_team' => (int) $row->table_2_team,
                'start' => strtotime($row->start) / 60,
                'end' => strtotime($row->end) / 60,
            ]);
    }
}
