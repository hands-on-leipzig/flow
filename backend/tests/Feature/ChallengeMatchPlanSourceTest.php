<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use App\Services\MatchPlanOptimizer;
use App\Services\MatchPlanPairingQuality;
use App\Services\MatchPlanRules;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** Challenge takes its pairings from m_match; without a stored plan and in the finale everything stays as before. */
class ChallengeMatchPlanSourceTest extends TestCase
{
    private const C = FirstProgram::CHALLENGE->value;

    private const F8 = FirstProgram::FUTURE_8->value;

    private const TRANSFER = 15;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
        (require database_path('migrations/2026_12_19_120000_add_afternoon_block.php'))->up();
        (require database_path('migrations/2026_12_19_130000_add_separate_rooms_to_extra_block.php'))->up();
        DB::table('m_match')->where('first_program', self::C)->delete();
    }

    /** @return array<string, array{int, int, int, array<string, int>}> teams, lanes, tables, Future parameters */
    public static function setups(): array
    {
        $future = ['f8_teams' => 10, 'f8_lanes' => 2, 'f8_fields' => 4];

        return [
            '4 judging rounds, 2 lanes' => [8, 2, 4, []],
            '5 judging rounds, 2 lanes' => [10, 2, 4, []],
            '6 judging rounds, 2 lanes, 2 tables' => [12, 2, 2, []],
            '3 lanes, last judging round not full' => [11, 3, 4, []],
            'shared stage A' => [10, 2, 4, $future + ['c+f8_flip_after_round' => 1]],
            'shared stage B' => [10, 2, 4, $future],
        ];
    }

    /** @param  array<string, int>  $future */
    #[DataProvider('setups')]
    public function test_stored_plan_is_used_and_leaves_time_to_change(int $teams, int $lanes, int $tables, array $future): void
    {
        $stored = $this->store($teams, $lanes, $tables);
        $plan = $this->generate($teams, $lanes, $tables, $future);

        $this->assertEquals($stored, $this->liveMatches($plan));

        foreach ($this->activitiesPerTeam($plan) as $team => $activities) {
            for ($i = 1; $i < count($activities); $i++) {
                $gap = Carbon::parse($activities[$i - 1]->end)->diffInMinutes(Carbon::parse($activities[$i]->start));
                $this->assertGreaterThanOrEqual(self::TRANSFER, $gap, "team {$team}, {$activities[$i]->start}");
            }
        }
    }

    public function test_without_a_stored_plan_the_builder_makes_the_pairings(): void
    {
        $before = GeneratorSchema::dump($this->generate(10, 2, 4));
        $this->assertNotEmpty($before);

        // Another combination in the catalog changes nothing
        $this->store(11, 2, 4);
        $this->assertSame($before, GeneratorSchema::dump($this->generate(10, 2, 4)));
    }

    public function test_finale_ignores_a_stored_plan(): void
    {
        $generate = fn () => GeneratorSchema::dump($this->generate(25, 5, 4, level: 3));
        $before = $generate();
        $this->assertNotEmpty($before);

        $this->store(25, 5, 4);
        $this->assertSame($before, $generate());
    }

    /** @return list<array<string, int>> */
    private function store(int $teams, int $lanes, int $tables): array
    {
        $optimizer = new MatchPlanOptimizer(new MatchPlanRules, new MatchPlanPairingQuality);
        $matches = $optimizer->optimize(FirstProgram::CHALLENGE, $teams, $lanes, $tables, 2.0, 1);
        $this->assertSame([], (new MatchPlanRules)->violations(FirstProgram::CHALLENGE, $matches, $teams, $lanes, $tables));
        foreach ($matches as $match) {
            DB::table('m_match')->insert($match + [
                'first_program' => self::C, 'teams' => $teams, 'lanes' => $lanes, 'tables' => $tables,
            ]);
        }
        usort($matches, static fn ($a, $b) => [$a['round'], $a['match_no']] <=> [$b['round'], $b['match_no']]);

        return $matches;
    }

    /** @param  array<string, int>  $future */
    private function generate(int $teams, int $lanes, int $tables, array $future = [], int $level = 1): int
    {
        $plan = GeneratorSchema::plan(
            $future === [] ? [self::C] : [self::C, self::F8],
            ['c_teams' => $teams, 'j_lanes' => $lanes, 'r_tables' => $tables] + $future,
            $level,
        );
        PlanGeneratorCore::generate($plan);

        return $plan;
    }

    /** @return list<array<string, int>> */
    private function liveMatches(int $plan): array
    {
        $columns = ['round', 'match_no', 'table_1', 'table_2', 'table_1_team', 'table_2_team'];

        return DB::table('match')->where('plan', $plan)->where('first_program', self::C)->get($columns)
            ->map(static fn ($row) => array_map('intval', (array) $row))
            ->sortBy([['round', 'asc'], ['match_no', 'asc']])->values()->all();
    }

    /** Judging, robot check and matches of every Challenge team in time order. */
    private function activitiesPerTeam(int $plan): array
    {
        $rows = DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $plan)
            ->whereIn('d.code', ['j_with_team', 'r_match'])
            ->get(['d.code', 'a.start', 'a.end', 'a.jury_team', 'a.table_1_team', 'a.table_2_team']);
        $this->assertCount(2, $rows->pluck('code')->unique());

        $perTeam = [];
        foreach ($rows as $row) {
            foreach (array_filter([(int) $row->jury_team, (int) $row->table_1_team, (int) $row->table_2_team]) as $team) {
                $perTeam[$team][] = $row;
            }
        }
        foreach ($perTeam as &$activities) {
            usort($activities, static fn ($a, $b) => strcmp($a->start, $b->start));
        }

        return $perTeam;
    }
}
