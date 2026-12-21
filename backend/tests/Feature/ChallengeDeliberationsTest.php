<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** Challenge deliberations start after judging, at most j_deliberations_lead minutes before round 3 ends, and last as set. */
class ChallengeDeliberationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
        (require database_path('migrations/2026_12_19_120000_add_afternoon_block.php'))->up();
        (require database_path('migrations/2026_12_19_130000_add_separate_rooms_to_extra_block.php'))->up();
    }

    /** @return array<string, array{int, int}> teams, lanes */
    public static function setups(): array
    {
        return [
            '6 teams, 2 lanes' => [6, 2],
            '8 teams, 2 lanes' => [8, 2],
            '12 teams, 2 lanes' => [12, 2],
            '12 teams, 3 lanes' => [12, 3],
            '16 teams, 4 lanes' => [16, 4],
            '25 teams, 5 lanes' => [25, 5],
        ];
    }

    /**
     * With 30 minutes lead the start is the later of "judges ready" and "round 3 end - 30".
     * Any smaller lead only moves the earliest start: max(that start, round 3 end - lead).
     */
    #[DataProvider('setups')]
    public function test_start_and_length(int $teams, int $lanes): void
    {
        $starts = [];
        foreach ([30, 15, 0] as $lead) {
            $plan = GeneratorSchema::plan([FirstProgram::CHALLENGE->value], [
                'c_teams' => $teams, 'j_lanes' => $lanes, 'r_tables' => 4, 'j_deliberations_lead' => $lead,
            ]);
            PlanGeneratorCore::generate($plan);

            $deliberations = $this->activities($plan, ['j_deliberations'])->first();
            $starts[$lead] = Carbon::parse($deliberations->start);
            $this->assertSame(45, (int) $starts[$lead]->diffInMinutes(Carbon::parse($deliberations->end)), "lead {$lead}");

            $roundEnd = Carbon::parse($this->groupEnd($plan, 'r_round_3'));
            $this->assertGreaterThanOrEqual($roundEnd->copy()->subMinutes($lead), $starts[$lead], "lead {$lead}");
            if ($lead < 30) {
                $this->assertEquals($starts[30]->max($roundEnd->copy()->subMinutes($lead)), $starts[$lead], "lead {$lead}");
            }
        }
    }

    private function activities(int $plan, array $codes)
    {
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $plan)->whereIn('d.code', $codes)
            ->get(['a.start', 'a.end']);
    }

    private function groupEnd(int $plan, string $code): string
    {
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'g.activity_type_detail')
            ->where('g.plan', $plan)->where('d.code', $code)
            ->max('a.end');
    }
}
