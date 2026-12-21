<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\ExploreMode;
use App\Enums\FirstProgram;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** FLOW-1338: each program ends with its own awards. */
class ProgramEndTest extends TestCase
{
    private const E = FirstProgram::EXPLORE->value;

    private const C = FirstProgram::CHALLENGE->value;

    private const F8 = FirstProgram::FUTURE_8->value;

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

    /** @return array<string, array{list<int>, array<string, int>, array<string, string>}> */
    public static function setups(): array
    {
        $c = ['c_teams' => 12, 'j_lanes' => 3, 'r_tables' => 4];
        $e1 = ['e1_teams' => 8, 'e1_lanes' => 2];
        $e2 = ['e2_teams' => 8, 'e2_lanes' => 2];
        $f8 = ['f8_teams' => 11, 'f8_lanes' => 2, 'f8_fields' => 4];

        return [
            'Challenge' => [[self::C], $c, ['c_end' => 'c_awards']],
            'Explore integrated morning' => [
                [self::E, self::C],
                $c + $e1 + ['e_mode' => ExploreMode::INTEGRATED_MORNING->value],
                ['e_end:1' => 'e1_awards', 'c_end' => 'c_awards'],
            ],
            'Explore integrated afternoon' => [
                [self::E, self::C],
                $c + $e2 + ['e_mode' => ExploreMode::INTEGRATED_AFTERNOON->value],
                ['e_end:2' => 'g_awards', 'c_end' => 'g_awards'],
            ],
            'Explore hybrid both' => [
                [self::E, self::C],
                $c + $e1 + $e2 + ['e_mode' => ExploreMode::HYBRID_BOTH->value],
                ['e_end:1' => 'e1_awards', 'e_end:2' => 'g_awards', 'c_end' => 'g_awards'],
            ],
            'Explore only, both' => [
                [self::E],
                $e1 + $e2 + ['e_mode' => ExploreMode::DECOUPLED_BOTH->value],
                ['e_end:1' => 'e1_awards', 'e_end:2' => 'e2_awards'],
            ],
            'Challenge and Future' => [
                [self::C, self::F8],
                $c + $f8,
                ['c_end' => 'c+f8_awards', 'f8_end' => 'c+f8_awards'],
            ],
        ];
    }

    #[DataProvider('setups')]
    public function test_each_program_ends_with_its_awards(array $programs, array $params, array $expected): void
    {
        $plan = GeneratorSchema::plan($programs, $params);
        PlanGeneratorCore::generate($plan);

        $rows = DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $plan)
            ->get(['d.code', 'a.start', 'a.end', 'a.explore_group']);

        $ends = $rows->filter(fn ($row) => in_array($row->code, ['e_end', 'c_end', 'f8_end'], true));
        $this->assertCount(count($expected), $ends);

        foreach ($ends as $end) {
            $key = $end->code.($end->code === 'e_end' ? ':'.$end->explore_group : '');
            $this->assertArrayHasKey($key, $expected);
            $this->assertSame($rows->firstWhere('code', $expected[$key])->end, $end->start, $key);
        }
    }
}
