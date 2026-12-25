<?php

namespace Tests\Feature;

use App\Core\AfternoonPauses;
use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use App\Services\AfternoonBlockOrderService;
use App\Support\PlanParameter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** FLOW-1649: one pause per transition on the Nachmittag stage. */
class AfternoonPausesTest extends TestCase
{
    private const C = FirstProgram::CHALLENGE->value;

    private const F8 = FirstProgram::FUTURE_8->value;

    /** Different values per program and direction, so a mixed-up parameter shows. */
    private const PAUSES = [
        'c_ready_presentations' => 10, 'f8_ready_presentations' => 15,
        'c_ready_awards' => 20, 'f8_ready_awards' => 10,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
        foreach (glob(database_path('migrations/2026_12_19_*.php')) as $migration) {
            (require $migration)->up();
        }
    }

    public function test_pause_depends_on_the_transition_only(): void
    {
        $plan = GeneratorSchema::plan([self::C, self::F8], self::PAUSES);
        $pauses = new AfternoonPauses(PlanParameter::load($plan));

        $between = [
            ['r_round_3', 'r_final_8', 5], ['r_final_8', 'r_final_4', 5], ['r_final_2', 'f8_round_4', 5],
            ['f8_round_4', 'f8_round_5', 5], ['f8_round_5', 'r_final_2', 5],
            ['r_round_3', 'c_presentations', 10], ['c_presentations', 'f8_round_4', 10],
            ['r_final_4', 'f8_presentations', 15], ['f8_presentations', 'r_final_2', 15],
            ['c_presentations', 'f8_presentations', 0], ['f8_presentations', 'c_presentations', 0],
            ['g_afternoon_block', 'r_final_2', 0], ['c_presentations', 'c_afternoon_block', 0],
        ];
        foreach ($between as [$from, $to, $minutes]) {
            $this->assertSame($minutes, $pauses->between($from, $to), "{$from} -> {$to}");
        }

        $beforeAwards = [
            'r_final_2' => 20, 'f8_round_5' => 10, 'r_round_3' => 20, 'f8_round_3' => 10,
            'c_presentations' => 5, 'f8_presentations' => 5, 'f8_afternoon_block' => 0,
        ];
        foreach ($beforeAwards as $last => $minutes) {
            $this->assertSame($minutes, $pauses->beforeAwards($last), "{$last} -> awards");
        }
    }

    /** @return array<string, array{list<int>, array<string, int>}> */
    public static function setups(): array
    {
        $c = ['c_teams' => 12, 'j_lanes' => 3, 'r_tables' => 4];
        $f8 = ['f8_teams' => 11, 'f8_lanes' => 2, 'f8_fields' => 4];

        return [
            'Challenge' => [[self::C], $c],
            'Challenge two tables' => [[self::C], ['r_tables' => 2] + $c],
            'Future' => [[self::F8], $f8],
            'Future alliance in match' => [[self::F8], ['f8_r_alliance_meeting' => 0] + $f8],
            'both A' => [[self::C, self::F8], $c + $f8 + ['c+f8_flip_after_round' => 1]],
            'both B' => [[self::C, self::F8], $c + $f8],
            'both C' => [[self::C, self::F8], $c + $f8 + ['g_separate_rooms' => 1]],
        ];
    }

