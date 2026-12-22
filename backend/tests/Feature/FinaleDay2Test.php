<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use App\Services\MatchPlanOptimizer;
use App\Services\PlanGeneratorService;
use App\Support\Finale;
use Illuminate\Support\Facades\DB;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** Finale day 2: 16 Challenge and 16 Future teams play the one finale plan, two judging rounds per game round. */
class FinaleDay2Test extends TestCase
{
    private const C = FirstProgram::CHALLENGE->value;

    private const F8 = FirstProgram::FUTURE_8->value;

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

        $this->plan = $this->app->make(MatchPlanOptimizer::class)->forFinale()
            ->optimize(FirstProgram::CHALLENGE, Finale::TEAMS, Finale::LANES, Finale::TABLES, 1.0, seed: 1);
        $key = ['first_program' => self::C, 'teams' => Finale::TEAMS, 'lanes' => Finale::LANES, 'tables' => Finale::TABLES, 'game_rounds' => Finale::GAME_ROUNDS, 'finale' => true];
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

        foreach ([self::C => ['r', 'j_with_team', 'c_duration_transfer'], self::F8 => ['f8', 'f8_j_with_team', 'f8_duration_transfer']] as $program => [$prefix, $jury, $transfer]) {
            $minutes = (int) DB::table('m_parameter')->where('name', $transfer)->value('value');
            $this->assertTeamsKeepTheRules($planId, $day2, $program, $prefix, $jury, $minutes);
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
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->join('m_activity_type_detail as gd', 'gd.id', '=', 'g.activity_type_detail')
            ->where('g.plan', $planId)
            ->where('a.start', 'like', self::DAY_2.'%')
            ->get(['d.code', 'gd.code as group', 'a.start', 'a.end', 'a.jury_team', 'a.table_1_team', 'a.table_2_team'])
            ->map(fn ($row) => [
                ...(array) $row,
                'jury_team' => (int) $row->jury_team,
                'table_1_team' => (int) $row->table_1_team,
                'table_2_team' => (int) $row->table_2_team,
                'start' => strtotime($row->start) / 60,
                'end' => strtotime($row->end) / 60,
            ]);
    }
}
