<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** The awards wait for the end of the Nachmittag and for the judges: end of deliberations plus their change. */
class AwardsAfterDeliberationsTest extends TestCase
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

    /** @return array<string, array{list<int>, array<string, int>, string, string, bool}> programs, parameters, deliberations, change, judges last */
    public static function setups(): array
    {
        $c = FirstProgram::CHALLENGE->value;
        $f8 = FirstProgram::FUTURE_8->value;
        $challenge = ['c_teams' => 8, 'j_lanes' => 2, 'r_tables' => 4];
        $future = ['f8_teams' => 5, 'f8_lanes' => 1, 'f8_fields' => 2, 'f8_r_rounds' => 4];

        return [
            // Challenge deliberates before the finals: the stage decides.
            'Challenge' => [[$c], $challenge, 'j_deliberations', 'j_ready_awards', false],
            // Future deliberates up to the end of the last round: the judges decide.
            'Future' => [[$f8], $future, 'f8_j_deliberations', 'f8_j_ready_awards', true],
        ];
    }

    /** @param  array<string, int>  $params */
    #[DataProvider('setups')]
    public function test_awards_wait_for_the_judges(array $programs, array $params, string $deliberations, string $change, bool $judgesLast): void
    {
        foreach ([10, 25] as $minutes) {
            $plan = GeneratorSchema::plan($programs, $params + [$change => $minutes]);
            PlanGeneratorCore::generate($plan);

            $end = Carbon::parse($this->first($plan, $deliberations)->end);
            $awards = Carbon::parse($this->awards($plan)->start);
            $this->assertGreaterThanOrEqual($end->copy()->addMinutes($minutes), $awards, "{$change} {$minutes}");
        }

        if ($judgesLast) {
            $this->assertEquals($end->addMinutes(25), $awards);
        }
    }

    private function first(int $plan, string $code): object
    {
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $plan)->where('d.code', $code)
            ->orderBy('a.start')->first(['a.start', 'a.end']);
    }

    private function awards(int $plan): object
    {
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $plan)->where('d.code', 'like', '%awards')
            ->orderBy('a.start')->first(['a.start', 'a.end']);
    }
}