    #[DataProvider('setups')]
    public function test_generated_plans_follow_the_rules_in_any_order(array $programs, array $params): void
    {
        $plan = GeneratorSchema::plan($programs, $params + self::PAUSES);
        $pauses = new AfternoonPauses(PlanParameter::load($plan));
        $service = app(AfternoonBlockOrderService::class);
        $ids = $service->resolvedBlocks($plan)->pluck('id')->all();
        $separate = isset($params['g_separate_rooms']);

        mt_srand(1649);
        for ($run = 0; $run < 25; $run++) {
            $service->saveOrder($plan, $ids);
            $this->generate($plan);

            foreach ($separate ? $programs : [null] as $program) {
                $stage = $this->stage($plan, $program);
                $order = $stage->pluck('code')->implode(' > ');
                $this->assertGreaterThan(1, $stage->count());

                foreach ($stage->sliding(2) as $pair) {
                    [$from, $to] = $pair->values()->all();
                    $gap = intdiv(strtotime($to->start) - strtotime($from->end), 60);
                    if ($to->code === 'awards') {
                        // The awards also wait for judging and the other program.
                        $this->assertGreaterThanOrEqual($pauses->beforeAwards($from->code), $gap, $order);
                    } elseif (str_starts_with($to->code, 'f8_round')) {
                        // Future game rounds also wait for teams from judging.
                        $this->assertGreaterThanOrEqual($pauses->between($from->code, $to->code), $gap, $order);
                    } else {
                        $this->assertSame($pauses->between($from->code, $to->code), $gap, "{$from->code} -> {$to->code} in {$order}");
                    }
                }
            }
            $this->assertFutureTeamsHaveTransferTime($plan);

            for ($i = count($ids) - 1; $i > 0; $i--) {
                $j = mt_rand(0, $i);
                [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
            }
        }
    }

    public function test_awards_start_after_the_pause_when_nothing_else_runs_late(): void
    {
        $plan = GeneratorSchema::plan([self::C], ['c_teams' => 12, 'j_lanes' => 3, 'r_tables' => 4] + self::PAUSES);
        $service = app(AfternoonBlockOrderService::class);

        $this->generate($plan);
        $this->assertSame(20, $this->lastGap($plan));

        $ids = $service->resolvedBlocks($plan)->pluck('id', 'code');
        $service->saveOrder($plan, $ids->except('c_presentations')->push($ids['c_presentations'])->values()->all());
        $this->generate($plan);
        $this->assertSame(5, $this->lastGap($plan));
    }

    private function lastGap(int $plan): int
    {
        [$last, $awards] = $this->stage($plan, null)->slice(-2)->values()->all();

        return intdiv(strtotime($awards->start) - strtotime($last->end), 60);
    }

    /** Five minutes after a Nachmittag round are enough: the match plans keep the teams apart. */
    private function assertFutureTeamsHaveTransferTime(int $plan): void
    {
        $rows = DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'g.activity_type_detail')
            ->where('g.plan', $plan)
            ->whereIn('d.code', ['f8_round_3', 'f8_round_4', 'f8_round_5'])
            ->get(['d.code', 'a.start', 'a.end', 'a.table_1_team', 'a.table_2_team']);

        $times = [];
        foreach ($rows as $row) {
            foreach (array_filter([(int) $row->table_1_team, (int) $row->table_2_team]) as $team) {
                $times[$team][$row->code]['start'] = min($times[$team][$row->code]['start'] ?? PHP_INT_MAX, strtotime($row->start));
                $times[$team][$row->code]['end'] = max($times[$team][$row->code]['end'] ?? 0, strtotime($row->end));
            }
        }
        foreach ($times as $team => $rounds) {
            ksort($rounds);
            $rounds = array_values($rounds);
            for ($i = 1; $i < count($rounds); $i++) {
                $this->assertGreaterThanOrEqual(15 * 60, $rounds[$i]['start'] - $rounds[$i - 1]['end'], "Team {$team}");
            }
        }
    }

    private function generate(int $plan): void
    {
        $groups = DB::table('activity_group')->where('plan', $plan)->pluck('id');
        DB::table('activity')->whereIn('activity_group', $groups)->delete();
        DB::table('activity_group')->whereIn('id', $groups)->delete();
        DB::table('match')->where('plan', $plan)->delete();
        PlanGeneratorCore::generate($plan);
    }

    /** Nachmittag activities and the awards in time order. */
    private function stage(int $plan, ?int $program): Collection
    {
        $nachmittag = DB::table('m_activity_type_detail')->whereNotNull('afternoon_chain')->pluck('code');
        $roundsInList = app(AfternoonBlockOrderService::class)->resolvedBlocks($plan)->pluck('code');
        $sharedStage = DB::table('event_program')->join('plan', 'plan.event', '=', 'event_program.event')
            ->where('plan.id', $plan)->count() > 1 && $program === null;

        return DB::table('activity_group as g')
            ->join('activity as a', 'a.activity_group', '=', 'g.id')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'g.activity_type_detail')
            ->where('g.plan', $plan)
            ->groupBy('g.id', 'd.code', 'd.first_program')
            ->orderBy('start')
            ->get(['d.code', 'd.first_program', DB::raw('MIN(a.start) as start'), DB::raw('MAX(a.end) as end')])
            ->filter(fn ($row) => str_ends_with($row->code, '_awards')
                || ($nachmittag->contains($row->code)
                    && $roundsInList->contains($row->code)
                    && ($sharedStage || ! str_starts_with($row->code, 'f8_round'))
                    && ($program === null || (int) $row->first_program === $program)))
            ->each(function ($row) {
                // The time for changeovers comes after the last presentation and belongs to the stage block.
                if (str_ends_with($row->code, '_presentations')) {
                    $row->end = date('Y-m-d H:i:s', strtotime($row->end) + 5 * 60);
                }
            })
            ->each(fn ($row) => $row->code = str_ends_with($row->code, '_awards') ? 'awards' : $row->code)
            ->values();
    }
}
