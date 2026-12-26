<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** Challenge and Future 8+ share an opening: a briefing after it only delays its own program. */
class SharedOpeningBriefingsTest extends TestCase
{
    private const CHALLENGE_AFTER = ['j_briefing_after_opening' => 1, 'r_briefing_after_opening' => 1];

    private const FUTURE_AFTER = ['f8_j_briefing_after_opening' => 1, 'f8_r_briefing_after_opening' => 1];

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

    /** @return array<string, array{array<string, int>}> */
    public static function setups(): array
    {
        return [
            'shared field' => [['c+f8_flip_after_round' => 1]],
            'shared field, zipped rounds' => [['c+f8_flip_after_round' => 0]],
            'separate rooms' => [['g_separate_rooms' => 1]],
        ];
    }

    #[DataProvider('setups')]
    public function test_future_briefings_follow_the_opening(array $setup): void
    {
        $before = $this->generate($setup);
        $after = $this->generate($setup + self::FUTURE_AFTER);

        foreach (['f8_j_briefing', 'f8_r_briefing'] as $code) {
            $this->assertSame(10, $this->minutes($after['c+f8_opening']['end'], $after[$code]['start']), $code);
        }
        $this->assertGreaterThanOrEqual($after['f8_j_briefing']['end'], $after['f8_j_package']['start']);
        $this->assertGreaterThanOrEqual($after['f8_r_briefing']['end'], $after['f8_test_round']['start']);
        // Challenge judging does not wait for the Future briefings.
        $this->assertSame($before['j_package']['start'], $after['j_package']['start']);

        if (isset($setup['g_separate_rooms'])) {
            $this->assertSame($before['r_test_round']['start'], $after['r_test_round']['start']);
        } else {
            $this->assertGreaterThanOrEqual($after['f8_r_briefing']['end'], $after['r_test_round']['start']);
        }
    }

    #[DataProvider('setups')]
    public function test_challenge_briefings_do_not_delay_future_judging(array $setup): void
    {
        $before = $this->generate($setup);
        $after = $this->generate($setup + self::CHALLENGE_AFTER);

        $this->assertGreaterThan($before['j_package']['start'], $after['j_package']['start']);
        $this->assertSame($before['f8_j_package']['start'], $after['f8_j_package']['start']);

        if (isset($setup['g_separate_rooms'])) {
            $this->assertSame($before['f8_test_round']['start'], $after['f8_test_round']['start']);
        } else {
            // One game field: it opens when the referees of both programs are ready.
            $this->assertGreaterThanOrEqual($after['r_briefing']['end'], $after['f8_test_round']['start']);
        }
    }

    /** @return array<string, array{start: string, end: string}>  First activity per code. */
    private function generate(array $params): array
    {
        $plan = GeneratorSchema::plan(
            [FirstProgram::CHALLENGE->value, FirstProgram::FUTURE_8->value],
            $params + ['c_teams' => 12, 'j_lanes' => 3, 'r_tables' => 4, 'f8_teams' => 11, 'f8_lanes' => 2, 'f8_fields' => 4],
        );
        PlanGeneratorCore::generate($plan);

        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'g.activity_type_detail')
            ->where('g.plan', $plan)
            ->groupBy('d.code')
            ->get(['d.code', DB::raw('MIN(a.start) as start'), DB::raw('MIN(a.end) as end')])
            ->mapWithKeys(fn ($row) => [$row->code => ['start' => $row->start, 'end' => $row->end]])
            ->all();
    }

    private function minutes(string $from, string $to): int
    {
        return intdiv(strtotime($to) - strtotime($from), 60);
    }
}
